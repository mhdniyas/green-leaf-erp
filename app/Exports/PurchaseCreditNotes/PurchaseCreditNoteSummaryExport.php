<?php

declare(strict_types=1);

namespace App\Exports\PurchaseCreditNotes;

use App\Exports\PurchaseCreditNotes\Sheets\PurchaseDailySummarySheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseDailyVendorSummarySheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseInventorySummarySheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseOverviewSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchasePurchaserSummarySheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseVendorSummarySheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class PurchaseCreditNoteSummaryExport implements WithMultipleSheets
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
            new PurchaseOverviewSheet($this->report),
            new PurchaseDailySummarySheet($this->report['daily_summary']),
            new PurchaseVendorSummarySheet($this->report['vendor_summary']),
            new PurchaseDailyVendorSummarySheet($this->report['daily_vendor_rows']),
            new PurchasePurchaserSummarySheet($this->report['purchaser_summary']),
            new PurchaseInventorySummarySheet($this->report['inventory_summary']),
        ];
    }
}
