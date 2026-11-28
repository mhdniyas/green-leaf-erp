<?php

declare(strict_types=1);

namespace App\Exports\WarehouseCreditNotes;

use App\Exports\WarehouseCreditNotes\Sheets\WarehouseDailySummarySheet;
use App\Exports\WarehouseCreditNotes\Sheets\WarehouseDailyWarehouseSummarySheet;
use App\Exports\WarehouseCreditNotes\Sheets\WarehouseOverviewSheet;
use App\Exports\WarehouseCreditNotes\Sheets\WarehouseProductAdjustmentsSheet;
use App\Exports\WarehouseCreditNotes\Sheets\WarehouseRegisterSheet;
use App\Exports\WarehouseCreditNotes\Sheets\WarehouseSummarySheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class WarehouseCreditNoteDetailedExport implements WithMultipleSheets
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        private readonly array $report,
    ) {}

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        return [
            new WarehouseOverviewSheet($this->report),
            new WarehouseRegisterSheet($this->report['register_rows']),
            new WarehouseProductAdjustmentsSheet($this->report['product_adjustment_rows']),
            new WarehouseDailySummarySheet($this->report['daily_summary']),
            new WarehouseSummarySheet($this->report['warehouse_summary']),
            new WarehouseDailyWarehouseSummarySheet($this->report['daily_warehouse_rows']),
        ];
    }
}
