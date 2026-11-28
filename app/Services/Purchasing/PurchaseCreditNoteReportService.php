<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Enums\Purchasing\PurchaseCreditInventoryAction;
use App\Enums\Purchasing\PurchaseCreditMoneyEffect;
use App\Enums\Purchasing\PurchaseCreditReason;
use App\Enums\Purchasing\PurchaseCreditStatus;
use App\Models\PurchaseCreditNote;
use App\Models\PurchaseCreditNoteItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorSettlementCreditAllocation;
use App\Support\CashbookAccess;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * Shared, read-only reporting service for Purchase Credit Notes (V1 + V2).
 *
 * Rules:
 * - Accounting date: purchase_credit_notes.credit_date
 * - Active scope: status = 'active' and deleted_at IS NULL (excludes voided & soft-deleted)
 * - V1 vs V2 credit balances are resolved per document's accounting_version, never solely by global flag
 * - Reversed V2 VendorSettlementCreditAllocation records are excluded from active applications
 */
class PurchaseCreditNoteReportService
{
    public const MAX_DETAILED_PDF_NOTES = 500;

    /**
     * Resolve authorized supplier IDs and purchaser scope for the user.
     *
     * @return array{supplier_ids: array<int, int>|null, purchaser_id: int|null}
     */
    public function resolveAuthorizedScope(?User $user): array
    {
        if (! $user instanceof User) {
            return ['supplier_ids' => [], 'purchaser_id' => null];
        }

        if ($user->isMainAdmin() || $user->hasRole('admin') || $user->hasRole('super_admin')) {
            return ['supplier_ids' => null, 'purchaser_id' => null];
        }

        if ($user->hasRole('accounts') && ! $user->showsRelatedVendorsOnly()) {
            return ['supplier_ids' => null, 'purchaser_id' => null];
        }

        if (! $user->can(CashbookAccess::ReconciliationView)) {
            return ['supplier_ids' => [], 'purchaser_id' => null];
        }

        if ($user->hasRole('purchaser') || $user->showsRelatedVendorsOnly()) {
            $supplierIds = $user->scopedSuppliersQuery()
                ->pluck('suppliers.id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();

            return [
                'supplier_ids' => $supplierIds,
                'purchaser_id' => $user->own_purchase_purchaser_id ? (int) $user->own_purchase_purchaser_id : null,
            ];
        }

        return ['supplier_ids' => null, 'purchaser_id' => null];
    }

    /**
     * Validate and resolve report filters in the configured business timezone.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function resolveFilters(array $input, ?User $user = null): array
    {
        $tz = (string) config('app.timezone', 'Asia/Kolkata');
        $today = Carbon::today($tz);

        $rawFrom = $input['from_date'] ?? null;
        $rawTo = $input['to_date'] ?? null;
        $timeframe = (string) ($input['timeframe'] ?? '');

        if ($timeframe === '' && filled($rawFrom) && filled($rawTo)) {
            $timeframe = 'custom';
        } elseif ($timeframe === '') {
            $timeframe = 'today';
        }

        [$start, $end] = match ($timeframe) {
            'yesterday' => [$today->copy()->subDay(), $today->copy()->subDay()],
            'this_week' => [$today->copy()->startOfWeek(), $today->copy()->endOfWeek()],
            'this_month' => [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()],
            'prev_month' => [$today->copy()->subMonth()->startOfMonth(), $today->copy()->subMonth()->endOfMonth()],
            'custom' => [
                filled($rawFrom) ? Carbon::parse((string) $rawFrom, $tz)->startOfDay() : $today->copy(),
                filled($rawTo) ? Carbon::parse((string) $rawTo, $tz)->startOfDay() : $today->copy(),
            ],
            default => [$today->copy(), $today->copy()],
        };

        if ($start->gt($end)) {
            [$start, $end] = [$end, $start];
        }

        $scope = $this->resolveAuthorizedScope($user);
        $authorizedSupplierIds = $scope['supplier_ids'];

        $supplierId = isset($input['supplier_id']) && $input['supplier_id'] !== '' ? (int) $input['supplier_id'] : null;
        if ($supplierId !== null && $authorizedSupplierIds !== null && ! in_array($supplierId, $authorizedSupplierIds, true)) {
            abort(403, 'You are not authorized to view credit notes for the selected vendor.');
        }

        $supplier = $supplierId !== null ? Supplier::query()->select(['id', 'name'])->find($supplierId) : null;
        if ($supplierId !== null && ! $supplier) {
            abort(404, 'Selected vendor not found.');
        }

        $rawPurchaser = trim((string) ($input['purchaser_id'] ?? ''));
        $purchaserId = null;
        if ($scope['purchaser_id'] !== null) {
            if ($rawPurchaser !== '' && $rawPurchaser !== (string) $scope['purchaser_id']) {
                abort(403, 'You are not authorized to filter by another purchaser.');
            }
            $purchaserId = (string) $scope['purchaser_id'];
        } elseif ($rawPurchaser === 'unassigned' || is_numeric($rawPurchaser)) {
            $purchaserId = $rawPurchaser;
        }

        $rawEffect = trim((string) ($input['money_effect'] ?? ''));
        $moneyEffect = ($rawEffect !== '' && $rawEffect !== 'all') ? $rawEffect : null;

        $rawAction = trim((string) ($input['inventory_action'] ?? ''));
        $inventoryAction = ($rawAction !== '' && $rawAction !== 'all') ? $rawAction : null;

        $reportType = in_array(($input['report_type'] ?? ''), ['detailed', 'summary'], true)
            ? (string) $input['report_type']
            : 'detailed';

        $fromDate = $start->toDateString();
        $toDate = $end->toDateString();
        $periodLabel = $fromDate === $toDate
            ? $start->format('d M Y')
            : $start->format('d M Y').' to '.$end->format('d M Y');

        return [
            'timeframe' => $timeframe,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'supplier_id' => $supplierId,
            'supplier_code' => $supplier ? "SUP-{$supplier->id}" : null,
            'supplier_name' => $supplier ? "{$supplier->name} (SUP-{$supplier->id})" : 'All Authorized Vendors',
            'purchaser_id' => $purchaserId,
            'money_effect' => $moneyEffect,
            'inventory_action' => $inventoryAction,
            'report_type' => $reportType,
            'authorized_supplier_ids' => $authorizedSupplierIds,
            'period_label' => $periodLabel,
        ];
    }

    /**
     * @param  array<int, int>|null  $authorizedSupplierIds
     * @return Collection<int, Supplier>
     */
    public function getAuthorizedSuppliers(?array $authorizedSupplierIds): Collection
    {
        return Supplier::query()
            ->select(['id', 'name'])
            ->when($authorizedSupplierIds !== null, fn (Builder $q) => $q->whereIn('id', $authorizedSupplierIds))
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, User>
     */
    public function getPurchasersForFilter(): Collection
    {
        return User::query()
            ->select(['id', 'name'])
            ->whereHas('roles', fn (Builder $q) => $q->where('name', 'purchaser'))
            ->orderBy('name')
            ->get();
    }

    /**
     * Base query for active PurchaseCreditNotes in the selected period and scope.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<PurchaseCreditNote>
     */
    public function baseActiveNotesQuery(array $filters): Builder
    {
        $query = PurchaseCreditNote::query()
            ->whereDate('purchase_credit_notes.credit_date', '>=', $filters['from_date'])
            ->whereDate('purchase_credit_notes.credit_date', '<=', $filters['to_date'])
            ->where('purchase_credit_notes.status', PurchaseCreditStatus::Active->value);

        if ($filters['supplier_id'] !== null) {
            $query->where('purchase_credit_notes.supplier_id', $filters['supplier_id']);
        } elseif ($filters['authorized_supplier_ids'] !== null) {
            $query->whereIn('purchase_credit_notes.supplier_id', $filters['authorized_supplier_ids']);
        }

        if ($filters['purchaser_id'] === 'unassigned') {
            $query->whereDoesntHave('purchaseInvoice', fn (Builder $iq) => $iq->whereNotNull('purchaser_cart_id'))
                ->whereDoesntHave('items', fn (Builder $itq) => $itq->whereHas('purchaserCartItem.cart'));
        } elseif (is_numeric($filters['purchaser_id'])) {
            $pid = (int) $filters['purchaser_id'];
            $query->where(function (Builder $sub) use ($pid): void {
                $sub->whereHas('purchaseInvoice.purchaserCart', fn (Builder $cq) => $cq->where('user_id', $pid))
                    ->orWhereHas('items.purchaserCartItem.cart', fn (Builder $cq) => $cq->where('user_id', $pid));
            });
        }

        if ($filters['money_effect'] !== null) {
            $query->where('purchase_credit_notes.money_effect', $filters['money_effect']);
        }

        if ($filters['inventory_action'] !== null) {
            $query->where('purchase_credit_notes.inventory_action', $filters['inventory_action']);
        }

        return $query;
    }

    /**
     * Build Summary Report using SQL aggregation (no N+1, handles V1 & V2 cleanly).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildSummaryReport(array $filters): array
    {
        $base = $this->baseActiveNotesQuery($filters);

        // 1. Period Overview (grouped directly on purchase_credit_notes + leftJoin vendor_advances for V1)
        $vc = PurchaseCreditMoneyEffect::VendorCredit->value;
        $mi = PurchaseCreditMoneyEffect::MoneyIn->value;
        $mo = PurchaseCreditMoneyEffect::MoneyOut->value;

        $overviewRow = (clone $base)
            ->leftJoin('vendor_advances as va', 'va.id', '=', 'purchase_credit_notes.vendor_advance_id')
            ->selectRaw(
                'COUNT(DISTINCT purchase_credit_notes.id) as total_credit_notes, '.
                'COUNT(DISTINCT purchase_credit_notes.supplier_id) as total_affected_vendors, '.
                'COUNT(DISTINCT purchase_credit_notes.purchase_invoice_id) as total_affected_invoices, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as vendor_credit_total, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as money_in_total, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as money_out_total, '.
                "COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN (CASE WHEN purchase_credit_notes.accounting_version = 'v2' THEN (CASE WHEN purchase_credit_notes.total_amount > purchase_credit_notes.utilized_amount THEN purchase_credit_notes.total_amount - purchase_credit_notes.utilized_amount ELSE 0 END) ELSE COALESCE(va.amount_remaining, 0) END) ELSE 0 END), 0) as period_available_credit, ".
                "COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN (CASE WHEN purchase_credit_notes.accounting_version = 'v2' THEN purchase_credit_notes.utilized_amount ELSE (CASE WHEN purchase_credit_notes.total_amount > COALESCE(va.amount_remaining, 0) THEN purchase_credit_notes.total_amount - COALESCE(va.amount_remaining, 0) ELSE 0 END) END) ELSE 0 END), 0) as period_utilized_credit",
                [$vc, $mi, $mo, $vc, $vc]
            )
            ->toBase()
            ->first();

        // All-time current available vendor credit balance (clearly labeled separate from period)
        $allTimeAvailableRow = PurchaseCreditNote::query()
            ->where('purchase_credit_notes.status', PurchaseCreditStatus::Active->value)
            ->where('purchase_credit_notes.money_effect', $vc)
            ->when($filters['supplier_id'] !== null, fn (Builder $q) => $q->where('purchase_credit_notes.supplier_id', $filters['supplier_id']))
            ->when($filters['supplier_id'] === null && $filters['authorized_supplier_ids'] !== null, fn (Builder $q) => $q->whereIn('purchase_credit_notes.supplier_id', $filters['authorized_supplier_ids']))
            ->leftJoin('vendor_advances as va', 'va.id', '=', 'purchase_credit_notes.vendor_advance_id')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN purchase_credit_notes.accounting_version = 'v2' THEN (CASE WHEN purchase_credit_notes.total_amount > purchase_credit_notes.utilized_amount THEN purchase_credit_notes.total_amount - purchase_credit_notes.utilized_amount ELSE 0 END) ELSE COALESCE(va.amount_remaining, 0) END), 0) as all_time_available"
            )
            ->toBase()
            ->first();

        // 2. Daily Summary (SQL GROUP BY credit_date)
        $dailyRaw = (clone $base)
            ->selectRaw(
                'DATE(purchase_credit_notes.credit_date) as report_date, '.
                'COUNT(DISTINCT purchase_credit_notes.supplier_id) as vendors_count, '.
                'COUNT(DISTINCT purchase_credit_notes.purchase_invoice_id) as invoices_count, '.
                'COUNT(DISTINCT purchase_credit_notes.id) as credit_notes_count, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as vendor_credit_total, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as money_in_total, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as money_out_total',
                [$vc, $mi, $mo]
            )
            ->groupByRaw('DATE(purchase_credit_notes.credit_date)')
            ->orderBy('report_date')
            ->toBase()
            ->get()
            ->keyBy('report_date');

        $dailySummary = [];
        foreach (CarbonPeriod::create($filters['from_date'], $filters['to_date']) as $carbonDate) {
            $d = $carbonDate->toDateString();
            $r = $dailyRaw->get($d);
            $dailySummary[] = [
                'date' => $d,
                'formatted_date' => $carbonDate->format('d M Y'),
                'vendors_count' => $r ? (int) $r->vendors_count : 0,
                'invoices_count' => $r ? (int) $r->invoices_count : 0,
                'credit_notes_count' => $r ? (int) $r->credit_notes_count : 0,
                'vendor_credit_total' => $r ? round((float) $r->vendor_credit_total, 2) : 0.00,
                'money_in_total' => $r ? round((float) $r->money_in_total, 2) : 0.00,
                'money_out_total' => $r ? round((float) $r->money_out_total, 2) : 0.00,
            ];
        }

        // 3. Vendor-wise Period Summary
        $vendorRaw = (clone $base)
            ->join('suppliers as s', 's.id', '=', 'purchase_credit_notes.supplier_id')
            ->leftJoin('vendor_advances as va', 'va.id', '=', 'purchase_credit_notes.vendor_advance_id')
            ->selectRaw(
                'purchase_credit_notes.supplier_id, '.
                's.name as vendor_name, '.
                'COUNT(DISTINCT purchase_credit_notes.purchase_invoice_id) as invoices_count, '.
                'COUNT(DISTINCT purchase_credit_notes.id) as credit_notes_count, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as vendor_credit_total, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as money_in_total, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as money_out_total, '.
                "COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN (CASE WHEN purchase_credit_notes.accounting_version = 'v2' THEN (CASE WHEN purchase_credit_notes.total_amount > purchase_credit_notes.utilized_amount THEN purchase_credit_notes.total_amount - purchase_credit_notes.utilized_amount ELSE 0 END) ELSE COALESCE(va.amount_remaining, 0) END) ELSE 0 END), 0) as available_credit, ".
                "COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN (CASE WHEN purchase_credit_notes.accounting_version = 'v2' THEN purchase_credit_notes.utilized_amount ELSE (CASE WHEN purchase_credit_notes.total_amount > COALESCE(va.amount_remaining, 0) THEN purchase_credit_notes.total_amount - COALESCE(va.amount_remaining, 0) ELSE 0 END) END) ELSE 0 END), 0) as utilized_credit",
                [$vc, $mi, $mo, $vc, $vc]
            )
            ->groupBy(['purchase_credit_notes.supplier_id', 's.name'])
            ->toBase()
            ->get();

        $vendorSummary = $vendorRaw
            ->map(fn (object $r): array => [
                'supplier_id' => (int) $r->supplier_id,
                'vendor_code' => 'SUP-'.(int) $r->supplier_id,
                'vendor_name' => (string) $r->vendor_name,
                'invoices_count' => (int) $r->invoices_count,
                'credit_notes_count' => (int) $r->credit_notes_count,
                'vendor_credit_total' => round((float) $r->vendor_credit_total, 2),
                'money_in_total' => round((float) $r->money_in_total, 2),
                'money_out_total' => round((float) $r->money_out_total, 2),
                'utilized_credit' => round((float) $r->utilized_credit, 2),
                'available_credit' => round((float) $r->available_credit, 2),
            ])
            ->sortByDesc(fn (array $r): float => $r['vendor_credit_total'] + $r['money_in_total'] + $r['money_out_total'])
            ->values()
            ->all();

        // 4. Daily Vendor-wise Summary
        $dailyVendorRaw = (clone $base)
            ->join('suppliers as s', 's.id', '=', 'purchase_credit_notes.supplier_id')
            ->selectRaw(
                'DATE(purchase_credit_notes.credit_date) as report_date, '.
                'purchase_credit_notes.supplier_id, '.
                's.name as vendor_name, '.
                'COUNT(DISTINCT purchase_credit_notes.purchase_invoice_id) as invoices_count, '.
                'COUNT(DISTINCT purchase_credit_notes.id) as credit_notes_count, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as vendor_credit_total, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as money_in_total, '.
                'COALESCE(SUM(CASE WHEN purchase_credit_notes.money_effect = ? THEN purchase_credit_notes.total_amount ELSE 0 END), 0) as money_out_total',
                [$vc, $mi, $mo]
            )
            ->groupByRaw('DATE(purchase_credit_notes.credit_date), purchase_credit_notes.supplier_id, s.name')
            ->orderBy('report_date')
            ->orderBy('s.name')
            ->toBase()
            ->get();

        $dailyVendorRows = [];
        $dailyVendorGrouped = [];
        foreach ($dailyVendorRaw as $r) {
            $d = (string) $r->report_date;
            $row = [
                'date' => $d,
                'formatted_date' => Carbon::parse($d)->format('d M Y'),
                'supplier_id' => (int) $r->supplier_id,
                'vendor_code' => 'SUP-'.(int) $r->supplier_id,
                'vendor_name' => (string) $r->vendor_name,
                'invoices_count' => (int) $r->invoices_count,
                'credit_notes_count' => (int) $r->credit_notes_count,
                'vendor_credit_total' => round((float) $r->vendor_credit_total, 2),
                'money_in_total' => round((float) $r->money_in_total, 2),
                'money_out_total' => round((float) $r->money_out_total, 2),
            ];
            $dailyVendorRows[] = $row;

            if (! isset($dailyVendorGrouped[$d])) {
                $dMeta = $dailyRaw->get($d);
                $dailyVendorGrouped[$d] = [
                    'date' => $d,
                    'formatted_date' => $row['formatted_date'],
                    'rows' => [],
                    'subtotal_invoices' => $dMeta ? (int) $dMeta->invoices_count : 0,
                    'subtotal_notes' => $dMeta ? (int) $dMeta->credit_notes_count : 0,
                    'subtotal_vendor_credit' => $dMeta ? round((float) $dMeta->vendor_credit_total, 2) : 0.00,
                    'subtotal_money_in' => $dMeta ? round((float) $dMeta->money_in_total, 2) : 0.00,
                    'subtotal_money_out' => $dMeta ? round((float) $dMeta->money_out_total, 2) : 0.00,
                ];
            }
            $dailyVendorGrouped[$d]['rows'][] = $row;
        }

        // 5. Purchaser-wise Summary (bounded 2-query resolution preventing multi-purchaser duplication)
        $purchaserSummary = $this->buildPurchaserSummary($filters);

        // 6. Inventory Adjustment Summary (grouped by product, grade, inventory_action, unit)
        $inventorySummary = $this->buildInventorySummary($filters);

        return [
            'filters' => $filters,
            'overview' => [
                'period_label' => $filters['period_label'],
                'from_date' => $filters['from_date'],
                'to_date' => $filters['to_date'],
                'supplier_name' => $filters['supplier_name'],
                'total_credit_notes' => (int) ($overviewRow->total_credit_notes ?? 0),
                'total_affected_vendors' => (int) ($overviewRow->total_affected_vendors ?? 0),
                'total_affected_invoices' => (int) ($overviewRow->total_affected_invoices ?? 0),
                'vendor_credit_total' => round((float) ($overviewRow->vendor_credit_total ?? 0), 2),
                'money_in_total' => round((float) ($overviewRow->money_in_total ?? 0), 2),
                'money_out_total' => round((float) ($overviewRow->money_out_total ?? 0), 2),
                'period_utilized_credit' => round((float) ($overviewRow->period_utilized_credit ?? 0), 2),
                'period_available_credit' => round((float) ($overviewRow->period_available_credit ?? 0), 2),
                'all_time_available_credit' => round((float) ($allTimeAvailableRow->all_time_available ?? 0), 2),
            ],
            'daily_summary' => $dailySummary,
            'vendor_summary' => $vendorSummary,
            'daily_vendor_rows' => $dailyVendorRows,
            'daily_vendor_grouped' => array_values($dailyVendorGrouped),
            'purchaser_summary' => $purchaserSummary,
            'inventory_summary' => $inventorySummary,
        ];
    }

    /**
     * Build Detailed Report (paginated for browser or full for bounded exports).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildDetailedReport(array $filters, ?int $perPage = 25): array
    {
        $summary = $this->buildSummaryReport($filters);

        $notesQuery = $this->baseActiveNotesQuery($filters)
            ->with([
                'supplier:id,name',
                'purchaseInvoice:id,invoice_number,original_business_date,created_at,purchaser_cart_id',
                'purchaseInvoice.purchaserCart:id,user_id',
                'purchaseInvoice.purchaserCart.user:id,name',
                'vendorAdvance:id,amount_original,amount_remaining',
                'createdBy:id,name',
                'items.product:id,name,sku,unit',
                'items.purchaserCartItem:id,purchaser_cart_id',
                'items.purchaserCartItem.cart:id,user_id',
                'items.purchaserCartItem.cart.user:id,name',
                'activeCreditAllocations' => fn ($q) => $q->with([
                    'settlement:id,reference,payment_date',
                    'purchaseInvoice:id,invoice_number',
                ]),
            ])
            ->orderBy('purchase_credit_notes.credit_date')
            ->orderBy('purchase_credit_notes.supplier_id')
            ->orderBy('purchase_credit_notes.id');

        $paginator = null;
        if ($perPage !== null) {
            $paginator = $notesQuery->paginate($perPage)->withQueryString();
            $notes = $paginator->getCollection();
        } else {
            $notes = $notesQuery->get();
        }

        $dateGroups = [];
        $registerRows = [];
        $productAdjustmentRows = [];
        $creditApplicationRows = [];

        foreach ($notes as $note) {
            /** @var PurchaseCreditNote $note */
            $date = $note->credit_date?->toDateString() ?? '';
            $formattedDate = $note->credit_date?->format('d M Y') ?? '—';
            $supId = (int) $note->supplier_id;
            $vendorCode = "SUP-{$supId}";
            $vendorName = (string) ($note->supplier?->name ?? 'Unknown Vendor');
            $invId = $note->purchase_invoice_id ? (int) $note->purchase_invoice_id : null;
            $invKey = $invId !== null ? "inv_{$invId}" : 'unlinked';
            $invNumber = $note->purchaseInvoice?->invoice_number ?? 'No Linked Invoice';
            $invDate = $note->purchaseInvoice?->original_business_date?->toDateString()
                ?? $note->purchaseInvoice?->created_at?->toDateString()
                ?? '';
            $formattedInvDate = $invDate !== '' ? Carbon::parse($invDate)->format('d M Y') : '—';

            $purchaserLabel = $this->resolveNotePurchaserLabel($note);
            $version = strtoupper((string) ($note->accounting_version ?? 'v1'));
            $reasonLabel = $this->resolveReasonLabel($note->reason);
            $moneyEffect = $note->money_effect instanceof PurchaseCreditMoneyEffect ? $note->money_effect : PurchaseCreditMoneyEffect::tryFrom((string) $note->money_effect);
            $moneyEffectVal = $moneyEffect?->value ?? (string) $note->money_effect;
            $moneyEffectLabel = $moneyEffect?->label() ?? ucfirst($moneyEffectVal);
            $invAction = $note->inventory_action instanceof PurchaseCreditInventoryAction ? $note->inventory_action : PurchaseCreditInventoryAction::tryFrom((string) $note->inventory_action);
            $invActionLabel = $invAction?->label() ?? ucfirst((string) $note->inventory_action);

            $totalAmount = round((float) $note->total_amount, 2);
            $availableCredit = $note->available_credit;
            $utilizedCredit = $moneyEffectVal === PurchaseCreditMoneyEffect::VendorCredit->value
                ? round(max(0.00, $totalAmount - $availableCredit), 2)
                : 0.00;
            $utilStatus = str($note->utilization_status)->replace('_', ' ')->title()->toString();

            $formattedItems = [];
            foreach ($note->items as $item) {
                /** @var PurchaseCreditNoteItem $item */
                $itemAction = $item->inventory_action instanceof PurchaseCreditInventoryAction ? $item->inventory_action : PurchaseCreditInventoryAction::tryFrom((string) $item->inventory_action);
                $itemRow = [
                    'product_code' => (string) ($item->product?->sku ?? '—'),
                    'product_name' => (string) ($item->product?->name ?? 'Unknown Product'),
                    'grade' => (string) ($item->grade ?? '—'),
                    'quantity' => round((float) $item->quantity, 3),
                    'unit' => (string) ($item->unit ?? $item->product?->unit ?? 'kg'),
                    'base_qty' => round((float) $item->base_qty, 3),
                    'unit_price' => round((float) $item->unit_price, 2),
                    'line_total' => round((float) $item->line_total, 2),
                    'inventory_action_label' => $itemAction?->label() ?? ucfirst((string) $item->inventory_action),
                    'stock_movement_ref' => $item->stock_movement_id ? "SM-{$item->stock_movement_id}" : '—',
                    'wastage_ref' => $item->wastage_entry_id ? "WST-{$item->wastage_entry_id}" : '—',
                ];
                $formattedItems[] = $itemRow;
                $productAdjustmentRows[] = [
                    'credit_date' => $date,
                    'vendor_code' => $vendorCode,
                    'vendor_name' => $vendorName,
                    'credit_note_number' => (string) $note->credit_note_number,
                    'invoice_number' => $invNumber,
                    ...$itemRow,
                ];
            }

            foreach ($note->activeCreditAllocations as $alloc) {
                /** @var VendorSettlementCreditAllocation $alloc */
                $creditApplicationRows[] = [
                    'credit_date' => $date,
                    'credit_note_number' => (string) $note->credit_note_number,
                    'vendor_code' => $vendorCode,
                    'vendor_name' => $vendorName,
                    'settlement_number' => (string) ($alloc->settlement?->reference ?? "SET-{$alloc->vendor_settlement_id}"),
                    'settlement_date' => $alloc->settlement?->payment_date?->toDateString() ?? '',
                    'invoice_number' => (string) ($alloc->purchaseInvoice?->invoice_number ?? '—'),
                    'applied_amount' => round((float) $alloc->amount, 2),
                ];
            }

            $noteRow = [
                'credit_note_id' => (int) $note->id,
                'public_uuid' => (string) $note->public_uuid,
                'credit_note_number' => (string) $note->credit_note_number,
                'vendor_credit_note_ref' => (string) ($note->vendor_credit_note_ref ?? '—'),
                'credit_date' => $date,
                'formatted_date' => $formattedDate,
                'supplier_id' => $supId,
                'vendor_code' => $vendorCode,
                'vendor_name' => $vendorName,
                'invoice_id' => $invId,
                'invoice_number' => $invNumber,
                'invoice_date' => $invDate,
                'formatted_invoice_date' => $formattedInvDate,
                'purchaser' => $purchaserLabel,
                'accounting_version' => $version,
                'reason' => $reasonLabel,
                'money_effect' => $moneyEffectVal,
                'money_effect_label' => $moneyEffectLabel,
                'inventory_action_label' => $invActionLabel,
                'total_amount' => $totalAmount,
                'utilized_credit' => $utilizedCredit,
                'available_credit' => $availableCredit,
                'utilization_status' => $utilStatus,
                'created_by' => (string) ($note->createdBy?->name ?? 'System'),
                'status' => 'Active',
                'notes' => trim((string) ($note->notes ?? '')),
                'items' => $formattedItems,
            ];

            $registerRows[] = $noteRow;

            // Group: Date -> Vendor -> Purchase Invoice -> Credit Notes
            if (! isset($dateGroups[$date])) {
                $dateGroups[$date] = [
                    'date' => $date,
                    'formatted_date' => $formattedDate,
                    'vendors' => [],
                    'subtotal_notes' => 0,
                    'subtotal_vendor_credit' => 0.0,
                    'subtotal_money_in' => 0.0,
                    'subtotal_money_out' => 0.0,
                ];
            }

            if (! isset($dateGroups[$date]['vendors'][$supId])) {
                $dateGroups[$date]['vendors'][$supId] = [
                    'supplier_id' => $supId,
                    'vendor_code' => $vendorCode,
                    'vendor_name' => $vendorName,
                    'invoices' => [],
                    'subtotal_notes' => 0,
                    'subtotal_vendor_credit' => 0.0,
                    'subtotal_money_in' => 0.0,
                    'subtotal_money_out' => 0.0,
                ];
            }

            if (! isset($dateGroups[$date]['vendors'][$supId]['invoices'][$invKey])) {
                $dateGroups[$date]['vendors'][$supId]['invoices'][$invKey] = [
                    'invoice_id' => $invId,
                    'invoice_number' => $invNumber,
                    'formatted_invoice_date' => $formattedInvDate,
                    'notes' => [],
                ];
            }

            $dateGroups[$date]['vendors'][$supId]['invoices'][$invKey]['notes'][] = $noteRow;
            $dateGroups[$date]['vendors'][$supId]['subtotal_notes']++;
            $dateGroups[$date]['subtotal_notes']++;

            if ($moneyEffectVal === PurchaseCreditMoneyEffect::VendorCredit->value) {
                $dateGroups[$date]['vendors'][$supId]['subtotal_vendor_credit'] = round($dateGroups[$date]['vendors'][$supId]['subtotal_vendor_credit'] + $totalAmount, 2);
                $dateGroups[$date]['subtotal_vendor_credit'] = round($dateGroups[$date]['subtotal_vendor_credit'] + $totalAmount, 2);
            } elseif ($moneyEffectVal === PurchaseCreditMoneyEffect::MoneyIn->value) {
                $dateGroups[$date]['vendors'][$supId]['subtotal_money_in'] = round($dateGroups[$date]['vendors'][$supId]['subtotal_money_in'] + $totalAmount, 2);
                $dateGroups[$date]['subtotal_money_in'] = round($dateGroups[$date]['subtotal_money_in'] + $totalAmount, 2);
            } elseif ($moneyEffectVal === PurchaseCreditMoneyEffect::MoneyOut->value) {
                $dateGroups[$date]['vendors'][$supId]['subtotal_money_out'] = round($dateGroups[$date]['vendors'][$supId]['subtotal_money_out'] + $totalAmount, 2);
                $dateGroups[$date]['subtotal_money_out'] = round($dateGroups[$date]['subtotal_money_out'] + $totalAmount, 2);
            }
        }

        $formattedDateGroups = [];
        foreach ($dateGroups as $dGroup) {
            $vendors = [];
            foreach ($dGroup['vendors'] as $vGroup) {
                $vGroup['invoices'] = array_values($vGroup['invoices']);
                $vendors[] = $vGroup;
            }
            $dGroup['vendors'] = $vendors;
            $formattedDateGroups[] = $dGroup;
        }

        return [
            ...$summary,
            'paginator' => $paginator,
            'date_groups' => $formattedDateGroups,
            'register_rows' => $registerRows,
            'product_adjustment_rows' => $productAdjustmentRows,
            'credit_application_rows' => $creditApplicationRows,
        ];
    }

    /**
     * Memory-safe cursor stream for Register CSV exports.
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function streamRegisterRows(array $filters): LazyCollection
    {
        return $this->baseActiveNotesQuery($filters)
            ->with([
                'supplier:id,name',
                'purchaseInvoice:id,invoice_number,original_business_date,created_at,purchaser_cart_id',
                'purchaseInvoice.purchaserCart:id,user_id',
                'purchaseInvoice.purchaserCart.user:id,name',
                'vendorAdvance:id,amount_remaining',
                'createdBy:id,name',
                'items.purchaserCartItem:id,purchaser_cart_id',
                'items.purchaserCartItem.cart:id,user_id',
                'items.purchaserCartItem.cart.user:id,name',
            ])
            ->orderBy('purchase_credit_notes.credit_date')
            ->orderBy('purchase_credit_notes.id')
            ->cursor()
            ->map(function (PurchaseCreditNote $note): array {
                $moneyEffectVal = $note->money_effect instanceof PurchaseCreditMoneyEffect ? $note->money_effect->value : (string) $note->money_effect;
                $total = round((float) $note->total_amount, 2);
                $available = $note->available_credit;
                $utilized = $moneyEffectVal === PurchaseCreditMoneyEffect::VendorCredit->value ? round(max(0.00, $total - $available), 2) : 0.00;

                return [
                    'credit_date' => $note->credit_date?->toDateString() ?? '',
                    'vendor_code' => 'SUP-'.(int) $note->supplier_id,
                    'vendor_name' => (string) ($note->supplier?->name ?? 'Unknown'),
                    'invoice_number' => (string) ($note->purchaseInvoice?->invoice_number ?? 'No Linked Invoice'),
                    'credit_note_number' => (string) $note->credit_note_number,
                    'vendor_credit_note_ref' => (string) ($note->vendor_credit_note_ref ?? ''),
                    'purchaser' => $this->resolveNotePurchaserLabel($note),
                    'accounting_version' => strtoupper((string) ($note->accounting_version ?? 'v1')),
                    'reason' => $this->resolveReasonLabel($note->reason),
                    'money_effect' => $moneyEffectVal,
                    'inventory_action' => (string) ($note->inventory_action instanceof PurchaseCreditInventoryAction ? $note->inventory_action->value : $note->inventory_action),
                    'total_amount' => $total,
                    'utilized_credit' => $utilized,
                    'available_credit' => $available,
                    'utilization_status' => str($note->utilization_status)->replace('_', ' ')->title()->toString(),
                    'created_by' => (string) ($note->createdBy?->name ?? 'System'),
                    'notes' => trim((string) ($note->notes ?? '')),
                ];
            });
    }

    /**
     * Memory-safe cursor stream for Product Adjustments CSV exports.
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function streamProductAdjustmentRows(array $filters): LazyCollection
    {
        $activeNoteIdsQuery = $this->baseActiveNotesQuery($filters)->select('purchase_credit_notes.id');

        return PurchaseCreditNoteItem::query()
            ->join('purchase_credit_notes as pcn', 'pcn.id', '=', 'purchase_credit_note_items.purchase_credit_note_id')
            ->join('suppliers as s', 's.id', '=', 'pcn.supplier_id')
            ->leftJoin('purchase_invoices as pi', 'pi.id', '=', 'pcn.purchase_invoice_id')
            ->leftJoin('products as p', 'p.id', '=', 'purchase_credit_note_items.product_id')
            ->whereIn('pcn.id', $activeNoteIdsQuery)
            ->select([
                'pcn.credit_date',
                'pcn.supplier_id',
                's.name as vendor_name',
                'pcn.credit_note_number',
                'pi.invoice_number',
                'p.sku as product_code',
                'p.name as product_name',
                'p.unit as product_unit',
                'purchase_credit_note_items.grade',
                'purchase_credit_note_items.quantity',
                'purchase_credit_note_items.unit',
                'purchase_credit_note_items.base_qty',
                'purchase_credit_note_items.unit_price',
                'purchase_credit_note_items.line_total',
                'purchase_credit_note_items.inventory_action',
                'purchase_credit_note_items.stock_movement_id',
                'purchase_credit_note_items.wastage_entry_id',
            ])
            ->orderBy('pcn.credit_date')
            ->orderBy('pcn.id')
            ->orderBy('purchase_credit_note_items.id')
            ->toBase()
            ->cursor()
            ->map(fn (object $r): array => [
                'credit_date' => Carbon::parse($r->credit_date)->toDateString(),
                'vendor_code' => 'SUP-'.(int) $r->supplier_id,
                'vendor_name' => (string) $r->vendor_name,
                'credit_note_number' => (string) $r->credit_note_number,
                'invoice_number' => (string) ($r->invoice_number ?? 'No Linked Invoice'),
                'product_code' => (string) ($r->product_code ?? '—'),
                'product_name' => (string) ($r->product_name ?? 'Unknown'),
                'grade' => (string) ($r->grade ?? '—'),
                'quantity' => round((float) $r->quantity, 3),
                'unit' => (string) ($r->unit ?? $r->product_unit ?? 'kg'),
                'base_qty' => round((float) $r->base_qty, 3),
                'unit_price' => round((float) $r->unit_price, 2),
                'line_total' => round((float) $r->line_total, 2),
                'inventory_action' => strtoupper((string) $r->inventory_action),
                'stock_movement_ref' => $r->stock_movement_id ? "SM-{$r->stock_movement_id}" : '—',
                'wastage_ref' => $r->wastage_entry_id ? "WST-{$r->wastage_entry_id}" : '—',
            ]);
    }

    /**
     * Memory-safe cursor stream for V2 Credit Applications CSV exports.
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function streamCreditApplicationRows(array $filters): LazyCollection
    {
        $activeNoteIdsQuery = $this->baseActiveNotesQuery($filters)->select('purchase_credit_notes.id');

        return VendorSettlementCreditAllocation::query()
            ->join('purchase_credit_notes as pcn', 'pcn.id', '=', 'vendor_settlement_credit_allocations.purchase_credit_note_id')
            ->join('suppliers as s', 's.id', '=', 'pcn.supplier_id')
            ->leftJoin('vendor_settlements as vs', 'vs.id', '=', 'vendor_settlement_credit_allocations.vendor_settlement_id')
            ->leftJoin('purchase_invoices as pi', 'pi.id', '=', 'vendor_settlement_credit_allocations.purchase_invoice_id')
            ->where('vendor_settlement_credit_allocations.is_reversed', false)
            ->whereIn('pcn.id', $activeNoteIdsQuery)
            ->select([
                'pcn.credit_date',
                'pcn.credit_note_number',
                'pcn.supplier_id',
                's.name as vendor_name',
                'vs.reference as settlement_number',
                'vs.payment_date as settlement_date',
                'pi.invoice_number',
                'vendor_settlement_credit_allocations.amount',
            ])
            ->orderBy('pcn.credit_date')
            ->orderBy('vendor_settlement_credit_allocations.id')
            ->toBase()
            ->cursor()
            ->map(fn (object $r): array => [
                'credit_date' => Carbon::parse($r->credit_date)->toDateString(),
                'credit_note_number' => (string) $r->credit_note_number,
                'vendor_code' => 'SUP-'.(int) $r->supplier_id,
                'vendor_name' => (string) $r->vendor_name,
                'settlement_number' => (string) ($r->settlement_number ?? '—'),
                'settlement_date' => $r->settlement_date ? Carbon::parse($r->settlement_date)->toDateString() : '',
                'invoice_number' => (string) ($r->invoice_number ?? '—'),
                'applied_amount' => round((float) $r->amount, 2),
            ]);
    }

    /**
     * Build Purchaser-wise summary without duplicating multi-purchaser notes.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function buildPurchaserSummary(array $filters): array
    {
        $notes = $this->baseActiveNotesQuery($filters)
            ->select([
                'purchase_credit_notes.id',
                'purchase_credit_notes.supplier_id',
                'purchase_credit_notes.purchase_invoice_id',
                'purchase_credit_notes.money_effect',
                'purchase_credit_notes.total_amount',
            ])
            ->with([
                'purchaseInvoice:id,purchaser_cart_id',
                'purchaseInvoice.purchaserCart:id,user_id',
                'purchaseInvoice.purchaserCart.user:id,name',
                'items:id,purchase_credit_note_id,purchaser_cart_item_id',
                'items.purchaserCartItem:id,purchaser_cart_id',
                'items.purchaserCartItem.cart:id,user_id',
                'items.purchaserCartItem.cart.user:id,name',
            ])
            ->get();

        $buckets = [];
        foreach ($notes as $note) {
            $label = $this->resolveNotePurchaserLabel($note);
            $key = $label;
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'purchaser_name' => $label,
                    'vendors' => [],
                    'invoices' => [],
                    'notes_count' => 0,
                    'vendor_credit_total' => 0.0,
                    'money_in_total' => 0.0,
                    'money_out_total' => 0.0,
                ];
            }

            $buckets[$key]['notes_count']++;
            $buckets[$key]['vendors'][(int) $note->supplier_id] = true;
            if ($note->purchase_invoice_id) {
                $buckets[$key]['invoices'][(int) $note->purchase_invoice_id] = true;
            }

            $amt = round((float) $note->total_amount, 2);
            $eff = $note->money_effect instanceof PurchaseCreditMoneyEffect ? $note->money_effect->value : (string) $note->money_effect;
            if ($eff === PurchaseCreditMoneyEffect::VendorCredit->value) {
                $buckets[$key]['vendor_credit_total'] = round($buckets[$key]['vendor_credit_total'] + $amt, 2);
            } elseif ($eff === PurchaseCreditMoneyEffect::MoneyIn->value) {
                $buckets[$key]['money_in_total'] = round($buckets[$key]['money_in_total'] + $amt, 2);
            } elseif ($eff === PurchaseCreditMoneyEffect::MoneyOut->value) {
                $buckets[$key]['money_out_total'] = round($buckets[$key]['money_out_total'] + $amt, 2);
            }
        }

        return collect($buckets)
            ->map(fn (array $b): array => [
                'purchaser_name' => $b['purchaser_name'],
                'vendors_count' => count($b['vendors']),
                'invoices_count' => count($b['invoices']),
                'credit_notes_count' => $b['notes_count'],
                'vendor_credit_total' => $b['vendor_credit_total'],
                'money_in_total' => $b['money_in_total'],
                'money_out_total' => $b['money_out_total'],
            ])
            ->sortByDesc(fn (array $r): float => $r['vendor_credit_total'] + $r['money_in_total'] + $r['money_out_total'])
            ->values()
            ->all();
    }

    /**
     * Build Inventory Adjustment summary grouped by product, grade, action, and unit.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function buildInventorySummary(array $filters): array
    {
        $activeNoteIdsQuery = $this->baseActiveNotesQuery($filters)->select('purchase_credit_notes.id');

        return PurchaseCreditNoteItem::query()
            ->join('products as p', 'p.id', '=', 'purchase_credit_note_items.product_id')
            ->whereIn('purchase_credit_note_items.purchase_credit_note_id', $activeNoteIdsQuery)
            ->where('purchase_credit_note_items.inventory_action', '!=', PurchaseCreditInventoryAction::None->value)
            ->selectRaw(
                'p.sku as product_code, '.
                'p.name as product_name, '.
                "COALESCE(purchase_credit_note_items.grade, '—') as grade, ".
                'purchase_credit_note_items.inventory_action, '.
                "COALESCE(purchase_credit_note_items.unit, p.unit, 'kg') as unit, ".
                'COALESCE(SUM(purchase_credit_note_items.quantity), 0) as total_qty, '.
                'COALESCE(SUM(purchase_credit_note_items.line_total), 0) as stock_valuation'
            )
            ->groupByRaw("p.sku, p.name, COALESCE(purchase_credit_note_items.grade, '—'), purchase_credit_note_items.inventory_action, COALESCE(purchase_credit_note_items.unit, p.unit, 'kg')")
            ->orderByDesc('stock_valuation')
            ->toBase()
            ->get()
            ->map(fn (object $r): array => [
                'product_code' => (string) ($r->product_code ?? '—'),
                'product_name' => (string) $r->product_name,
                'grade' => (string) $r->grade,
                'inventory_action_label' => PurchaseCreditInventoryAction::tryFrom((string) $r->inventory_action)?->label() ?? ucfirst((string) $r->inventory_action),
                'quantity' => round((float) $r->total_qty, 3),
                'unit' => (string) $r->unit,
                'stock_valuation' => round((float) $r->stock_valuation, 2),
            ])
            ->all();
    }

    private function resolveNotePurchaserLabel(PurchaseCreditNote $note): string
    {
        $names = [];
        if ($note->purchaseInvoice?->purchaserCart?->user?->name) {
            $names[(int) $note->purchaseInvoice->purchaserCart->user->id] = (string) $note->purchaseInvoice->purchaserCart->user->name;
        }
        foreach ($note->items as $item) {
            $u = $item->purchaserCartItem?->cart?->user;
            if ($u) {
                $names[(int) $u->id] = (string) $u->name;
            }
        }

        if ($names === []) {
            return 'Unassigned';
        }

        if (count($names) > 1) {
            return 'Multiple Purchasers';
        }

        return (string) reset($names);
    }

    private function resolveReasonLabel(mixed $reason): string
    {
        if ($reason instanceof PurchaseCreditReason) {
            return $reason->label();
        }

        if (is_string($reason) && $reason !== '') {
            return PurchaseCreditReason::tryFrom($reason)?->label()
                ?? str($reason)->replace('_', ' ')->title()->toString();
        }

        return 'Adjustment';
    }
}
