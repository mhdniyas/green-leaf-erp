<?php

declare(strict_types=1);

namespace App\Services\Cashbook;

use App\Models\User;
use App\Services\Purchasing\PurchaseCreditNoteReportService;
use App\Services\ShopInvoices\ShopCreditNoteReportService;
use App\Services\Warehouse\WarehouseCreditNoteReportService;
use App\Support\CashbookAccess;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class AllCreditNotesReportService
{
    public const MAX_DETAILED_PDF_NOTES = 400;

    public const MAX_DETAILED_PDF_ITEM_ROWS = 1500;

    public function __construct(
        private readonly ShopCreditNoteReportService $shopService,
        private readonly WarehouseCreditNoteReportService $warehouseService,
        private readonly PurchaseCreditNoteReportService $purchaseService,
    ) {}

    /**
     * Resolve independent module-level permissions for the given user.
     *
     * @return array{shop: bool, warehouse: bool, purchase: bool}
     */
    public function resolveModuleAccess(?User $user): array
    {
        if (! $user) {
            return ['shop' => false, 'warehouse' => false, 'purchase' => false];
        }

        $isAdmin = (method_exists($user, 'isMainAdmin') && $user->isMainAdmin())
            || $user->hasRole('admin')
            || $user->hasRole('super_admin');

        if ($isAdmin) {
            return ['shop' => true, 'warehouse' => true, 'purchase' => true];
        }

        return [
            'shop' => $user->can(CashbookAccess::ReportsView),
            'warehouse' => $user->can(CashbookAccess::WarehouseCreditNotesView),
            'purchase' => $user->can(CashbookAccess::ReconciliationView),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function resolveFilters(array $input, ?User $user = null): array
    {
        $access = $this->resolveModuleAccess($user);
        if (! $access['shop'] && ! $access['warehouse'] && ! $access['purchase']) {
            abort(403, 'You are not authorized to view any Credit Note report module.');
        }

        $requestedModule = (string) ($input['module'] ?? 'all');
        if (! in_array($requestedModule, ['all', 'shop', 'warehouse', 'purchase'], true)) {
            $requestedModule = 'all';
        }

        if ($requestedModule !== 'all' && ! ($access[$requestedModule] ?? false)) {
            abort(403, 'You are not authorized to view the selected credit note module.');
        }

        $activeModules = [
            'shop' => $access['shop'] && ($requestedModule === 'all' || $requestedModule === 'shop'),
            'warehouse' => $access['warehouse'] && ($requestedModule === 'all' || $requestedModule === 'warehouse'),
            'purchase' => $access['purchase'] && ($requestedModule === 'all' || $requestedModule === 'purchase'),
        ];

        $timeframe = (string) ($input['timeframe'] ?? 'today');
        if (! in_array($timeframe, ['today', 'yesterday', 'this_week', 'this_month', 'custom'], true)) {
            $timeframe = 'today';
        }

        $today = now();
        [$fromDate, $toDate] = match ($timeframe) {
            'today' => [$today->toDateString(), $today->toDateString()],
            'yesterday' => [$today->copy()->subDay()->toDateString(), $today->copy()->subDay()->toDateString()],
            'this_week' => [$today->copy()->startOfWeek()->toDateString(), $today->toDateString()],
            'this_month' => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
            'custom' => [
                ! empty($input['from_date']) ? Carbon::parse((string) $input['from_date'])->toDateString() : $today->toDateString(),
                ! empty($input['to_date']) ? Carbon::parse((string) $input['to_date'])->toDateString() : $today->toDateString(),
            ],
        };

        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $reportType = (string) ($input['report_type'] ?? 'summary');
        if (! in_array($reportType, ['detailed', 'summary'], true)) {
            $reportType = 'summary';
        }

        $sharedDateInput = [
            'timeframe' => 'custom',
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'report_type' => $reportType,
        ];

        $shopFilters = null;
        if ($activeModules['shop']) {
            $shopFilters = $this->shopService->resolveFilters(array_merge($sharedDateInput, [
                'shop_id' => $input['shop_id'] ?? null,
            ]), $user);
        } elseif (! empty($input['shop_id'])) {
            abort(403, 'You are not authorized to filter by shop.');
        }

        $warehouseFilters = null;
        if ($activeModules['warehouse']) {
            $warehouseFilters = $this->warehouseService->resolveFilters(array_merge($sharedDateInput, [
                'warehouse_id' => $input['warehouse_id'] ?? null,
            ]), $user);
        } elseif (! empty($input['warehouse_id'])) {
            abort(403, 'You are not authorized to filter by warehouse.');
        }

        $purchaseFilters = null;
        if ($activeModules['purchase']) {
            $purchaseFilters = $this->purchaseService->resolveFilters(array_merge($sharedDateInput, [
                'supplier_id' => $input['supplier_id'] ?? null,
                'purchaser_id' => $input['purchaser_id'] ?? null,
            ]), $user);
        } elseif (! empty($input['supplier_id']) || ! empty($input['purchaser_id'])) {
            abort(403, 'You are not authorized to filter by vendor or purchaser.');
        }

        $fromCarbon = Carbon::parse($fromDate);
        $toCarbon = Carbon::parse($toDate);
        $periodLabel = $fromDate === $toDate
            ? $fromCarbon->format('d M Y')
            : $fromCarbon->format('d M Y').' - '.$toCarbon->format('d M Y');

        return [
            'timeframe' => $timeframe,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'period_label' => $periodLabel,
            'report_type' => $reportType,
            'module' => $requestedModule,
            'access' => $access,
            'active_modules' => $activeModules,
            'shop_id' => $shopFilters['shop_id'] ?? null,
            'warehouse_id' => $warehouseFilters['warehouse_id'] ?? null,
            'supplier_id' => $purchaseFilters['supplier_id'] ?? null,
            'purchaser_id' => $purchaseFilters['purchaser_id'] ?? null,
            'shop_filters' => $shopFilters,
            'warehouse_filters' => $warehouseFilters,
            'purchase_filters' => $purchaseFilters,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, Collection<int, mixed>>
     */
    public function getFilterOptions(array $filters): array
    {
        return [
            'shops' => $filters['active_modules']['shop'] && $filters['shop_filters']
                ? $this->shopService->getAuthorizedShops($filters['shop_filters']['authorized_shop_ids'])
                : collect(),
            'warehouses' => $filters['active_modules']['warehouse'] && $filters['warehouse_filters']
                ? $this->warehouseService->getAuthorizedWarehouses($filters['warehouse_filters']['authorized_warehouse_ids'])
                : collect(),
            'suppliers' => $filters['active_modules']['purchase'] && $filters['purchase_filters']
                ? $this->purchaseService->getAuthorizedSuppliers($filters['purchase_filters']['authorized_supplier_ids'])
                : collect(),
            'purchasers' => $filters['active_modules']['purchase']
                ? $this->purchaseService->getPurchasersForFilter()
                : collect(),
        ];
    }

    /**
     * Build consolidated summary report by orchestrating authorized module services.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildSummaryReport(array $filters): array
    {
        $active = $filters['active_modules'];

        $shopSummary = $active['shop'] && $filters['shop_filters']
            ? $this->shopService->buildSummaryReport($filters['shop_filters'])
            : null;

        $warehouseSummary = $active['warehouse'] && $filters['warehouse_filters']
            ? $this->warehouseService->buildSummaryReport($filters['warehouse_filters'])
            : null;

        $purchaseSummary = $active['purchase'] && $filters['purchase_filters']
            ? $this->purchaseService->buildSummaryReport($filters['purchase_filters'])
            : null;

        $shopCount = $shopSummary ? (int) $shopSummary['overview']['total_credit_notes'] : 0;
        $warehouseCount = $warehouseSummary ? (int) $warehouseSummary['overview']['total_credit_notes'] : 0;
        $purchaseCount = $purchaseSummary ? (int) $purchaseSummary['overview']['total_credit_notes'] : 0;

        $shopDaily = $shopSummary ? collect($shopSummary['daily_summary'])->keyBy('date') : collect();
        $warehouseDaily = $warehouseSummary ? collect($warehouseSummary['daily_summary'])->keyBy('date') : collect();
        $purchaseDaily = $purchaseSummary ? collect($purchaseSummary['daily_summary'])->keyBy('date') : collect();

        $dailyConsolidated = [];
        $totals = [
            'shop_count' => 0,
            'shop_amount' => 0.0,
            'warehouse_count' => 0,
            'warehouse_in' => 0.0,
            'warehouse_out' => 0.0,
            'warehouse_damage' => 0.0,
            'warehouse_gross' => 0.0,
            'purchase_count' => 0,
            'purchase_vendor_credit' => 0.0,
            'purchase_money_in' => 0.0,
            'purchase_money_out' => 0.0,
            'total_count' => 0,
        ];

        foreach (CarbonPeriod::create($filters['from_date'], $filters['to_date']) as $carbonDate) {
            $d = $carbonDate->toDateString();
            $sRow = $shopDaily->get($d);
            $wRow = $warehouseDaily->get($d);
            $pRow = $purchaseDaily->get($d);

            $sCnt = $sRow ? (int) $sRow['credit_notes_count'] : 0;
            $sAmt = $sRow ? round((float) $sRow['credit_amount'], 2) : 0.0;

            $wCnt = $wRow ? (int) $wRow['credit_notes_count'] : 0;
            $wIn = $wRow ? round((float) $wRow['stock_in_value'], 2) : 0.0;
            $wOut = $wRow ? round((float) $wRow['stock_out_value'], 2) : 0.0;
            $wDmg = $wRow ? round((float) $wRow['damage_value'], 2) : 0.0;
            $wGross = $wRow ? round((float) $wRow['gross_adjustment_value'], 2) : 0.0;

            $pCnt = $pRow ? (int) $pRow['credit_notes_count'] : 0;
            $pVc = $pRow ? round((float) $pRow['vendor_credit_total'], 2) : 0.0;
            $pIn = $pRow ? round((float) $pRow['money_in_total'], 2) : 0.0;
            $pOut = $pRow ? round((float) $pRow['money_out_total'], 2) : 0.0;

            $rowTotal = $sCnt + $wCnt + $pCnt;

            $dailyConsolidated[] = [
                'date' => $d,
                'formatted_date' => $carbonDate->format('d M Y'),
                'shop_count' => $sCnt,
                'shop_amount' => $sAmt,
                'warehouse_count' => $wCnt,
                'warehouse_in' => $wIn,
                'warehouse_out' => $wOut,
                'warehouse_damage' => $wDmg,
                'warehouse_gross' => $wGross,
                'purchase_count' => $pCnt,
                'purchase_vendor_credit' => $pVc,
                'purchase_money_in' => $pIn,
                'purchase_money_out' => $pOut,
                'total_count' => $rowTotal,
            ];

            $totals['shop_count'] += $sCnt;
            $totals['shop_amount'] = round($totals['shop_amount'] + $sAmt, 2);
            $totals['warehouse_count'] += $wCnt;
            $totals['warehouse_in'] = round($totals['warehouse_in'] + $wIn, 2);
            $totals['warehouse_out'] = round($totals['warehouse_out'] + $wOut, 2);
            $totals['warehouse_damage'] = round($totals['warehouse_damage'] + $wDmg, 2);
            $totals['warehouse_gross'] = round($totals['warehouse_gross'] + $wGross, 2);
            $totals['purchase_count'] += $pCnt;
            $totals['purchase_vendor_credit'] = round($totals['purchase_vendor_credit'] + $pVc, 2);
            $totals['purchase_money_in'] = round($totals['purchase_money_in'] + $pIn, 2);
            $totals['purchase_money_out'] = round($totals['purchase_money_out'] + $pOut, 2);
            $totals['total_count'] += $rowTotal;
        }

        return [
            'filters' => $filters,
            'overview' => [
                'period_label' => $filters['period_label'],
                'from_date' => $filters['from_date'],
                'to_date' => $filters['to_date'],
                'total_credit_notes' => $shopCount + $warehouseCount + $purchaseCount,
                'shop' => $shopSummary['overview'] ?? null,
                'warehouse' => $warehouseSummary['overview'] ?? null,
                'purchase' => $purchaseSummary['overview'] ?? null,
            ],
            'daily_consolidated' => $dailyConsolidated,
            'daily_totals' => $totals,
            'shop_report' => $shopSummary,
            'warehouse_report' => $warehouseSummary,
            'purchase_report' => $purchaseSummary,
        ];
    }

    /**
     * Build consolidated detailed report grouped by Date -> Module -> Entity -> Credit Note.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildDetailedReport(array $filters, ?int $perPage = 25): array
    {
        $summary = $this->buildSummaryReport($filters);
        $active = $filters['active_modules'];

        $shopDetailed = $active['shop'] && $filters['shop_filters']
            ? $this->shopService->buildDetailedReport($filters['shop_filters'])
            : null;

        $warehouseDetailed = $active['warehouse'] && $filters['warehouse_filters']
            ? $this->warehouseService->buildDetailedReport($filters['warehouse_filters'], $perPage)
            : null;

        $purchaseDetailed = $active['purchase'] && $filters['purchase_filters']
            ? $this->purchaseService->buildDetailedReport($filters['purchase_filters'], $perPage)
            : null;

        $shopDateGroups = $shopDetailed ? collect($shopDetailed['date_groups'])->keyBy('date') : collect();
        $warehouseDateGroups = $warehouseDetailed ? collect($warehouseDetailed['date_groups'])->keyBy('date') : collect();
        $purchaseDateGroups = $purchaseDetailed ? collect($purchaseDetailed['date_groups'])->keyBy('date') : collect();

        $allDates = collect()
            ->merge($shopDateGroups->keys())
            ->merge($warehouseDateGroups->keys())
            ->merge($purchaseDateGroups->keys())
            ->unique()
            ->sort()
            ->values();

        $dateGroups = [];
        foreach ($allDates as $d) {
            $sGroup = $shopDateGroups->get($d);
            $wGroup = $warehouseDateGroups->get($d);
            $pGroup = $purchaseDateGroups->get($d);

            $dateGroups[] = [
                'date' => (string) $d,
                'formatted_date' => Carbon::parse((string) $d)->format('d M Y'),
                'total_notes' => (int) ($sGroup['total_credit_notes'] ?? 0)
                    + (int) ($wGroup['subtotal_notes'] ?? 0)
                    + (int) ($pGroup['subtotal_notes'] ?? 0),
                'shop' => $sGroup,
                'warehouse' => $wGroup,
                'purchase' => $pGroup,
            ];
        }

        return [
            'filters' => $filters,
            'overview' => $summary['overview'],
            'daily_consolidated' => $summary['daily_consolidated'],
            'daily_totals' => $summary['daily_totals'],
            'date_groups' => $dateGroups,
            'shop_report' => $shopDetailed,
            'warehouse_report' => $warehouseDetailed,
            'purchase_report' => $purchaseDetailed,
        ];
    }

    /**
     * Load single-date breakdown on demand for the Daily Breakdown Popup.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildDailyBreakdown(array $filters, string $date): array
    {
        $dayDate = Carbon::parse($date)->toDateString();
        $active = $filters['active_modules'];

        $shopNotes = [];
        if ($active['shop'] && $filters['shop_filters']) {
            $dayShopFilters = array_merge($filters['shop_filters'], [
                'from_date' => $dayDate,
                'to_date' => $dayDate,
            ]);
            $shopDetailed = $this->shopService->buildDetailedReport($dayShopFilters);
            foreach ($shopDetailed['register_rows'] ?? [] as $row) {
                $noteId = (int) ($row['credit_note_id'] ?? 0);
                $shopNotes[] = [
                    'credit_note_number' => (string) ($row['credit_note_number'] ?? '—'),
                    'entity' => trim((string) ($row['shop_code'] ?? '').' — '.(string) ($row['shop_name'] ?? '')),
                    'document' => (string) ($row['invoice_number'] ?? '—'),
                    'reason' => (string) ($row['reason'] ?? '—'),
                    'amount_display' => '₹'.number_format((float) ($row['credit_amount'] ?? 0), 2),
                    'adjustment_type' => 'Customer Credit',
                    'status' => ucfirst((string) ($row['status'] ?? 'approved')),
                    'url' => $noteId > 0 && Route::has('admin.cashbook.reports.shops.credit-notes.show')
                        ? route('admin.cashbook.reports.shops.credit-notes.show', ['creditNote' => $noteId])
                        : null,
                ];
            }
        }

        $warehouseNotes = [];
        if ($active['warehouse'] && $filters['warehouse_filters']) {
            $dayWhFilters = array_merge($filters['warehouse_filters'], [
                'from_date' => $dayDate,
                'to_date' => $dayDate,
            ]);
            $whDetailed = $this->warehouseService->buildDetailedReport($dayWhFilters, null);
            foreach ($whDetailed['register_rows'] ?? [] as $row) {
                $uuid = (string) ($row['public_uuid'] ?? '');
                $warehouseNotes[] = [
                    'credit_note_number' => (string) ($row['credit_note_number'] ?? '—'),
                    'entity' => trim((string) ($row['warehouse_code'] ?? '').' — '.(string) ($row['warehouse_name'] ?? '')),
                    'document' => (string) ($row['journal_entry_ref'] ?? '—'),
                    'reason' => (string) ($row['reason'] ?? '—'),
                    'amount_display' => 'Gross ₹'.number_format((float) ($row['gross_adjustment_value'] ?? 0), 2),
                    'adjustment_type' => (string) ($row['inventory_action_label'] ?? 'Stock'),
                    'status' => ucfirst((string) ($row['status'] ?? 'active')),
                    'url' => $uuid !== '' && Route::has('admin.cashbook.warehouse-credit-notes.show')
                        ? route('admin.cashbook.warehouse-credit-notes.show', ['creditNote' => $uuid])
                        : null,
                ];
            }
        }

        $purchaseNotes = [];
        if ($active['purchase'] && $filters['purchase_filters']) {
            $dayPurchaseFilters = array_merge($filters['purchase_filters'], [
                'from_date' => $dayDate,
                'to_date' => $dayDate,
            ]);
            $pDetailed = $this->purchaseService->buildDetailedReport($dayPurchaseFilters, null);
            foreach ($pDetailed['register_rows'] ?? [] as $row) {
                $noteUuid = (string) ($row['public_uuid'] ?? '');
                $supplierUuid = (string) ($row['supplier_public_uuid'] ?? '');
                $purchaseNotes[] = [
                    'credit_note_number' => (string) ($row['credit_note_number'] ?? '—'),
                    'entity' => trim((string) ($row['vendor_code'] ?? '').' — '.(string) ($row['vendor_name'] ?? '')),
                    'document' => (string) ($row['invoice_number'] ?? 'No Linked Invoice'),
                    'reason' => (string) ($row['reason'] ?? '—'),
                    'amount_display' => '₹'.number_format((float) ($row['total_amount'] ?? 0), 2),
                    'adjustment_type' => (string) ($row['money_effect_label'] ?? 'Vendor Credit'),
                    'status' => ucfirst((string) ($row['status'] ?? 'active')),
                    'url' => $noteUuid !== '' && $supplierUuid !== '' && Route::has('admin.cashbook.finance.purchase.vendors.credit-notes.show')
                        ? route('admin.cashbook.finance.purchase.vendors.credit-notes.show', ['supplier' => $supplierUuid, 'creditNote' => $noteUuid])
                        : null,
                ];
            }
        }

        return [
            'date' => $dayDate,
            'formatted_date' => Carbon::parse($dayDate)->format('d M Y'),
            'access' => $filters['access'],
            'active_modules' => $active,
            'shop' => $shopNotes,
            'warehouse' => $warehouseNotes,
            'purchase' => $purchaseNotes,
        ];
    }

    /**
     * Count total notes and item rows across authorized & active modules using SQL counts
     * before rendering a Detailed PDF.
     *
     * @param  array<string, mixed>  $filters
     * @return array{notes: int, items: int}
     */
    public function getDetailedPdfComplexity(array $filters): array
    {
        $active = $filters['active_modules'];
        $totalNotes = 0;
        $totalItems = 0;

        if ($active['shop'] && $filters['shop_filters']) {
            $shopBase = $this->shopService->baseEffectiveQuery($filters['shop_filters']);
            $shopNoteIds = (clone $shopBase)->pluck('shop_credit_notes.id');
            $totalNotes += $shopNoteIds->count();
            if ($shopNoteIds->isNotEmpty()) {
                $totalItems += DB::table('shop_credit_note_items')
                    ->whereIn('shop_credit_note_id', $shopNoteIds)
                    ->count();
            }
        }

        if ($active['warehouse'] && $filters['warehouse_filters']) {
            $whBase = $this->warehouseService->baseActiveNotesQuery($filters['warehouse_filters']);
            $whNoteIds = (clone $whBase)->pluck('warehouse_credit_notes.id');
            $totalNotes += $whNoteIds->count();
            if ($whNoteIds->isNotEmpty()) {
                $totalItems += DB::table('warehouse_credit_note_items')
                    ->whereIn('warehouse_credit_note_id', $whNoteIds)
                    ->count();
            }
        }

        if ($active['purchase'] && $filters['purchase_filters']) {
            $pBase = $this->purchaseService->baseActiveNotesQuery($filters['purchase_filters']);
            $pNoteIds = (clone $pBase)->pluck('purchase_credit_notes.id');
            $totalNotes += $pNoteIds->count();
            if ($pNoteIds->isNotEmpty()) {
                $totalItems += DB::table('purchase_credit_note_items')
                    ->whereIn('purchase_credit_note_id', $pNoteIds)
                    ->count();
            }
        }

        return ['notes' => $totalNotes, 'items' => $totalItems];
    }
}
