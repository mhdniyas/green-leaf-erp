<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Admin;

use App\Exports\PurchaseCreditNotes\PurchaseCreditNoteDetailedExport;
use App\Exports\PurchaseCreditNotes\PurchaseCreditNoteSummaryExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Web\Admin\PurchaseCreditNoteReportRequest;
use App\Models\User;
use App\Services\Purchasing\PurchaseCreditNoteReportService;
use App\Support\CashbookAccess;
use App\Support\SpreadsheetSanitizer;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class PurchaseCreditNoteReportController extends Controller
{
    public function __construct(
        private readonly PurchaseCreditNoteReportService $reportService,
    ) {}

    public function index(PurchaseCreditNoteReportRequest $request): View
    {
        $this->ensureAuthorized($request->user());

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $suppliers = $this->reportService->getAuthorizedSuppliers($filters['authorized_supplier_ids']);
        $purchasers = $this->reportService->getPurchasersForFilter();

        $report = $filters['report_type'] === 'summary'
            ? $this->reportService->buildSummaryReport($filters)
            : $this->reportService->buildDetailedReport($filters, 25);

        return view('admin.cashbook.reports.purchase.credit_note_report', [
            'report' => $report,
            'filters' => $filters,
            'suppliers' => $suppliers,
            'purchasers' => $purchasers,
        ]);
    }

    public function exportDetailedPdf(PurchaseCreditNoteReportRequest $request): Response|RedirectResponse
    {
        $this->ensureAuthorized($request->user());

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $totalNotes = (clone $this->reportService->baseActiveNotesQuery($filters))->count();

        if ($totalNotes > PurchaseCreditNoteReportService::MAX_DETAILED_PDF_NOTES) {
            return redirect()
                ->route('admin.cashbook.reports.purchase.credit-notes', $request->validated())
                ->with('error', 'Detailed PDF is limited to '.PurchaseCreditNoteReportService::MAX_DETAILED_PDF_NOTES." notes ({$totalNotes} matched). Please narrow your date range or use Excel/CSV export.");
        }

        $report = $this->reportService->buildDetailedReport($filters, null);

        $filename = SpreadsheetSanitizer::buildFilename(
            'Purchase-Credit-Notes-Detailed',
            $filters['from_date'],
            $filters['to_date'],
            'pdf',
            $filters['supplier_code']
        );

        return Pdf::loadView('admin.cashbook.reports.purchase.pdf.credit_note_detailed', [
            'report' => $report,
        ])->setPaper('a4', 'portrait')->download($filename);
    }

    private const MAX_SUMMARY_PDF_DAYS = 366;

    public function exportSummaryPdf(PurchaseCreditNoteReportRequest $request): Response|RedirectResponse
    {
        $this->ensureAuthorized($request->user());

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $days = Carbon::parse($filters['from_date'])->diffInDays(Carbon::parse($filters['to_date'])) + 1;

        if ($days > self::MAX_SUMMARY_PDF_DAYS) {
            return redirect()
                ->route('admin.cashbook.reports.purchase.credit-notes', $request->validated())
                ->with('error', 'Summary PDF is limited to '.self::MAX_SUMMARY_PDF_DAYS." days ({$days} days selected). Please narrow your date range or use Summary Excel / CSV export.");
        }

        $report = $this->reportService->buildSummaryReport($filters);

        $filename = SpreadsheetSanitizer::buildFilename(
            'Purchase-Credit-Notes-Summary',
            $filters['from_date'],
            $filters['to_date'],
            'pdf',
            $filters['supplier_code']
        );

        return Pdf::loadView('admin.cashbook.reports.purchase.pdf.credit_note_summary', [
            'report' => $report,
        ])->setPaper('a4', 'portrait')->download($filename);
    }

    private const MAX_DETAILED_EXCEL_NOTES = 2500;

    public function exportDetailedExcel(PurchaseCreditNoteReportRequest $request): BinaryFileResponse|RedirectResponse
    {
        $this->ensureAuthorized($request->user());

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $totalNotes = (clone $this->reportService->baseActiveNotesQuery($filters))->count();

        if ($totalNotes > self::MAX_DETAILED_EXCEL_NOTES) {
            return redirect()
                ->route('admin.cashbook.reports.purchase.credit-notes', $request->validated())
                ->with('error', 'Detailed Excel is limited to '.self::MAX_DETAILED_EXCEL_NOTES." notes ({$totalNotes} matched). Please narrow your date range or use Detailed CSV / ZIP export.");
        }

        $report = $this->reportService->buildDetailedReport($filters, null);

        $filename = SpreadsheetSanitizer::buildFilename(
            'Purchase-Credit-Notes-Detailed',
            $filters['from_date'],
            $filters['to_date'],
            'xlsx',
            $filters['supplier_code']
        );

        return Excel::download(new PurchaseCreditNoteDetailedExport($report), $filename);
    }

    public function exportSummaryExcel(PurchaseCreditNoteReportRequest $request): BinaryFileResponse
    {
        $this->ensureAuthorized($request->user());

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $report = $this->reportService->buildSummaryReport($filters);

        $filename = SpreadsheetSanitizer::buildFilename(
            'Purchase-Credit-Notes-Summary',
            $filters['from_date'],
            $filters['to_date'],
            'xlsx',
            $filters['supplier_code']
        );

        return Excel::download(new PurchaseCreditNoteSummaryExport($report), $filename);
    }

    public function exportDetailedCsv(PurchaseCreditNoteReportRequest $request): StreamedResponse|BinaryFileResponse
    {
        $this->ensureAuthorized($request->user());

        $validated = $request->validated();
        $dataset = (string) ($validated['dataset'] ?? 'register');
        $filters = $this->reportService->resolveFilters($validated, $request->user());

        if ($dataset === 'bundle') {
            return $this->downloadCsvBundle(
                'Purchase-Credit-Notes-Detailed-CSV',
                $filters,
                [
                    SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Register', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']) => $this->streamRegisterCsvGenerator($filters),
                    SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Product-Adjustments', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']) => $this->streamAdjustmentsCsvGenerator($filters),
                    SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Applications', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']) => $this->streamApplicationsCsvGenerator($filters),
                ]
            );
        }

        if ($dataset === 'adjustments') {
            $filename = SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Product-Adjustments', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']);

            return $this->streamCsvRows($this->streamAdjustmentsCsvGenerator($filters), $filename);
        }

        if ($dataset === 'applications') {
            $filename = SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Applications', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']);

            return $this->streamCsvRows($this->streamApplicationsCsvGenerator($filters), $filename);
        }

        $filename = SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Register', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']);

        return $this->streamCsvRows($this->streamRegisterCsvGenerator($filters), $filename);
    }

    public function exportSummaryCsv(PurchaseCreditNoteReportRequest $request): StreamedResponse|BinaryFileResponse
    {
        $this->ensureAuthorized($request->user());

        $validated = $request->validated();
        $dataset = (string) ($validated['dataset'] ?? 'daily');
        $filters = $this->reportService->resolveFilters($validated, $request->user());
        $report = $this->reportService->buildSummaryReport($filters);

        if ($dataset === 'bundle') {
            return $this->downloadCsvBundle(
                'Purchase-Credit-Notes-Summary-CSV',
                $filters,
                [
                    SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Daily-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']) => $this->buildDailySummaryCsv($report['daily_summary']),
                    SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Vendor-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']) => $this->buildVendorSummaryCsv($report['vendor_summary']),
                    SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Daily-Vendor-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']) => $this->buildDailyVendorSummaryCsv($report['daily_vendor_rows']),
                    SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Purchaser-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']) => $this->buildPurchaserSummaryCsv($report['purchaser_summary']),
                ]
            );
        }

        if ($dataset === 'vendor') {
            return $this->streamCsvRows($this->buildVendorSummaryCsv($report['vendor_summary']), SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Vendor-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']));
        }

        if ($dataset === 'daily_vendor') {
            return $this->streamCsvRows($this->buildDailyVendorSummaryCsv($report['daily_vendor_rows']), SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Daily-Vendor-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']));
        }

        if ($dataset === 'purchaser') {
            return $this->streamCsvRows($this->buildPurchaserSummaryCsv($report['purchaser_summary']), SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Purchaser-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']));
        }

        return $this->streamCsvRows($this->buildDailySummaryCsv($report['daily_summary']), SpreadsheetSanitizer::buildFilename('Purchase-Credit-Notes-Daily-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['supplier_code']));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return iterable<int, array<int, string|int>>
     */
    private function streamRegisterCsvGenerator(array $filters): iterable
    {
        yield [
            'Credit Date', 'Vendor Code', 'Vendor Name', 'Invoice Number', 'Credit Note Number',
            'Vendor Ref', 'Purchaser', 'Version', 'Reason', 'Money Effect', 'Inventory Action',
            'Total Amount', 'Utilized Credit', 'Available Credit', 'Utilization Status', 'Created By', 'Notes',
        ];

        foreach ($this->reportService->streamRegisterRows($filters) as $row) {
            yield [
                $row['credit_date'],
                SpreadsheetSanitizer::sanitizeCell($row['vendor_code']),
                SpreadsheetSanitizer::sanitizeCell($row['vendor_name']),
                SpreadsheetSanitizer::sanitizeCell($row['invoice_number']),
                SpreadsheetSanitizer::sanitizeCell($row['credit_note_number']),
                SpreadsheetSanitizer::sanitizeCell($row['vendor_credit_note_ref']),
                SpreadsheetSanitizer::sanitizeCell($row['purchaser']),
                $row['accounting_version'],
                SpreadsheetSanitizer::sanitizeCell($row['reason']),
                $row['money_effect'],
                $row['inventory_action'],
                number_format((float) $row['total_amount'], 2, '.', ''),
                number_format((float) $row['utilized_credit'], 2, '.', ''),
                number_format((float) $row['available_credit'], 2, '.', ''),
                SpreadsheetSanitizer::sanitizeCell($row['utilization_status']),
                SpreadsheetSanitizer::sanitizeCell($row['created_by']),
                SpreadsheetSanitizer::sanitizeCell($row['notes']),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return iterable<int, array<int, string>>
     */
    private function streamAdjustmentsCsvGenerator(array $filters): iterable
    {
        yield [
            'Credit Date', 'Vendor Code', 'Vendor Name', 'Credit Note Number', 'Invoice Number',
            'Product Code', 'Product Name', 'Grade', 'Quantity', 'Unit', 'Base Quantity',
            'Unit Price', 'Line Total', 'Inventory Action', 'Stock Movement Ref', 'Wastage Ref',
        ];

        foreach ($this->reportService->streamProductAdjustmentRows($filters) as $row) {
            yield [
                $row['credit_date'],
                SpreadsheetSanitizer::sanitizeCell($row['vendor_code']),
                SpreadsheetSanitizer::sanitizeCell($row['vendor_name']),
                SpreadsheetSanitizer::sanitizeCell($row['credit_note_number']),
                SpreadsheetSanitizer::sanitizeCell($row['invoice_number']),
                SpreadsheetSanitizer::sanitizeCell($row['product_code']),
                SpreadsheetSanitizer::sanitizeCell($row['product_name']),
                SpreadsheetSanitizer::sanitizeCell($row['grade']),
                number_format((float) $row['quantity'], 3, '.', ''),
                SpreadsheetSanitizer::sanitizeCell($row['unit']),
                number_format((float) $row['base_qty'], 3, '.', ''),
                number_format((float) $row['unit_price'], 2, '.', ''),
                number_format((float) $row['line_total'], 2, '.', ''),
                SpreadsheetSanitizer::sanitizeCell($row['inventory_action']),
                SpreadsheetSanitizer::sanitizeCell($row['stock_movement_ref']),
                SpreadsheetSanitizer::sanitizeCell($row['wastage_ref']),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return iterable<int, array<int, string>>
     */
    private function streamApplicationsCsvGenerator(array $filters): iterable
    {
        yield ['Credit Date', 'Credit Note Number', 'Vendor Code', 'Vendor Name', 'Settlement Number', 'Settlement Date', 'Invoice Number', 'Applied Amount'];

        foreach ($this->reportService->streamCreditApplicationRows($filters) as $row) {
            yield [
                $row['credit_date'],
                SpreadsheetSanitizer::sanitizeCell($row['credit_note_number']),
                SpreadsheetSanitizer::sanitizeCell($row['vendor_code']),
                SpreadsheetSanitizer::sanitizeCell($row['vendor_name']),
                SpreadsheetSanitizer::sanitizeCell($row['settlement_number']),
                $row['settlement_date'],
                SpreadsheetSanitizer::sanitizeCell($row['invoice_number']),
                number_format((float) $row['applied_amount'], 2, '.', ''),
            ];
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string|int>>
     */
    private function buildDailySummaryCsv(array $rows): array
    {
        $csv = [['Date', 'Vendors', 'Invoices', 'Credit Notes', 'Vendor Credit', 'Money IN', 'Money OUT']];
        foreach ($rows as $r) {
            $csv[] = [
                $r['date'], (int) $r['vendors_count'], (int) $r['invoices_count'], (int) $r['credit_notes_count'],
                number_format((float) $r['vendor_credit_total'], 2, '.', ''),
                number_format((float) $r['money_in_total'], 2, '.', ''),
                number_format((float) $r['money_out_total'], 2, '.', ''),
            ];
        }

        return $csv;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string|int>>
     */
    private function buildVendorSummaryCsv(array $rows): array
    {
        $csv = [['Vendor Code', 'Vendor Name', 'Affected Invoices', 'Credit Notes', 'Vendor Credit', 'Money IN', 'Money OUT', 'Utilized Credit', 'Available Credit']];
        foreach ($rows as $r) {
            $csv[] = [
                SpreadsheetSanitizer::sanitizeCell($r['vendor_code']),
                SpreadsheetSanitizer::sanitizeCell($r['vendor_name']),
                (int) $r['invoices_count'], (int) $r['credit_notes_count'],
                number_format((float) $r['vendor_credit_total'], 2, '.', ''),
                number_format((float) $r['money_in_total'], 2, '.', ''),
                number_format((float) $r['money_out_total'], 2, '.', ''),
                number_format((float) $r['utilized_credit'], 2, '.', ''),
                number_format((float) $r['available_credit'], 2, '.', ''),
            ];
        }

        return $csv;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string|int>>
     */
    private function buildDailyVendorSummaryCsv(array $rows): array
    {
        $csv = [['Date', 'Vendor Code', 'Vendor Name', 'Invoices', 'Credit Notes', 'Vendor Credit', 'Money IN', 'Money OUT']];
        foreach ($rows as $r) {
            $csv[] = [
                $r['date'],
                SpreadsheetSanitizer::sanitizeCell($r['vendor_code']),
                SpreadsheetSanitizer::sanitizeCell($r['vendor_name']),
                (int) $r['invoices_count'], (int) $r['credit_notes_count'],
                number_format((float) $r['vendor_credit_total'], 2, '.', ''),
                number_format((float) $r['money_in_total'], 2, '.', ''),
                number_format((float) $r['money_out_total'], 2, '.', ''),
            ];
        }

        return $csv;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string|int>>
     */
    private function buildPurchaserSummaryCsv(array $rows): array
    {
        $csv = [['Purchaser', 'Affected Vendors', 'Affected Invoices', 'Credit Notes', 'Vendor Credit', 'Money IN', 'Money OUT']];
        foreach ($rows as $r) {
            $csv[] = [
                SpreadsheetSanitizer::sanitizeCell($r['purchaser_name']),
                (int) $r['vendors_count'], (int) $r['invoices_count'], (int) $r['credit_notes_count'],
                number_format((float) $r['vendor_credit_total'], 2, '.', ''),
                number_format((float) $r['money_in_total'], 2, '.', ''),
                number_format((float) $r['money_out_total'], 2, '.', ''),
            ];
        }

        return $csv;
    }

    /**
     * @param  iterable<int, array<int, string|int>>  $rows
     */
    private function streamCsvRows(iterable $rows, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }
            fwrite($handle, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($handle, $row, ',', '"', '\\');
            }
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, iterable<int, array<int, string|int>>>  $datasets
     */
    private function downloadCsvBundle(string $prefix, array $filters, array $datasets): BinaryFileResponse
    {
        $zipFilename = SpreadsheetSanitizer::buildFilename(
            $prefix,
            $filters['from_date'],
            $filters['to_date'],
            'zip',
            $filters['supplier_code']
        );

        $tempPath = tempnam(sys_get_temp_dir(), 'pcn_csv_');
        $zip = new ZipArchive;
        $zip->open($tempPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($datasets as $csvName => $rows) {
            $stream = fopen('php://temp', 'r+');
            if ($stream !== false) {
                fwrite($stream, "\xEF\xBB\xBF");
                foreach ($rows as $row) {
                    fputcsv($stream, $row, ',', '"', '\\');
                }
                rewind($stream);
                $content = stream_get_contents($stream);
                fclose($stream);
                if ($content !== false) {
                    $zip->addFromString($csvName, $content);
                }
            }
        }

        $zip->close();

        return response()->download($tempPath, $zipFilename, [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }

    private function ensureAuthorized(?User $user): void
    {
        abort_unless(
            $user instanceof User && (
                $user->isMainAdmin()
                || $user->hasRole('admin')
                || $user->hasRole('super_admin')
                || $user->can(CashbookAccess::ReconciliationView)
            ),
            403
        );
    }
}
