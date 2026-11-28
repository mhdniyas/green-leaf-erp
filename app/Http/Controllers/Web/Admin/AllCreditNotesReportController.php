<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Admin;

use App\Exports\AllCreditNotes\AllCreditNotesDetailedExport;
use App\Exports\AllCreditNotes\AllCreditNotesSummaryExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Web\Admin\AllCreditNotesReportRequest;
use App\Services\Cashbook\AllCreditNotesReportService;
use App\Services\Purchasing\PurchaseCreditNoteReportService;
use App\Services\ShopInvoices\ShopCreditNoteReportService;
use App\Services\Warehouse\WarehouseCreditNoteReportService;
use App\Support\SpreadsheetSanitizer;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class AllCreditNotesReportController extends Controller
{
    public function __construct(
        private readonly AllCreditNotesReportService $reportService,
        private readonly ShopCreditNoteReportService $shopService,
        private readonly WarehouseCreditNoteReportService $warehouseService,
        private readonly PurchaseCreditNoteReportService $purchaseService,
    ) {}

    public function index(AllCreditNotesReportRequest $request): View
    {
        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $options = $this->reportService->getFilterOptions($filters);

        $report = $filters['report_type'] === 'detailed'
            ? $this->reportService->buildDetailedReport($filters, 25)
            : $this->reportService->buildSummaryReport($filters);

        return view('admin.cashbook.reports.all_credit_notes_report', [
            'report' => $report,
            'filters' => $filters,
            'options' => $options,
        ]);
    }

    public function dailyBreakdown(AllCreditNotesReportRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $filters = $this->reportService->resolveFilters($validated, $request->user());
        $date = (string) ($validated['date'] ?? $filters['from_date']);

        return response()->json($this->reportService->buildDailyBreakdown($filters, $date));
    }

    public function exportDetailedPdf(AllCreditNotesReportRequest $request): Response|RedirectResponse
    {
        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $complexity = $this->reportService->getDetailedPdfComplexity($filters);

        if (
            $complexity['notes'] > AllCreditNotesReportService::MAX_DETAILED_PDF_NOTES
            || $complexity['items'] > AllCreditNotesReportService::MAX_DETAILED_PDF_ITEM_ROWS
        ) {
            return redirect()
                ->route('admin.cashbook.reports.all-credit-notes', $request->validated())
                ->with(
                    'error',
                    'Detailed PDF is limited to '.AllCreditNotesReportService::MAX_DETAILED_PDF_NOTES
                    .' notes and '.AllCreditNotesReportService::MAX_DETAILED_PDF_ITEM_ROWS
                    ." item rows ({$complexity['notes']} notes, {$complexity['items']} item rows matched). Please narrow your date range or use Excel/CSV export."
                );
        }

        $report = $this->reportService->buildDetailedReport($filters, null);
        $filename = SpreadsheetSanitizer::buildFilename(
            'All-Credit-Notes-Detailed',
            $filters['from_date'],
            $filters['to_date'],
            'pdf'
        );

        return Pdf::loadView('admin.cashbook.reports.all_credit_notes.pdf.detailed', [
            'report' => $report,
        ])->setPaper('a4', 'portrait')->download($filename);
    }

    private const MAX_SUMMARY_PDF_DAYS = 366;

    public function exportSummaryPdf(AllCreditNotesReportRequest $request): Response|RedirectResponse
    {
        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $days = Carbon::parse($filters['from_date'])->diffInDays(Carbon::parse($filters['to_date'])) + 1;

        if ($days > self::MAX_SUMMARY_PDF_DAYS) {
            return redirect()
                ->route('admin.cashbook.reports.all-credit-notes', $request->validated())
                ->with('error', 'Summary PDF is limited to '.self::MAX_SUMMARY_PDF_DAYS." days ({$days} days selected). Please narrow your date range or use Summary Excel / CSV export.");
        }

        $report = $this->reportService->buildSummaryReport($filters);

        $filename = SpreadsheetSanitizer::buildFilename(
            'All-Credit-Notes-Summary',
            $filters['from_date'],
            $filters['to_date'],
            'pdf'
        );

        return Pdf::loadView('admin.cashbook.reports.all_credit_notes.pdf.summary', [
            'report' => $report,
        ])->setPaper('a4', 'landscape')->download($filename);
    }

    private const MAX_DETAILED_EXCEL_NOTES = 2500;

    public function exportDetailedExcel(AllCreditNotesReportRequest $request): BinaryFileResponse|RedirectResponse
    {
        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $complexity = $this->reportService->getDetailedPdfComplexity($filters);

        if ($complexity['notes'] > self::MAX_DETAILED_EXCEL_NOTES) {
            return redirect()
                ->route('admin.cashbook.reports.all-credit-notes', $request->validated())
                ->with('error', 'Detailed Excel is limited to '.self::MAX_DETAILED_EXCEL_NOTES." notes ({$complexity['notes']} matched). Please narrow your date range or use Detailed CSV / ZIP export.");
        }

        $report = $this->reportService->buildDetailedReport($filters, null);

        $filename = SpreadsheetSanitizer::buildFilename(
            'All-Credit-Notes-Detailed',
            $filters['from_date'],
            $filters['to_date'],
            'xlsx'
        );

        return Excel::download(new AllCreditNotesDetailedExport($report), $filename);
    }

    public function exportSummaryExcel(AllCreditNotesReportRequest $request): BinaryFileResponse
    {
        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $report = $this->reportService->buildSummaryReport($filters);

        $filename = SpreadsheetSanitizer::buildFilename(
            'All-Credit-Notes-Summary',
            $filters['from_date'],
            $filters['to_date'],
            'xlsx'
        );

        return Excel::download(new AllCreditNotesSummaryExport($report), $filename);
    }

    public function exportDetailedCsv(AllCreditNotesReportRequest $request): StreamedResponse|BinaryFileResponse
    {
        $validated = $request->validated();
        $filters = $this->reportService->resolveFilters($validated, $request->user());
        $dataset = (string) ($validated['dataset'] ?? 'bundle');

        if ($dataset === 'bundle') {
            return $this->downloadDetailedCsvBundle($filters);
        }

        $this->ensureDatasetAuthorized($filters, $dataset);

        $filename = SpreadsheetSanitizer::buildFilename(
            'All-Credit-Notes-'.$dataset,
            $filters['from_date'],
            $filters['to_date'],
            'csv'
        );

        return response()->streamDownload(function () use ($filters, $dataset): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            $this->writeCsvDataset($out, $filters, $dataset);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportSummaryCsv(AllCreditNotesReportRequest $request): StreamedResponse|BinaryFileResponse
    {
        $validated = $request->validated();
        $filters = $this->reportService->resolveFilters($validated, $request->user());
        $dataset = (string) ($validated['dataset'] ?? 'daily_consolidated');

        if ($dataset === 'bundle') {
            return $this->downloadSummaryCsvBundle($filters);
        }

        $this->ensureDatasetAuthorized($filters, $dataset);

        $filename = SpreadsheetSanitizer::buildFilename(
            'All-Credit-Notes-Summary-'.$dataset,
            $filters['from_date'],
            $filters['to_date'],
            'csv'
        );

        return response()->streamDownload(function () use ($filters, $dataset): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            $this->writeCsvDataset($out, $filters, $dataset);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function ensureDatasetAuthorized(array $filters, string $dataset): void
    {
        $active = $filters['active_modules'];
        $requiredModule = match ($dataset) {
            'shop_register', 'shop_adjustments', 'shop_summary' => 'shop',
            'warehouse_register', 'warehouse_adjustments', 'warehouse_summary' => 'warehouse',
            'purchase_register', 'purchase_adjustments', 'vendor_summary', 'purchaser_summary' => 'purchase',
            default => null,
        };

        if ($requiredModule !== null && ! ($active[$requiredModule] ?? false)) {
            abort(403, 'You are not authorized to export this module dataset.');
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function downloadDetailedCsvBundle(array $filters): BinaryFileResponse
    {
        $active = $filters['active_modules'];
        $datasets = ['daily_consolidated'];
        if ($active['shop']) {
            $datasets[] = 'shop_register';
            $datasets[] = 'shop_adjustments';
            $datasets[] = 'shop_summary';
        }
        if ($active['warehouse']) {
            $datasets[] = 'warehouse_register';
            $datasets[] = 'warehouse_adjustments';
            $datasets[] = 'warehouse_summary';
        }
        if ($active['purchase']) {
            $datasets[] = 'purchase_register';
            $datasets[] = 'purchase_adjustments';
            $datasets[] = 'vendor_summary';
            $datasets[] = 'purchaser_summary';
        }

        return $this->buildZipResponse($filters, $datasets, 'All-Credit-Notes-Detailed-CSV');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function downloadSummaryCsvBundle(array $filters): BinaryFileResponse
    {
        $active = $filters['active_modules'];
        $datasets = ['daily_consolidated'];
        if ($active['shop']) {
            $datasets[] = 'shop_summary';
        }
        if ($active['warehouse']) {
            $datasets[] = 'warehouse_summary';
        }
        if ($active['purchase']) {
            $datasets[] = 'vendor_summary';
            $datasets[] = 'purchaser_summary';
        }

        return $this->buildZipResponse($filters, $datasets, 'All-Credit-Notes-Summary-CSV');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int, string>  $datasets
     */
    private function buildZipResponse(array $filters, array $datasets, string $prefix): BinaryFileResponse
    {
        $tmpZip = tempnam(sys_get_temp_dir(), 'acn_csv_').'.zip';
        $zip = new ZipArchive;
        $zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($datasets as $dataset) {
            $tmpCsv = tempnam(sys_get_temp_dir(), 'acn_part_');
            $handle = fopen($tmpCsv, 'w');
            if ($handle !== false) {
                fwrite($handle, "\xEF\xBB\xBF");
                $this->writeCsvDataset($handle, $filters, $dataset);
                fclose($handle);
                $zip->addFile($tmpCsv, "{$dataset}.csv");
            }
        }
        $zip->close();

        $filename = SpreadsheetSanitizer::buildFilename($prefix, $filters['from_date'], $filters['to_date'], 'zip');

        return response()->download($tmpZip, $filename, ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    private function writeCsvDataset($out, array $filters, string $dataset): void
    {
        if ($dataset === 'daily_consolidated') {
            $summary = $this->reportService->buildSummaryReport($filters);
            fputcsv($out, ['Date', 'Shop Notes', 'Shop Credit (INR)', 'Warehouse Notes', 'Stock IN (INR)', 'Stock OUT (INR)', 'Damage (INR)', 'Gross WH Adj. (INR)', 'Purchase Notes', 'Vendor Credit (INR)', 'Money IN (INR)', 'Money OUT (INR)', 'Total Notes']);
            foreach ($summary['daily_consolidated'] as $r) {
                fputcsv($out, [$r['date'], $r['shop_count'], number_format((float) $r['shop_amount'], 2, '.', ''), $r['warehouse_count'], number_format((float) $r['warehouse_in'], 2, '.', ''), number_format((float) $r['warehouse_out'], 2, '.', ''), number_format((float) $r['warehouse_damage'], 2, '.', ''), number_format((float) $r['warehouse_gross'], 2, '.', ''), $r['purchase_count'], number_format((float) $r['purchase_vendor_credit'], 2, '.', ''), number_format((float) $r['purchase_money_in'], 2, '.', ''), number_format((float) $r['purchase_money_out'], 2, '.', ''), $r['total_count']]);
            }

            return;
        }

        if ($dataset === 'warehouse_register') {
            fputcsv($out, ['Business Date', 'Warehouse Code', 'Warehouse Name', 'Credit Note #', 'Reason', 'Actions', 'Stock IN (INR)', 'Stock OUT FIFO (INR)', 'Damage FIFO (INR)', 'Gross Adj (INR)', 'Net Movement (INR)', 'Journal Entry #', 'Status']);
            foreach ($this->warehouseService->streamRegisterRows($filters['warehouse_filters']) as $r) {
                $net = round((float) $r['stock_in_value'] - (float) $r['stock_out_value'] - (float) $r['damage_value'], 2);
                fputcsv($out, [$r['business_date'], SpreadsheetSanitizer::sanitizeCell((string) $r['warehouse_code']), SpreadsheetSanitizer::sanitizeCell((string) $r['warehouse_name']), SpreadsheetSanitizer::sanitizeCell((string) $r['credit_note_number']), SpreadsheetSanitizer::sanitizeCell((string) $r['reason']), SpreadsheetSanitizer::sanitizeCell((string) ($r['inventory_action_label'] ?? 'Stock')), number_format((float) $r['stock_in_value'], 2, '.', ''), number_format((float) $r['stock_out_value'], 2, '.', ''), number_format((float) $r['damage_value'], 2, '.', ''), number_format((float) $r['gross_adjustment_value'], 2, '.', ''), number_format($net, 2, '.', ''), SpreadsheetSanitizer::sanitizeCell((string) ($r['journal_entry_ref'] ?? '—')), $r['status']]);
            }

            return;
        }

        if ($dataset === 'warehouse_adjustments') {
            fputcsv($out, ['Business Date', 'Warehouse Name', 'Credit Note #', 'Product', 'Code', 'Action', 'Qty', 'Valuation (INR)']);
            foreach ($this->warehouseService->streamProductAdjustmentRows($filters['warehouse_filters']) as $r) {
                $val = (float) ($r['valuation'] ?? (($r['inventory_action'] ?? '') === 'in' ? ($r['line_total'] ?? 0) : ($r['fifo_cost_total'] ?? 0)));
                fputcsv($out, [$r['business_date'], SpreadsheetSanitizer::sanitizeCell((string) $r['warehouse_name']), SpreadsheetSanitizer::sanitizeCell((string) $r['credit_note_number']), SpreadsheetSanitizer::sanitizeCell((string) $r['product_name']), SpreadsheetSanitizer::sanitizeCell((string) ($r['product_code'] ?? '—')), $r['inventory_action'], $r['quantity'], number_format($val, 2, '.', '')]);
            }

            return;
        }

        if ($dataset === 'purchase_register') {
            fputcsv($out, ['Credit Date', 'Vendor Code', 'Vendor Name', 'Invoice #', 'Credit Note #', 'Purchaser', 'Version', 'Money Effect', 'Total (INR)', 'Utilized (INR)', 'Available (INR)', 'Status']);
            foreach ($this->purchaseService->streamRegisterRows($filters['purchase_filters']) as $r) {
                fputcsv($out, [$r['credit_date'], SpreadsheetSanitizer::sanitizeCell((string) $r['vendor_code']), SpreadsheetSanitizer::sanitizeCell((string) $r['vendor_name']), SpreadsheetSanitizer::sanitizeCell((string) $r['invoice_number']), SpreadsheetSanitizer::sanitizeCell((string) $r['credit_note_number']), SpreadsheetSanitizer::sanitizeCell((string) ($r['purchaser'] ?? '—')), $r['accounting_version'], $r['money_effect'], number_format((float) $r['total_amount'], 2, '.', ''), number_format((float) $r['utilized_credit'], 2, '.', ''), number_format((float) $r['available_credit'], 2, '.', ''), $r['utilization_status'] ?? 'Active']);
            }

            return;
        }

        if ($dataset === 'purchase_adjustments') {
            fputcsv($out, ['Credit Date', 'Vendor Name', 'Credit Note #', 'Product', 'Code', 'Action', 'Qty', 'Line Total (INR)']);
            foreach ($this->purchaseService->streamProductAdjustmentRows($filters['purchase_filters']) as $r) {
                fputcsv($out, [$r['credit_date'], SpreadsheetSanitizer::sanitizeCell((string) $r['vendor_name']), SpreadsheetSanitizer::sanitizeCell((string) $r['credit_note_number']), SpreadsheetSanitizer::sanitizeCell((string) $r['product_name']), SpreadsheetSanitizer::sanitizeCell((string) ($r['product_code'] ?? '—')), $r['inventory_action'], $r['quantity'], number_format((float) $r['line_total'], 2, '.', '')]);
            }

            return;
        }

        if (in_array($dataset, ['shop_register', 'shop_adjustments'], true)) {
            $shopDetailed = $this->shopService->buildDetailedReport($filters['shop_filters']);
            if ($dataset === 'shop_register') {
                fputcsv($out, ['Credit Note Date', 'Shop Code', 'Shop Name', 'Invoice #', 'Credit Note #', 'Reason', 'Credit Amount (INR)', 'Status']);
                foreach ($shopDetailed['register_rows'] ?? [] as $r) {
                    fputcsv($out, [$r['credit_note_date'], SpreadsheetSanitizer::sanitizeCell((string) $r['shop_code']), SpreadsheetSanitizer::sanitizeCell((string) $r['shop_name']), SpreadsheetSanitizer::sanitizeCell((string) $r['invoice_number']), SpreadsheetSanitizer::sanitizeCell((string) $r['credit_note_number']), SpreadsheetSanitizer::sanitizeCell((string) $r['reason']), number_format((float) $r['credit_amount'], 2, '.', ''), $r['status']]);
                }
            } else {
                fputcsv($out, ['Credit Note Date', 'Shop Name', 'Credit Note #', 'Invoice #', 'Product', 'Code', 'Qty', 'Line Credit (INR)']);
                foreach ($shopDetailed['product_adjustment_rows'] ?? [] as $r) {
                    fputcsv($out, [$r['reporting_date'], SpreadsheetSanitizer::sanitizeCell((string) $r['shop_name']), SpreadsheetSanitizer::sanitizeCell((string) $r['credit_note_number']), SpreadsheetSanitizer::sanitizeCell((string) $r['invoice_number']), SpreadsheetSanitizer::sanitizeCell((string) $r['product_name']), SpreadsheetSanitizer::sanitizeCell((string) $r['product_code']), $r['quantity'], number_format((float) $r['credit_amount'], 2, '.', '')]);
                }
            }

            return;
        }

        if ($dataset === 'shop_summary') {
            $s = $this->shopService->buildSummaryReport($filters['shop_filters']);
            fputcsv($out, ['Shop Code', 'Shop Name', 'Affected Invoices', 'Credit Notes', 'Total Credit (INR)']);
            foreach ($s['shop_summary'] ?? [] as $r) {
                fputcsv($out, [SpreadsheetSanitizer::sanitizeCell((string) $r['shop_code']), SpreadsheetSanitizer::sanitizeCell((string) $r['shop_name']), $r['bills_count'], $r['credit_notes_count'], number_format((float) $r['credit_amount'], 2, '.', '')]);
            }

            return;
        }

        if ($dataset === 'warehouse_summary') {
            $w = $this->warehouseService->buildSummaryReport($filters['warehouse_filters']);
            fputcsv($out, ['Warehouse Code', 'Warehouse Name', 'Credit Notes', 'Stock IN (INR)', 'Stock OUT FIFO (INR)', 'Damage FIFO (INR)', 'Gross Adj (INR)', 'Net Movement (INR)']);
            foreach ($w['warehouse_summary'] ?? [] as $r) {
                fputcsv($out, [SpreadsheetSanitizer::sanitizeCell((string) $r['warehouse_code']), SpreadsheetSanitizer::sanitizeCell((string) $r['warehouse_name']), $r['credit_notes_count'], number_format((float) $r['stock_in_value'], 2, '.', ''), number_format((float) $r['stock_out_value'], 2, '.', ''), number_format((float) $r['damage_value'], 2, '.', ''), number_format((float) $r['gross_adjustment_value'], 2, '.', ''), number_format((float) $r['net_movement_value'], 2, '.', '')]);
            }

            return;
        }

        if ($dataset === 'vendor_summary') {
            $p = $this->purchaseService->buildSummaryReport($filters['purchase_filters']);
            fputcsv($out, ['Vendor Code', 'Vendor Name', 'Credit Notes', 'Vendor Credit (INR)', 'Money IN (INR)', 'Money OUT (INR)', 'Utilized (INR)', 'Available (INR)']);
            foreach ($p['vendor_summary'] ?? [] as $r) {
                fputcsv($out, [SpreadsheetSanitizer::sanitizeCell((string) $r['vendor_code']), SpreadsheetSanitizer::sanitizeCell((string) $r['vendor_name']), $r['credit_notes_count'], number_format((float) $r['vendor_credit_total'], 2, '.', ''), number_format((float) $r['money_in_total'], 2, '.', ''), number_format((float) $r['money_out_total'], 2, '.', ''), number_format((float) $r['utilized_credit'], 2, '.', ''), number_format((float) $r['available_credit'], 2, '.', '')]);
            }

            return;
        }

        if ($dataset === 'purchaser_summary') {
            $p = $this->purchaseService->buildSummaryReport($filters['purchase_filters']);
            fputcsv($out, ['Purchaser', 'Credit Notes', 'Vendor Credit (INR)', 'Money IN (INR)', 'Money OUT (INR)']);
            foreach ($p['purchaser_summary'] ?? [] as $r) {
                fputcsv($out, [SpreadsheetSanitizer::sanitizeCell((string) $r['purchaser_name']), $r['credit_notes_count'], number_format((float) $r['vendor_credit_total'], 2, '.', ''), number_format((float) $r['money_in_total'], 2, '.', ''), number_format((float) $r['money_out_total'], 2, '.', '')]);
            }
        }
    }
}
