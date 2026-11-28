<?php

declare(strict_types=1);

namespace App\Exports\AllCreditNotes\Sheets;

use App\Support\SpreadsheetSanitizer;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AllOverviewSheet implements FromArray, WithColumnWidths, WithStyles, WithTitle
{
    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(private readonly array $report) {}

    public function title(): string
    {
        return 'Overview';
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $o = $this->report['overview'];
        $active = $this->report['filters']['active_modules'];

        $rows = [
            ['Green Leaf ERP — Consolidated All Credit Notes Report'],
            ['Period', SpreadsheetSanitizer::sanitizeCell((string) $o['period_label'])],
            ['Date Range', $o['from_date'].' to '.$o['to_date']],
            ['Generated At', now()->format('d M Y, h:i A')],
            ['Total Authorized Credit Notes (All Active Modules)', (int) $o['total_credit_notes']],
            [],
            ['Module', 'Metric', 'Value', 'Note'],
        ];

        if ($active['shop'] && $o['shop']) {
            $s = $o['shop'];
            $rows[] = ['Shop', 'Approved Credit Notes', (int) $s['total_credit_notes'], 'Accounting date: credit_note_date'];
            $rows[] = ['Shop', 'Total Shop Credit Amount (INR)', (float) $s['total_credit_amount'], 'Excludes debit notes'];
            $rows[] = ['Shop', 'Affected Shops', (int) $s['total_affected_shops'], 'Distinct authorized shops'];
            $rows[] = ['Shop', 'Affected Invoices', (int) $s['total_affected_invoices'], 'Distinct sales invoices'];
        } else {
            $rows[] = ['Shop', 'Status', $this->report['filters']['access']['shop'] ? 'Filtered Out' : 'Restricted', 'Unauthorized or excluded by module filter'];
        }

        if ($active['warehouse'] && $o['warehouse']) {
            $w = $o['warehouse'];
            $rows[] = ['Warehouse', 'Active Credit Notes', (int) $w['total_credit_notes'], 'Accounting date: business_date'];
            $rows[] = ['Warehouse', 'Stock IN Valuation (INR)', (float) $w['stock_in_value'], 'Inventory valuation (line_total)'];
            $rows[] = ['Warehouse', 'Stock OUT FIFO Valuation (INR)', (float) $w['stock_out_value'], 'Inventory valuation (fifo_cost_total)'];
            $rows[] = ['Warehouse', 'Damage FIFO Valuation (INR)', (float) $w['damage_value'], 'Inventory valuation (fifo_cost_total)'];
            $rows[] = ['Warehouse', 'Gross Adjustment Value (INR)', (float) $w['gross_adjustment_value'], 'IN + OUT + Damage'];
            $rows[] = ['Warehouse', 'Net Stock Movement Value (INR)', (float) $w['net_movement_value'], 'IN - OUT - Damage'];
        } else {
            $rows[] = ['Warehouse', 'Status', $this->report['filters']['access']['warehouse'] ? 'Filtered Out' : 'Restricted', 'Unauthorized or excluded by module filter'];
        }

        if ($active['purchase'] && $o['purchase']) {
            $p = $o['purchase'];
            $rows[] = ['Purchase', 'Active Credit Notes (V1 + V2)', (int) $p['total_credit_notes'], 'Accounting date: credit_date'];
            $rows[] = ['Purchase', 'Vendor Credit Amount (INR)', (float) $p['vendor_credit_total'], 'Issued during period'];
            $rows[] = ['Purchase', 'Money IN (INR)', (float) $p['money_in_total'], 'Vendor cash refunds'];
            $rows[] = ['Purchase', 'Money OUT (INR)', (float) $p['money_out_total'], 'Vendor payouts'];
            $rows[] = ['Purchase', 'Affected Vendors', (int) $p['total_affected_vendors'], 'Distinct suppliers'];
            $rows[] = ['Purchase', 'Affected Purchase Invoices', (int) $p['total_affected_invoices'], 'Distinct purchase bills'];
            $rows[] = ['Purchase', 'Utilized Credit (Period Notes) (INR)', (float) $p['period_utilized_credit'], 'Applied from notes issued in period'];
            $rows[] = ['Purchase', 'Available Credit (Period Notes) (INR)', (float) $p['period_available_credit'], 'Remaining from notes issued in period'];
            $rows[] = ['Purchase', 'All-Time Open Credit Balance (INR)', (float) $p['all_time_available_credit'], 'Current all-time open vendor balance'];
        } else {
            $rows[] = ['Purchase', 'Status', $this->report['filters']['access']['purchase'] ? 'Filtered Out' : 'Restricted', 'Unauthorized or excluded by module filter'];
        }

        return $rows;
    }

    /**
     * @return array<string, int|float>
     */
    public function columnWidths(): array
    {
        return ['A' => 16, 'B' => 42, 'C' => 24, 'D' => 44];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A8');

        return [
            1 => ['font' => ['bold' => true, 'size' => 13]],
            7 => ['font' => ['bold' => true]],
        ];
    }
}
