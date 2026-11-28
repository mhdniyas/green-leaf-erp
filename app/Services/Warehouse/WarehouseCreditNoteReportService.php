<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\Inventory\ProductGrade;
use App\Enums\Warehouse\WarehouseCreditInventoryAction;
use App\Enums\Warehouse\WarehouseCreditNoteStatus;
use App\Enums\Warehouse\WarehouseCreditReason;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseCreditNote;
use App\Models\WarehouseCreditNoteItem;
use App\Support\CashbookAccess;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Contracts\Database\Eloquent\Builder as EloquentContractBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * Shared, read-only reporting service for Warehouse Credit Notes.
 *
 * Authoritative valuation rules (matching WarehouseCreditNoteService & JournalService):
 * - Status = active (excludes draft, voided, soft-deleted)
 * - Accounting date = business_date
 * - Stock IN: items.line_total (Inventory Debit +)
 * - Stock OUT: items.fifo_cost_total (Inventory Credit -)
 * - Damage: items.fifo_cost_total (Inventory Credit -)
 * - Net Stock Valuation Movement = Stock IN - Stock OUT - Damage
 * - Gross Adjustment Value = Stock IN + Stock OUT + Damage
 */
class WarehouseCreditNoteReportService
{
    public const MAX_DETAILED_PDF_NOTES = 500;

    /**
     * Resolve authorized warehouse IDs for the user.
     * Returns null only for explicitly authorized global users.
     *
     * @return array<int, int>|null
     */
    public function resolveAuthorizedWarehouseIds(?User $user): ?array
    {
        if (! $user instanceof User) {
            return [];
        }

        if ($user->isMainAdmin() || $user->hasRole('admin')) {
            return null;
        }

        if (! $user->hasAnyRole(['accounts']) || ! $user->can(CashbookAccess::WarehouseCreditNotesView)) {
            return [];
        }

        if ($user->hasAllWarehouseAccess()) {
            return null;
        }

        return $user->warehouses()
            ->pluck('warehouses.id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Validate and resolve report filters using the configured business timezone.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     timeframe: string,
     *     from_date: string,
     *     to_date: string,
     *     warehouse_id: int|null,
     *     warehouse_code: string|null,
     *     warehouse_name: string,
     *     inventory_action: string|null,
     *     product_id: int|null,
     *     grade: string|null,
     *     report_type: string,
     *     authorized_warehouse_ids: array<int, int>|null,
     *     period_label: string
     * }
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

        $authorizedIds = $this->resolveAuthorizedWarehouseIds($user);
        $warehouseId = isset($input['warehouse_id']) && $input['warehouse_id'] !== '' ? (int) $input['warehouse_id'] : null;

        if ($warehouseId !== null && $authorizedIds !== null && ! in_array($warehouseId, $authorizedIds, true)) {
            abort(403, 'You are not authorized to view credit notes for the selected warehouse.');
        }

        $warehouse = $warehouseId !== null ? Warehouse::query()->select(['id', 'code', 'name'])->find($warehouseId) : null;
        if ($warehouseId !== null && ! $warehouse) {
            abort(404, 'Selected warehouse not found.');
        }

        $action = trim((string) ($input['inventory_action'] ?? ''));
        $inventoryAction = ($action !== '' && $action !== 'all') ? $action : null;

        $productId = isset($input['product_id']) && $input['product_id'] !== '' ? (int) $input['product_id'] : null;
        $rawGrade = trim((string) ($input['grade'] ?? ''));
        $grade = ($rawGrade !== '' && $rawGrade !== 'all') ? $rawGrade : null;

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
            'warehouse_id' => $warehouseId,
            'warehouse_code' => $warehouse?->code,
            'warehouse_name' => $warehouse ? "{$warehouse->name} ({$warehouse->code})" : 'All Authorized Warehouses',
            'inventory_action' => $inventoryAction,
            'product_id' => $productId,
            'grade' => $grade,
            'report_type' => $reportType,
            'authorized_warehouse_ids' => $authorizedIds,
            'period_label' => $periodLabel,
        ];
    }

    /**
     * @param  array<int, int>|null  $authorizedIds
     * @return Collection<int, Warehouse>
     */
    public function getAuthorizedWarehouses(?array $authorizedIds): Collection
    {
        return Warehouse::query()
            ->select(['id', 'code', 'name'])
            ->where('is_active', true)
            ->when($authorizedIds !== null, fn (Builder $q) => $q->whereIn('id', $authorizedIds))
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Product>
     */
    public function getProductsForFilter(): Collection
    {
        return Product::query()
            ->select(['id', 'name', 'sku'])
            ->orderBy('name')
            ->get();
    }

    /**
     * Base query for active WarehouseCreditNotes in the selected period and scope.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<WarehouseCreditNote>
     */
    public function baseActiveNotesQuery(array $filters): Builder
    {
        $query = WarehouseCreditNote::query()
            ->whereDate('warehouse_credit_notes.business_date', '>=', $filters['from_date'])
            ->whereDate('warehouse_credit_notes.business_date', '<=', $filters['to_date'])
            ->where('warehouse_credit_notes.status', WarehouseCreditNoteStatus::Active->value);

        if ($filters['warehouse_id'] !== null) {
            $query->where('warehouse_credit_notes.warehouse_id', $filters['warehouse_id']);
        } elseif ($filters['authorized_warehouse_ids'] !== null) {
            $query->whereIn('warehouse_credit_notes.warehouse_id', $filters['authorized_warehouse_ids']);
        }

        if ($this->hasItemFilters($filters)) {
            $query->whereHas('items', function (Builder $iq) use ($filters): void {
                $this->applyItemFilters($iq, $filters);
            });
        }

        return $query;
    }

    /**
     * Base query joined to items for authoritative item-level valuation aggregation.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<WarehouseCreditNoteItem>
     */
    private function baseFilteredItemsQuery(array $filters): Builder
    {
        $query = WarehouseCreditNoteItem::query()
            ->join('warehouse_credit_notes as wcn', 'wcn.id', '=', 'warehouse_credit_note_items.warehouse_credit_note_id')
            ->join('warehouses as w', 'w.id', '=', 'wcn.warehouse_id')
            ->whereNull('wcn.deleted_at')
            ->whereDate('wcn.business_date', '>=', $filters['from_date'])
            ->whereDate('wcn.business_date', '<=', $filters['to_date'])
            ->where('wcn.status', WarehouseCreditNoteStatus::Active->value);

        if ($filters['warehouse_id'] !== null) {
            $query->where('wcn.warehouse_id', $filters['warehouse_id']);
        } elseif ($filters['authorized_warehouse_ids'] !== null) {
            $query->whereIn('wcn.warehouse_id', $filters['authorized_warehouse_ids']);
        }

        $this->applyItemFilters($query, $filters, 'warehouse_credit_note_items.');

        return $query;
    }

    /**
     * Build lightweight Summary Report using SQL-level GROUP BY aggregation.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildSummaryReport(array $filters): array
    {
        $itemsQuery = $this->baseFilteredItemsQuery($filters);

        $overviewAgg = (clone $itemsQuery)
            ->selectRaw(
                'COUNT(DISTINCT wcn.id) as total_credit_notes, '.
                'COUNT(DISTINCT wcn.warehouse_id) as total_affected_warehouses, '.
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'in' THEN warehouse_credit_note_items.line_total ELSE 0 END), 0) as stock_in_value, ".
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'out' THEN warehouse_credit_note_items.fifo_cost_total ELSE 0 END), 0) as stock_out_value, ".
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'damage' THEN warehouse_credit_note_items.fifo_cost_total ELSE 0 END), 0) as damage_value"
            )
            ->toBase()
            ->first();

        $stockIn = round((float) ($overviewAgg->stock_in_value ?? 0), 2);
        $stockOut = round((float) ($overviewAgg->stock_out_value ?? 0), 2);
        $damage = round((float) ($overviewAgg->damage_value ?? 0), 2);
        $grossAdjustment = round($stockIn + $stockOut + $damage, 2);
        $netMovement = round($stockIn - $stockOut - $damage, 2);

        // Daily aggregation in SQL
        $dailyRowsRaw = (clone $itemsQuery)
            ->selectRaw(
                'DATE(wcn.business_date) as report_date, '.
                'COUNT(DISTINCT wcn.warehouse_id) as warehouses_count, '.
                'COUNT(DISTINCT wcn.id) as credit_notes_count, '.
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'in' THEN warehouse_credit_note_items.line_total ELSE 0 END), 0) as stock_in_value, ".
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'out' THEN warehouse_credit_note_items.fifo_cost_total ELSE 0 END), 0) as stock_out_value, ".
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'damage' THEN warehouse_credit_note_items.fifo_cost_total ELSE 0 END), 0) as damage_value"
            )
            ->groupByRaw('DATE(wcn.business_date)')
            ->orderBy('report_date')
            ->toBase()
            ->get()
            ->keyBy('report_date');

        $dailySummary = [];
        foreach (CarbonPeriod::create($filters['from_date'], $filters['to_date']) as $carbonDate) {
            $d = $carbonDate->toDateString();
            $r = $dailyRowsRaw->get($d);
            $dIn = $r ? round((float) $r->stock_in_value, 2) : 0.00;
            $dOut = $r ? round((float) $r->stock_out_value, 2) : 0.00;
            $dDmg = $r ? round((float) $r->damage_value, 2) : 0.00;

            $dailySummary[] = [
                'date' => $d,
                'formatted_date' => $carbonDate->format('d M Y'),
                'warehouses_count' => $r ? (int) $r->warehouses_count : 0,
                'credit_notes_count' => $r ? (int) $r->credit_notes_count : 0,
                'stock_in_value' => $dIn,
                'stock_out_value' => $dOut,
                'damage_value' => $dDmg,
                'gross_adjustment_value' => round($dIn + $dOut + $dDmg, 2),
                'net_movement_value' => round($dIn - $dOut - $dDmg, 2),
            ];
        }

        // Warehouse-wise aggregation in SQL
        $warehouseRowsRaw = (clone $itemsQuery)
            ->selectRaw(
                'wcn.warehouse_id, '.
                'w.code as warehouse_code, '.
                'w.name as warehouse_name, '.
                'COUNT(DISTINCT wcn.id) as credit_notes_count, '.
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'in' THEN warehouse_credit_note_items.line_total ELSE 0 END), 0) as stock_in_value, ".
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'out' THEN warehouse_credit_note_items.fifo_cost_total ELSE 0 END), 0) as stock_out_value, ".
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'damage' THEN warehouse_credit_note_items.fifo_cost_total ELSE 0 END), 0) as damage_value"
            )
            ->groupBy(['wcn.warehouse_id', 'w.code', 'w.name'])
            ->toBase()
            ->get();

        $warehouseSummary = $warehouseRowsRaw
            ->map(function (object $r): array {
                $wIn = round((float) $r->stock_in_value, 2);
                $wOut = round((float) $r->stock_out_value, 2);
                $wDmg = round((float) $r->damage_value, 2);

                return [
                    'warehouse_id' => (int) $r->warehouse_id,
                    'warehouse_code' => (string) $r->warehouse_code,
                    'warehouse_name' => (string) $r->warehouse_name,
                    'credit_notes_count' => (int) $r->credit_notes_count,
                    'stock_in_value' => $wIn,
                    'stock_out_value' => $wOut,
                    'damage_value' => $wDmg,
                    'gross_adjustment_value' => round($wIn + $wOut + $wDmg, 2),
                    'net_movement_value' => round($wIn - $wOut - $wDmg, 2),
                ];
            })
            ->sortByDesc('gross_adjustment_value')
            ->values()
            ->all();

        // Daily Warehouse-wise aggregation in SQL
        $dailyWhRowsRaw = (clone $itemsQuery)
            ->selectRaw(
                'DATE(wcn.business_date) as report_date, '.
                'wcn.warehouse_id, '.
                'w.code as warehouse_code, '.
                'w.name as warehouse_name, '.
                'COUNT(DISTINCT wcn.id) as credit_notes_count, '.
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'in' THEN warehouse_credit_note_items.line_total ELSE 0 END), 0) as stock_in_value, ".
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'out' THEN warehouse_credit_note_items.fifo_cost_total ELSE 0 END), 0) as stock_out_value, ".
                "COALESCE(SUM(CASE WHEN warehouse_credit_note_items.inventory_action = 'damage' THEN warehouse_credit_note_items.fifo_cost_total ELSE 0 END), 0) as damage_value"
            )
            ->groupByRaw('DATE(wcn.business_date), wcn.warehouse_id, w.code, w.name')
            ->orderBy('report_date')
            ->orderBy('w.name')
            ->toBase()
            ->get();

        $dailyWarehouseRows = [];
        $dailyWarehouseGrouped = [];

        foreach ($dailyWhRowsRaw as $r) {
            $d = (string) $r->report_date;
            $dIn = round((float) $r->stock_in_value, 2);
            $dOut = round((float) $r->stock_out_value, 2);
            $dDmg = round((float) $r->damage_value, 2);
            $gross = round($dIn + $dOut + $dDmg, 2);

            $row = [
                'date' => $d,
                'formatted_date' => Carbon::parse($d)->format('d M Y'),
                'warehouse_id' => (int) $r->warehouse_id,
                'warehouse_code' => (string) $r->warehouse_code,
                'warehouse_name' => (string) $r->warehouse_name,
                'credit_notes_count' => (int) $r->credit_notes_count,
                'stock_in_value' => $dIn,
                'stock_out_value' => $dOut,
                'damage_value' => $dDmg,
                'gross_adjustment_value' => $gross,
                'net_movement_value' => round($dIn - $dOut - $dDmg, 2),
            ];

            $dailyWarehouseRows[] = $row;

            if (! isset($dailyWarehouseGrouped[$d])) {
                $dailyMeta = $dailyRowsRaw->get($d);
                $subIn = $dailyMeta ? round((float) $dailyMeta->stock_in_value, 2) : 0.00;
                $subOut = $dailyMeta ? round((float) $dailyMeta->stock_out_value, 2) : 0.00;
                $subDmg = $dailyMeta ? round((float) $dailyMeta->damage_value, 2) : 0.00;

                $dailyWarehouseGrouped[$d] = [
                    'date' => $d,
                    'formatted_date' => $row['formatted_date'],
                    'rows' => [],
                    'subtotal_notes' => $dailyMeta ? (int) $dailyMeta->credit_notes_count : 0,
                    'subtotal_in' => $subIn,
                    'subtotal_out' => $subOut,
                    'subtotal_damage' => $subDmg,
                    'subtotal_gross' => round($subIn + $subOut + $subDmg, 2),
                ];
            }

            $dailyWarehouseGrouped[$d]['rows'][] = $row;
        }

        return [
            'filters' => $filters,
            'overview' => [
                'period_label' => $filters['period_label'],
                'from_date' => $filters['from_date'],
                'to_date' => $filters['to_date'],
                'warehouse_name' => $filters['warehouse_name'],
                'total_credit_notes' => (int) ($overviewAgg->total_credit_notes ?? 0),
                'total_affected_warehouses' => (int) ($overviewAgg->total_affected_warehouses ?? 0),
                'stock_in_value' => $stockIn,
                'stock_out_value' => $stockOut,
                'damage_value' => $damage,
                'gross_adjustment_value' => $grossAdjustment,
                'net_movement_value' => $netMovement,
            ],
            'daily_summary' => $dailySummary,
            'warehouse_summary' => $warehouseSummary,
            'daily_warehouse_rows' => $dailyWarehouseRows,
            'daily_warehouse_grouped' => array_values($dailyWarehouseGrouped),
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
                'warehouse:id,code,name',
                'journalEntry:id,entry_number',
                'finalizedBy:id,name',
                'items' => function ($iq) use ($filters): void {
                    $this->applyItemFilters($iq, $filters);
                    $iq->with('product:id,name,sku,unit');
                },
            ])
            ->orderBy('warehouse_credit_notes.business_date')
            ->orderBy('warehouse_credit_notes.warehouse_id')
            ->orderBy('warehouse_credit_notes.id');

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

        foreach ($notes as $note) {
            /** @var WarehouseCreditNote $note */
            $date = $note->business_date?->toDateString() ?? '';
            $formattedDate = $note->business_date?->format('d M Y') ?? '—';
            $whId = (int) $note->warehouse_id;
            $whCode = (string) ($note->warehouse?->code ?? '—');
            $whName = (string) ($note->warehouse?->name ?? 'Unknown Warehouse');
            $reasonLabel = $this->resolveReasonLabel($note->reason);
            $journalRef = $note->journalEntry?->entry_number ?? ($note->journal_entry_id ? "JE-{$note->journal_entry_id}" : '—');
            $finalizedBy = (string) ($note->finalizedBy?->name ?? 'System');
            $finalizedAt = $note->finalized_at?->format('d M Y, h:i A') ?? '—';

            $noteIn = 0.0;
            $noteOut = 0.0;
            $noteDamage = 0.0;
            $actionsSeen = [];
            $formattedItems = [];

            foreach ($note->items as $item) {
                /** @var WarehouseCreditNoteItem $item */
                $action = $item->inventory_action instanceof WarehouseCreditInventoryAction
                    ? $item->inventory_action
                    : WarehouseCreditInventoryAction::tryFrom((string) $item->inventory_action);
                $actionVal = $action?->value ?? (string) $item->inventory_action;
                $actionsSeen[$actionVal] = $action?->label() ?? strtoupper($actionVal);

                $inVal = $actionVal === 'in' ? round((float) $item->line_total, 2) : 0.00;
                $outVal = $actionVal === 'out' ? round((float) $item->fifo_cost_total, 2) : 0.00;
                $dmgVal = $actionVal === 'damage' ? round((float) $item->fifo_cost_total, 2) : 0.00;

                $noteIn = round($noteIn + $inVal, 2);
                $noteOut = round($noteOut + $outVal, 2);
                $noteDamage = round($noteDamage + $dmgVal, 2);

                $gradeLabel = $item->grade instanceof ProductGrade
                    ? $item->grade->label()
                    : (string) $item->grade;

                $itemRow = [
                    'product_code' => (string) ($item->product?->sku ?? '—'),
                    'product_name' => (string) ($item->product?->name ?? 'Unknown Product'),
                    'grade' => $gradeLabel,
                    'inventory_action' => $actionVal,
                    'inventory_action_label' => $action?->label() ?? strtoupper($actionVal),
                    'quantity' => round((float) $item->quantity, 3),
                    'unit' => (string) ($item->unit ?? $item->product?->unit ?? 'kg'),
                    'base_qty' => round((float) $item->base_qty, 3),
                    'valuation_rate' => round((float) $item->valuation_rate, 2),
                    'stock_in_value' => $inVal,
                    'fifo_cost' => round((float) $item->fifo_cost_total, 2),
                    'wastage_ref' => $item->wastage_entry_id ? "WST-{$item->wastage_entry_id}" : '—',
                ];

                $formattedItems[] = $itemRow;
                $productAdjustmentRows[] = [
                    'business_date' => $date,
                    'warehouse_code' => $whCode,
                    'warehouse_name' => $whName,
                    'credit_note_number' => (string) $note->credit_note_number,
                    ...$itemRow,
                ];
            }

            $noteGross = round($noteIn + $noteOut + $noteDamage, 2);
            $noteNet = round($noteIn - $noteOut - $noteDamage, 2);
            $actionSummary = count($actionsSeen) === 1 ? (string) reset($actionsSeen) : 'Mixed ('.implode(', ', $actionsSeen).')';

            $registerRows[] = [
                'credit_note_id' => (int) $note->id,
                'public_uuid' => (string) $note->public_uuid,
                'business_date' => $date,
                'formatted_date' => $formattedDate,
                'warehouse_code' => $whCode,
                'warehouse_name' => $whName,
                'credit_note_number' => (string) $note->credit_note_number,
                'inventory_action_label' => $actionSummary,
                'reason' => $reasonLabel,
                'remarks' => trim((string) ($note->remarks ?? '')),
                'status' => 'Active',
                'journal_entry_ref' => $journalRef,
                'finalized_by' => $finalizedBy,
                'finalized_at' => $finalizedAt,
                'stock_in_value' => $noteIn,
                'stock_out_value' => $noteOut,
                'damage_value' => $noteDamage,
                'gross_adjustment_value' => $noteGross,
                'net_movement_value' => $noteNet,
                'items' => $formattedItems,
            ];

            if (! isset($dateGroups[$date])) {
                $dateGroups[$date] = [
                    'date' => $date,
                    'formatted_date' => $formattedDate,
                    'warehouses' => [],
                    'subtotal_notes' => 0,
                    'subtotal_in' => 0.0,
                    'subtotal_out' => 0.0,
                    'subtotal_damage' => 0.0,
                    'subtotal_gross' => 0.0,
                ];
            }

            if (! isset($dateGroups[$date]['warehouses'][$whId])) {
                $dateGroups[$date]['warehouses'][$whId] = [
                    'warehouse_id' => $whId,
                    'warehouse_code' => $whCode,
                    'warehouse_name' => $whName,
                    'notes' => [],
                    'subtotal_notes' => 0,
                    'subtotal_in' => 0.0,
                    'subtotal_out' => 0.0,
                    'subtotal_damage' => 0.0,
                    'subtotal_gross' => 0.0,
                ];
            }

            $dateGroups[$date]['warehouses'][$whId]['notes'][] = end($registerRows);
            $dateGroups[$date]['warehouses'][$whId]['subtotal_notes']++;
            $dateGroups[$date]['warehouses'][$whId]['subtotal_in'] = round($dateGroups[$date]['warehouses'][$whId]['subtotal_in'] + $noteIn, 2);
            $dateGroups[$date]['warehouses'][$whId]['subtotal_out'] = round($dateGroups[$date]['warehouses'][$whId]['subtotal_out'] + $noteOut, 2);
            $dateGroups[$date]['warehouses'][$whId]['subtotal_damage'] = round($dateGroups[$date]['warehouses'][$whId]['subtotal_damage'] + $noteDamage, 2);
            $dateGroups[$date]['warehouses'][$whId]['subtotal_gross'] = round($dateGroups[$date]['warehouses'][$whId]['subtotal_gross'] + $noteGross, 2);

            $dateGroups[$date]['subtotal_notes']++;
            $dateGroups[$date]['subtotal_in'] = round($dateGroups[$date]['subtotal_in'] + $noteIn, 2);
            $dateGroups[$date]['subtotal_out'] = round($dateGroups[$date]['subtotal_out'] + $noteOut, 2);
            $dateGroups[$date]['subtotal_damage'] = round($dateGroups[$date]['subtotal_damage'] + $noteDamage, 2);
            $dateGroups[$date]['subtotal_gross'] = round($dateGroups[$date]['subtotal_gross'] + $noteGross, 2);
        }

        $formattedDateGroups = [];
        foreach ($dateGroups as $dGroup) {
            $dGroup['warehouses'] = array_values($dGroup['warehouses']);
            $formattedDateGroups[] = $dGroup;
        }

        return [
            ...$summary,
            'paginator' => $paginator,
            'date_groups' => $formattedDateGroups,
            'register_rows' => $registerRows,
            'product_adjustment_rows' => $productAdjustmentRows,
        ];
    }

    /**
     * Memory-safe cursor stream of credit note register rows for large CSV exports.
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function streamRegisterRows(array $filters): LazyCollection
    {
        return $this->baseActiveNotesQuery($filters)
            ->with([
                'warehouse:id,code,name',
                'journalEntry:id,entry_number',
                'finalizedBy:id,name',
                'items' => fn ($iq) => $this->applyItemFilters($iq, $filters),
            ])
            ->orderBy('warehouse_credit_notes.business_date')
            ->orderBy('warehouse_credit_notes.id')
            ->cursor()
            ->map(function (WarehouseCreditNote $note): array {
                $in = 0.0;
                $out = 0.0;
                $dmg = 0.0;
                $actions = [];
                foreach ($note->items as $item) {
                    $act = $item->inventory_action instanceof WarehouseCreditInventoryAction
                        ? $item->inventory_action->value
                        : (string) $item->inventory_action;
                    $actions[$act] = strtoupper($act);
                    if ($act === 'in') {
                        $in = round($in + (float) $item->line_total, 2);
                    } elseif ($act === 'out') {
                        $out = round($out + (float) $item->fifo_cost_total, 2);
                    } elseif ($act === 'damage') {
                        $dmg = round($dmg + (float) $item->fifo_cost_total, 2);
                    }
                }

                return [
                    'business_date' => $note->business_date?->toDateString() ?? '',
                    'warehouse_code' => (string) ($note->warehouse?->code ?? '—'),
                    'warehouse_name' => (string) ($note->warehouse?->name ?? 'Unknown'),
                    'credit_note_number' => (string) $note->credit_note_number,
                    'inventory_action_label' => count($actions) === 1 ? (string) reset($actions) : implode(', ', $actions),
                    'reason' => $this->resolveReasonLabel($note->reason),
                    'remarks' => trim((string) ($note->remarks ?? '')),
                    'journal_entry_ref' => $note->journalEntry?->entry_number ?? ($note->journal_entry_id ? "JE-{$note->journal_entry_id}" : '—'),
                    'finalized_by' => (string) ($note->finalizedBy?->name ?? 'System'),
                    'finalized_at' => $note->finalized_at?->format('Y-m-d H:i:s') ?? '',
                    'stock_in_value' => $in,
                    'stock_out_value' => $out,
                    'damage_value' => $dmg,
                    'gross_adjustment_value' => round($in + $out + $dmg, 2),
                    'status' => 'Active',
                ];
            });
    }

    /**
     * Memory-safe cursor stream of product adjustment rows for large CSV exports.
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function streamProductAdjustmentRows(array $filters): LazyCollection
    {
        return $this->baseFilteredItemsQuery($filters)
            ->leftJoin('products as p', 'p.id', '=', 'warehouse_credit_note_items.product_id')
            ->select([
                'wcn.business_date',
                'w.code as warehouse_code',
                'w.name as warehouse_name',
                'wcn.credit_note_number',
                'p.sku as product_code',
                'p.name as product_name',
                'p.unit as product_unit',
                'warehouse_credit_note_items.grade',
                'warehouse_credit_note_items.inventory_action',
                'warehouse_credit_note_items.quantity',
                'warehouse_credit_note_items.unit',
                'warehouse_credit_note_items.base_qty',
                'warehouse_credit_note_items.valuation_rate',
                'warehouse_credit_note_items.line_total',
                'warehouse_credit_note_items.fifo_cost_total',
                'warehouse_credit_note_items.wastage_entry_id',
            ])
            ->orderBy('wcn.business_date')
            ->orderBy('wcn.id')
            ->orderBy('warehouse_credit_note_items.id')
            ->toBase()
            ->cursor()
            ->map(function (object $row): array {
                $act = (string) $row->inventory_action;

                return [
                    'business_date' => Carbon::parse($row->business_date)->toDateString(),
                    'warehouse_code' => (string) $row->warehouse_code,
                    'warehouse_name' => (string) $row->warehouse_name,
                    'credit_note_number' => (string) $row->credit_note_number,
                    'product_code' => (string) ($row->product_code ?? '—'),
                    'product_name' => (string) ($row->product_name ?? 'Unknown'),
                    'grade' => (string) $row->grade,
                    'inventory_action' => strtoupper($act),
                    'quantity' => round((float) $row->quantity, 3),
                    'unit' => (string) ($row->unit ?? $row->product_unit ?? 'kg'),
                    'base_qty' => round((float) $row->base_qty, 3),
                    'valuation_rate' => round((float) $row->valuation_rate, 2),
                    'stock_in_value' => $act === 'in' ? round((float) $row->line_total, 2) : 0.00,
                    'fifo_cost' => round((float) $row->fifo_cost_total, 2),
                    'wastage_ref' => $row->wastage_entry_id ? "WST-{$row->wastage_entry_id}" : '—',
                ];
            });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function hasItemFilters(array $filters): bool
    {
        return $filters['inventory_action'] !== null
            || $filters['product_id'] !== null
            || $filters['grade'] !== null;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyItemFilters(EloquentContractBuilder $query, array $filters, string $prefix = ''): void
    {
        if ($filters['inventory_action'] !== null) {
            $query->where($prefix.'inventory_action', $filters['inventory_action']);
        }

        if ($filters['product_id'] !== null) {
            $query->where($prefix.'product_id', $filters['product_id']);
        }

        if ($filters['grade'] !== null) {
            $query->where($prefix.'grade', $filters['grade']);
        }
    }

    private function resolveReasonLabel(mixed $reason): string
    {
        if ($reason instanceof WarehouseCreditReason) {
            return $reason->label();
        }

        if (is_string($reason) && $reason !== '') {
            return WarehouseCreditReason::tryFrom($reason)?->label()
                ?? str($reason)->replace('_', ' ')->title()->toString();
        }

        return 'Adjustment';
    }
}
