<?php

declare(strict_types=1);

namespace App\Exports\AllCreditNotes;

use App\Exports\AllCreditNotes\Sheets\AllDailyConsolidatedSheet;
use App\Exports\AllCreditNotes\Sheets\AllOverviewSheet;
use App\Exports\AllCreditNotes\Sheets\AllShopCreditNotesSheet;
use App\Exports\AllCreditNotes\Sheets\AllShopInvoiceReconciliationSheet;
use App\Exports\AllCreditNotes\Sheets\AllShopProductAdjustmentsSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseCreditApplicationsSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseProductAdjustmentsSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchasePurchaserSummarySheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseRegisterSheet;
use App\Exports\PurchaseCreditNotes\Sheets\PurchaseVendorSummarySheet;
use App\Exports\ShopCreditNotes\Sheets\ShopSummarySheet;
use App\Exports\WarehouseCreditNotes\Sheets\WarehouseProductAdjustmentsSheet;
use App\Exports\WarehouseCreditNotes\Sheets\WarehouseRegisterSheet;
use App\Exports\WarehouseCreditNotes\Sheets\WarehouseSummarySheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class AllCreditNotesDetailedExport implements WithMultipleSheets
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
            $sr = $this->report['shop_report'];
            $sheets[] = new AllShopCreditNotesSheet($sr['register_rows'] ?? []);
            $sheets[] = new AllShopInvoiceReconciliationSheet($sr['invoice_reconciliation_rows'] ?? []);
            $sheets[] = new AllShopProductAdjustmentsSheet($sr['product_adjustment_rows'] ?? []);
        }

        if ($active['warehouse'] && $this->report['warehouse_report']) {
            $wr = $this->report['warehouse_report'];
            $sheets[] = new WarehouseRegisterSheet($wr['register_rows'] ?? []);
            $sheets[] = new WarehouseProductAdjustmentsSheet($wr['product_adjustment_rows'] ?? []);
        }

        if ($active['purchase'] && $this->report['purchase_report']) {
            $pr = $this->report['purchase_report'];
            $sheets[] = new PurchaseRegisterSheet($pr['register_rows'] ?? []);
            $sheets[] = new PurchaseProductAdjustmentsSheet($pr['product_adjustment_rows'] ?? []);
            $sheets[] = new PurchaseCreditApplicationsSheet($pr['credit_application_rows'] ?? []);
        }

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
