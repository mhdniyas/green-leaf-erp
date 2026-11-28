<?php

declare(strict_types=1);

namespace App\Exports\PurchaseCreditNotes;

use App\Exports\PurchaseCreditNotes\Sheets\PurchaseCreditApplicationsSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseDailySummarySheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseDailyVendorSummarySheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseOverviewSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseProductAdjustmentsSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchasePurchaserSummarySheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseRegisterSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseVendorSummarySheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class PurchaseCreditNoteDetailedExport implements WithMultipleSheets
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
            new PurchaseRegisterSheet($this->report['register_rows']),
            new PurchaseProductAdjustmentsSheet($this->report['product_adjustment_rows']),
            new PurchaseCreditApplicationsSheet($this->report['credit_application_rows']),
            new PurchaseDailySummarySheet($this->report['daily_summary']),
            new PurchaseVendorSummarySheet($this->report['vendor_summary']),
            new PurchaseDailyVendorSummarySheet($this->report['daily_vendor_rows']),
            new PurchasePurchaserSummarySheet($this->report['purchaser_summary']),
        ];
    }
}
