<?php

declare(strict_types=1);

namespace App\Exports\AllCreditNotes;

use App\Exports\AllCreditNotes\Sheets\AllDailyConsolidatedSheet;
use App\Exports\AllCreditNotes\Sheets\AllOverviewSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchasePurchaserSummarySheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseVendorSummarySheet;
use App\Exports\ShopCreditNotes\Sheets\ShopSummarySheet;
use App\Exports\WarehouseCreditNotes\Sheets\WarehouseSummarySheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class AllCreditNotesSummaryExport implements WithMultipleSheets
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(private readonly array $report) {}

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        $active = $this->report['filters']['active_modules'];

        $sheets = [
            new AllOverviewSheet($this->report),
            new AllDailyConsolidatedSheet(
                $this->report['daily_consolidated'],
                $this->report['daily_totals'],
            ),
        ];

        if ($active['shop'] && $this->report['shop_report']) {
            $sheets[] = new ShopSummarySheet($this->report['shop_report']['shop_summary'] ?? []);
        }

        if ($active['warehouse'] && $this->report['warehouse_report']) {
            $sheets[] = new WarehouseSummarySheet($this->report['warehouse_report']['warehouse_summary'] ?? []);
        }

        if ($active['purchase'] && $this->report['purchase_report']) {
            $sheets[] = new PurchaseVendorSummarySheet($this->report['purchase_report']['vendor_summary'] ?? []);
            $sheets[] = new PurchasePurchaserSummarySheet($this->report['purchase_report']['purchaser_summary'] ?? []);
        }

        return $sheets;
    }
}
