<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Admin;

use App\Exports\WarehouseCreditNotes\WarehouseCreditNoteDetailedExport;
use App\Exports\WarehouseCreditNotes\WarehouseCreditNoteSummaryExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Web\Admin\WarehouseCreditNoteReportRequest;
use App\Models\WarehouseCreditNote;
use App\Services\Warehouse\WarehouseCreditNoteReportService;
use App\Support\SpreadsheetSanitizer;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class WarehouseCreditNoteReportController extends Controller
{
    public function __construct(
        private readonly WarehouseCreditNoteReportService $reportService,
    ) {}

    public function index(WarehouseCreditNoteReportRequest $request): View
    {
        Gate::authorize('viewAny', WarehouseCreditNote::class);

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $warehouses = $this->reportService->getAuthorizedWarehouses($filters['authorized_warehouse_ids']);
        $products = $this->reportService->getProductsForFilter();

        $report = $filters['report_type'] === 'summary'
            ? $this->reportService->buildSummaryReport($filters)
            : $this->reportService->buildDetailedReport($filters, 25);

        return view('admin.cashbook.reports.warehouse.credit_note_report', [
            'report' => $report,
            'filters' => $filters,
            'warehouses' => $warehouses,
            'products' => $products,
        ]);
    }

    public function exportDetailedPdf(WarehouseCreditNoteReportRequest $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', WarehouseCreditNote::class);

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $totalNotes = (clone $this->reportService->baseActiveNotesQuery($filters))->count();

        if ($totalNotes > WarehouseCreditNoteReportService::MAX_DETAILED_PDF_NOTES) {
            return redirect()
                ->route('admin.cashbook.reports.warehouse.credit-notes', $request->validated())
                ->with('error', 'Detailed PDF is limited to '.WarehouseCreditNoteReportService::MAX_DETAILED_PDF_NOTES." notes ({$totalNotes} matched). Please narrow your date range or use Excel/CSV export.");
        }

        $report = $this->reportService->buildDetailedReport($filters, null);

        $filename = SpreadsheetSanitizer::buildFilename(
            'Warehouse-Credit-Notes-Detailed',
            $filters['from_date'],
            $filters['to_date'],
            'pdf',
            $filters['warehouse_code']
        );

        return Pdf::loadView('admin.cashbook.reports.warehouse.pdf.credit_note_detailed', [
            'report' => $report,
        ])->setPaper('a4', 'portrait')->download($filename);
    }

    private const MAX_SUMMARY_PDF_DAYS = 366;

    public function exportSummaryPdf(WarehouseCreditNoteReportRequest $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', WarehouseCreditNote::class);

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $days = Carbon::parse($filters['from_date'])->diffInDays(Carbon::parse($filters['to_date'])) + 1;

        if ($days > self::MAX_SUMMARY_PDF_DAYS) {
            return redirect()
                ->route('admin.cashbook.reports.warehouse.credit-notes', $request->validated())
                ->with('error', 'Summary PDF is limited to '.self::MAX_SUMMARY_PDF_DAYS." days ({$days} days selected). Please narrow your date range or use Summary Excel / CSV export.");
        }

        $report = $this->reportService->buildSummaryReport($filters);

        $filename = SpreadsheetSanitizer::buildFilename(
            'Warehouse-Credit-Notes-Summary',
            $filters['from_date'],
            $filters['to_date'],
            'pdf',
            $filters['warehouse_code']
        );

        return Pdf::loadView('admin.cashbook.reports.warehouse.pdf.credit_note_summary', [
            'report' => $report,
        ])->setPaper('a4', 'portrait')->download($filename);
    }

    private const MAX_DETAILED_EXCEL_NOTES = 2500;

    public function exportDetailedExcel(WarehouseCreditNoteReportRequest $request): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('viewAny', WarehouseCreditNote::class);

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $totalNotes = (clone $this->reportService->baseActiveNotesQuery($filters))->count();

        if ($totalNotes > self::MAX_DETAILED_EXCEL_NOTES) {
            return redirect()
                ->route('admin.cashbook.reports.warehouse.credit-notes', $request->validated())
                ->with('error', 'Detailed Excel is limited to '.self::MAX_DETAILED_EXCEL_NOTES." notes ({$totalNotes} matched). Please narrow your date range or use Detailed CSV / ZIP export.");
        }

        $report = $this->reportService->buildDetailedReport($filters, null);

        $filename = SpreadsheetSanitizer::buildFilename(
            'Warehouse-Credit-Notes-Detailed',
            $filters['from_date'],
            $filters['to_date'],
            'xlsx',
            $filters['warehouse_code']
        );

        return Excel::download(new WarehouseCreditNoteDetailedExport($report), $filename);
    }

    public function exportSummaryExcel(WarehouseCreditNoteReportRequest $request): BinaryFileResponse
    {
        Gate::authorize('viewAny', WarehouseCreditNote::class);

        $filters = $this->reportService->resolveFilters($request->validated(), $request->user());
        $report = $this->reportService->buildSummaryReport($filters);

        $filename = SpreadsheetSanitizer::buildFilename(
            'Warehouse-Credit-Notes-Summary',
            $filters['from_date'],
            $filters['to_date'],
            'xlsx',
            $filters['warehouse_code']
        );

        return Excel::download(new WarehouseCreditNoteSummaryExport($report), $filename);
    }

    public function exportDetailedCsv(WarehouseCreditNoteReportRequest $request): StreamedResponse|BinaryFileResponse
    {
        Gate::authorize('viewAny', WarehouseCreditNote::class);

        $validated = $request->validated();
        $dataset = (string) ($validated['dataset'] ?? 'register');
        $filters = $this->reportService->resolveFilters($validated, $request->user());

        if ($dataset === 'bundle') {
            return $this->downloadCsvBundle(
                'Warehouse-Credit-Notes-Detailed-CSV',
                $filters,
                [
                    SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Register', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']) => $this->streamRegisterCsvGenerator($filters),
                    SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Product-Adjustments', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']) => $this->streamAdjustmentsCsvGenerator($filters),
                ]
            );
        }

        if ($dataset === 'adjustments') {
            $filename = SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Product-Adjustments', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']);

            return $this->streamCsvRows($this->streamAdjustmentsCsvGenerator($filters), $filename);
        }

        $filename = SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Register', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']);

        return $this->streamCsvRows($this->streamRegisterCsvGenerator($filters), $filename);
    }

    public function exportSummaryCsv(WarehouseCreditNoteReportRequest $request): StreamedResponse|BinaryFileResponse
    {
        Gate::authorize('viewAny', WarehouseCreditNote::class);

        $validated = $request->validated();
        $dataset = (string) ($validated['dataset'] ?? 'daily');
        $filters = $this->reportService->resolveFilters($validated, $request->user());
        $report = $this->reportService->buildSummaryReport($filters);

        if ($dataset === 'bundle') {
            return $this->downloadCsvBundle(
                'Warehouse-Credit-Notes-Summary-CSV',
                $filters,
                [
                    SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Daily-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']) => $this->buildDailySummaryCsv($report['daily_summary']),
                    SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Warehouse-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']) => $this->buildWarehouseSummaryCsv($report['warehouse_summary']),
                    SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Daily-Warehouse-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']) => $this->buildDailyWarehouseSummaryCsv($report['daily_warehouse_rows']),
                ]
            );
        }

        if ($dataset === 'warehouse') {
            $filename = SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Warehouse-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']);

            return $this->streamCsvRows($this->buildWarehouseSummaryCsv($report['warehouse_summary']), $filename);
        }

        if ($dataset === 'daily_warehouse') {
            $filename = SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Daily-Warehouse-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']);

            return $this->streamCsvRows($this->buildDailyWarehouseSummaryCsv($report['daily_warehouse_rows']), $filename);
        }

        $filename = SpreadsheetSanitizer::buildFilename('Warehouse-Credit-Notes-Daily-Summary', $filters['from_date'], $filters['to_date'], 'csv', $filters['warehouse_code']);

        return $this->streamCsvRows($this->buildDailySummaryCsv($report['daily_summary']), $filename);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return iterable<int, array<int, string|int>>
     */
    private function streamRegisterCsvGenerator(array $filters): iterable
    {
        yield [
            'Business Date',
            'Warehouse Code',
            'Warehouse Name',
            'Credit Note Number',
            'Inventory Action',
            'Reason',
            'Remarks',
            'Journal Entry Ref',
            'Finalized By',
            'Finalized At',
            'Stock IN Value',
            'Stock OUT Value',
            'Damage Value',
            'Gross Adjustment Value',
            'Status',
        ];

        foreach ($this->reportService->streamRegisterRows($filters) as $row) {
            yield [
                $row['business_date'],
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_code']),
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_name']),
                SpreadsheetSanitizer::sanitizeCell($row['credit_note_number']),
                SpreadsheetSanitizer::sanitizeCell($row['inventory_action_label']),
                SpreadsheetSanitizer::sanitizeCell($row['reason']),
                SpreadsheetSanitizer::sanitizeCell($row['remarks']),
                SpreadsheetSanitizer::sanitizeCell($row['journal_entry_ref']),
                SpreadsheetSanitizer::sanitizeCell($row['finalized_by']),
                $row['finalized_at'],
                number_format((float) $row['stock_in_value'], 2, '.', ''),
                number_format((float) $row['stock_out_value'], 2, '.', ''),
                number_format((float) $row['damage_value'], 2, '.', ''),
                number_format((float) $row['gross_adjustment_value'], 2, '.', ''),
                SpreadsheetSanitizer::sanitizeCell($row['status']),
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
            'Business Date',
            'Warehouse Code',
            'Warehouse Name',
            'Credit Note Number',
            'Product Code',
            'Product Name',
            'Grade',
            'Inventory Action',
            'Quantity',
            'Unit',
            'Base Quantity',
            'Valuation Rate',
            'Stock IN Value',
            'FIFO Cost',
            'Wastage Ref',
        ];

        foreach ($this->reportService->streamProductAdjustmentRows($filters) as $row) {
            yield [
                $row['business_date'],
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_code']),
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_name']),
                SpreadsheetSanitizer::sanitizeCell($row['credit_note_number']),
                SpreadsheetSanitizer::sanitizeCell($row['product_code']),
                SpreadsheetSanitizer::sanitizeCell($row['product_name']),
                SpreadsheetSanitizer::sanitizeCell($row['grade']),
                SpreadsheetSanitizer::sanitizeCell($row['inventory_action']),
                number_format((float) $row['quantity'], 3, '.', ''),
                SpreadsheetSanitizer::sanitizeCell($row['unit']),
                number_format((float) $row['base_qty'], 3, '.', ''),
                number_format((float) $row['valuation_rate'], 2, '.', ''),
                number_format((float) $row['stock_in_value'], 2, '.', ''),
                number_format((float) $row['fifo_cost'], 2, '.', ''),
                SpreadsheetSanitizer::sanitizeCell($row['wastage_ref']),
            ];
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string|int>>
     */
    private function buildDailySummaryCsv(array $rows): array
    {
        $csv = [['Date', 'Warehouses', 'Credit Notes', 'Stock IN Value', 'Stock OUT Value', 'Damage Value', 'Gross Adjustment Value']];
        foreach ($rows as $row) {
            $csv[] = [
                $row['date'],
                (int) $row['warehouses_count'],
                (int) $row['credit_notes_count'],
                number_format((float) $row['stock_in_value'], 2, '.', ''),
                number_format((float) $row['stock_out_value'], 2, '.', ''),
                number_format((float) $row['damage_value'], 2, '.', ''),
                number_format((float) $row['gross_adjustment_value'], 2, '.', ''),
            ];
        }

        return $csv;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string|int>>
     */
    private function buildWarehouseSummaryCsv(array $rows): array
    {
        $csv = [['Warehouse Code', 'Warehouse Name', 'Credit Notes', 'Stock IN Value', 'Stock OUT Value', 'Damage Value', 'Gross Adjustment Value']];
        foreach ($rows as $row) {
            $csv[] = [
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_code']),
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_name']),
                (int) $row['credit_notes_count'],
                number_format((float) $row['stock_in_value'], 2, '.', ''),
                number_format((float) $row['stock_out_value'], 2, '.', ''),
                number_format((float) $row['damage_value'], 2, '.', ''),
                number_format((float) $row['gross_adjustment_value'], 2, '.', ''),
            ];
        }

        return $csv;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, string|int>>
     */
    private function buildDailyWarehouseSummaryCsv(array $rows): array
    {
        $csv = [['Date', 'Warehouse Code', 'Warehouse Name', 'Credit Notes', 'Stock IN Value', 'Stock OUT Value', 'Damage Value', 'Gross Adjustment Value']];
        foreach ($rows as $row) {
            $csv[] = [
                $row['date'],
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_code']),
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_name']),
                (int) $row['credit_notes_count'],
                number_format((float) $row['stock_in_value'], 2, '.', ''),
                number_format((float) $row['stock_out_value'], 2, '.', ''),
                number_format((float) $row['damage_value'], 2, '.', ''),
                number_format((float) $row['gross_adjustment_value'], 2, '.', ''),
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
            $filters['warehouse_code']
        );

        $tempPath = tempnam(sys_get_temp_dir(), 'wcn_csv_');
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
}
