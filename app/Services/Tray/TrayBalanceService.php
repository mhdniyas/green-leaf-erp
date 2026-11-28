<?php

declare(strict_types=1);

namespace App\Services\Tray;

use App\Models\Shop;
use App\Models\TrayLedgerEntry;
use App\Models\TrayMovement;
use App\Models\TrayType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TrayBalanceService
{
    /**
     * Authoritative dashboard data using grouped SQL aggregations (zero N+1).
     */
    public function getDashboardData(?int $onlyShopId = null): array
    {
        $trayTypes = TrayType::query()->orderBy('id')->get();
        $trayTypesById = $trayTypes->keyBy('id');
        $activeTrayTypes = $trayTypes->where('is_active', true)->values();

        // 1. Grouped aggregation on tray_movements
        $movementAgg = TrayMovement::query()
            ->when($onlyShopId !== null, fn ($q) => $q->where('shop_id', $onlyShopId))
            ->select(
                'shop_id',
                'tray_type_id',
                DB::raw('SUM(sent_qty) as total_sent'),
                DB::raw('SUM(returned_qty) as total_returned')
            )
            ->groupBy('shop_id', 'tray_type_id')
            ->get();

        // 2. Grouped aggregation on tray_ledger_entries
        $ledgerAgg = TrayLedgerEntry::query()
            ->when($onlyShopId !== null, fn ($q) => $q->where('shop_id', $onlyShopId))
            ->select(
                'shop_id',
                'tray_type_id',
                DB::raw('SUM(returned_qty) as ledger_returned'),
                DB::raw('SUM(adjustment_qty) as net_adjustments'),
                DB::raw("MAX(CASE WHEN entry_type IN ('balance_adjustment', 'reversal') THEN 1 ELSE 0 END) as has_verified_adjustment")
            )
            ->groupBy('shop_id', 'tray_type_id')
            ->get();

        // Merge (shop_id, tray_type_id) totals
        $mergedByShop = [];
        $typeTotals = [];
        $verifiedShopIds = [];

        foreach ($movementAgg as $row) {
            $sid = (int) $row->shop_id;
            $tid = (int) $row->tray_type_id;
            $sent = (int) $row->total_sent;
            $ret = (int) $row->total_returned;

            $mergedByShop[$sid][$tid] = [
                'sent' => $sent,
                'returned' => $ret,
                'adjustments' => 0,
            ];

            $typeTotals[$tid]['sent'] = ($typeTotals[$tid]['sent'] ?? 0) + $sent;
            $typeTotals[$tid]['returned'] = ($typeTotals[$tid]['returned'] ?? 0) + $ret;
            $typeTotals[$tid]['adjustments'] = $typeTotals[$tid]['adjustments'] ?? 0;
        }

        foreach ($ledgerAgg as $row) {
            $sid = (int) $row->shop_id;
            $tid = (int) $row->tray_type_id;
            $lRet = (int) $row->ledger_returned;
            $adj = (int) $row->net_adjustments;

            if ((int) $row->has_verified_adjustment === 1) {
                $verifiedShopIds[$sid] = true;
            }

            if (! isset($mergedByShop[$sid][$tid])) {
                $mergedByShop[$sid][$tid] = ['sent' => 0, 'returned' => 0, 'adjustments' => 0];
            }

            $mergedByShop[$sid][$tid]['returned'] += $lRet;
            $mergedByShop[$sid][$tid]['adjustments'] += $adj;

            $typeTotals[$tid]['sent'] = $typeTotals[$tid]['sent'] ?? 0;
            $typeTotals[$tid]['returned'] = ($typeTotals[$tid]['returned'] ?? 0) + $lRet;
            $typeTotals[$tid]['adjustments'] = ($typeTotals[$tid]['adjustments'] ?? 0) + $adj;
        }

        // 3. Latest non-zero movement(s) across both tray_movements and tray_ledger_entries
        $latestByShop = $this->getLatestMovementsByShop($onlyShopId);

        // 4. Shops (active + any inactive shops with movement/ledger history)
        $shopIdsWithData = array_keys($mergedByShop);
        $shops = Shop::query()
            ->when(
                $onlyShopId !== null,
                fn ($q) => $q->where('id', $onlyShopId),
                fn ($q) => $q->where(function ($sub) use ($shopIdsWithData) {
                    $sub->where('status', 'active');
                    if (! empty($shopIdsWithData)) {
                        $sub->orWhereIn('id', $shopIdsWithData);
                    }
                })
            )
            ->orderBy('name')
            ->get(['id', 'name', 'status']);

        $traysData = $trayTypes->map(function (TrayType $type) use ($typeTotals) {
            $sent = $typeTotals[$type->id]['sent'] ?? 0;
            $returned = $typeTotals[$type->id]['returned'] ?? 0;
            $adjustments = $typeTotals[$type->id]['adjustments'] ?? 0;
            $withShops = $sent - $returned + $adjustments;
            $totalOwned = (int) $type->total_owned;
            $inWarehouse = $totalOwned > 0 ? ($totalOwned - $withShops) : null;

            return [
                'id' => $type->id,
                'name' => $type->name,
                'total_owned' => $totalOwned,
                'with_shops' => $withShops,
                'in_warehouse' => $inWarehouse,
                'is_active' => (bool) $type->is_active,
                'sent_total' => $sent,
                'returned_total' => $returned,
                'adjustments_total' => $adjustments,
            ];
        });

        $shopCards = $shops->map(function (Shop $shop) use ($mergedByShop, $latestByShop, $activeTrayTypes, $trayTypesById, $verifiedShopIds) {
            $shopMap = $mergedByShop[$shop->id] ?? [];

            $totalSent = 0;
            $totalReturned = 0;
            $totalAdjustments = 0;
            $totalHolding = 0;
            $hasDiscrepancy = false;
            $breakdown = [];

            foreach ($activeTrayTypes as $type) {
                $stats = $shopMap[$type->id] ?? ['sent' => 0, 'returned' => 0, 'adjustments' => 0];
                $holding = $stats['sent'] - $stats['returned'] + $stats['adjustments'];

                $totalSent += $stats['sent'];
                $totalReturned += $stats['returned'];
                $totalAdjustments += $stats['adjustments'];
                $totalHolding += $holding;

                if ($holding < 0) {
                    $hasDiscrepancy = true;
                }

                $breakdown[] = [
                    'tray_type_id' => $type->id,
                    'name' => $type->name,
                    'is_active' => true,
                    'sent' => $stats['sent'],
                    'returned' => $stats['returned'],
                    'adjustments' => $stats['adjustments'],
                    'holding' => $holding,
                ];
            }

            foreach ($shopMap as $typeId => $stats) {
                $type = $trayTypesById->get((int) $typeId);
                if (! $type || $type->is_active) {
                    continue;
                }
                $holding = $stats['sent'] - $stats['returned'] + $stats['adjustments'];

                $totalSent += $stats['sent'];
                $totalReturned += $stats['returned'];
                $totalAdjustments += $stats['adjustments'];
                $totalHolding += $holding;

                if ($holding !== 0) {
                    if ($holding < 0) {
                        $hasDiscrepancy = true;
                    }
                    $breakdown[] = [
                        'tray_type_id' => $type->id,
                        'name' => $type->name,
                        'is_active' => false,
                        'sent' => $stats['sent'],
                        'returned' => $stats['returned'],
                        'adjustments' => $stats['adjustments'],
                        'holding' => $holding,
                    ];
                }
            }

            if ($shop->status !== 'active' && $totalHolding === 0 && ! $hasDiscrepancy) {
                return null;
            }

            $latestInfo = $latestByShop[$shop->id] ?? ['date' => null, 'items' => []];

            return [
                'shop_id' => $shop->id,
                'shop_name' => $shop->name,
                'shop_status' => $shop->status,
                'total_sent' => $totalSent,
                'total_returned' => $totalReturned,
                'total_adjustments' => $totalAdjustments,
                'total_holding' => $totalHolding,
                'has_discrepancy' => $hasDiscrepancy || $totalHolding < 0,
                'is_verified' => isset($verifiedShopIds[$shop->id]),
                'last_movement_date' => $latestInfo['date'],
                'last_movement_items' => array_map(function ($item) use ($trayTypesById) {
                    $type = $trayTypesById->get((int) $item['tray_type_id']);

                    return [
                        'tray_type_id' => (int) $item['tray_type_id'],
                        'tray_name' => $type?->name ?? 'Tray #'.$item['tray_type_id'],
                        'sent_qty' => (int) $item['sent_qty'],
                        'returned_qty' => (int) $item['returned_qty'],
                        'adjustment_qty' => (int) $item['adjustment_qty'],
                    ];
                }, $latestInfo['items']),
                'breakdown' => $breakdown,
                'history_url' => route('admin.cashbook.assets.trays.shop-history', $shop->id),
                'pdf_url' => route('admin.cashbook.assets.trays.shop-pdf', $shop->id),
                'receive_url' => route('admin.cashbook.assets.trays.shop-receive', $shop->id),
                'adjust_url' => route('admin.cashbook.assets.trays.shop-adjust', $shop->id),
            ];
        })->filter()->sortByDesc('total_holding')->values();

        $totalSentAll = (int) $traysData->sum('sent_total');
        $totalReturnedAll = (int) $traysData->sum('returned_total');
        $totalAdjustmentsAll = (int) $traysData->sum('adjustments_total');
        $totalWithShopsAll = $totalSentAll - $totalReturnedAll + $totalAdjustmentsAll;
        $shopsHoldingCount = $shopCards->filter(fn ($c) => $c['total_holding'] !== 0)->count();

        return [
            'trays' => $traysData,
            'trayTypesFilter' => $trayTypes->map(fn (TrayType $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'is_active' => (bool) $t->is_active,
            ])->values(),
            'shopCards' => $shopCards,
            'totalOwned' => (int) $traysData->sum('total_owned'),
            'totalWithShops' => $totalWithShopsAll,
            'totalSent' => $totalSentAll,
            'totalReturned' => $totalReturnedAll,
            'totalAdjustments' => $totalAdjustmentsAll,
            'shopsHoldingCount' => $shopsHoldingCount,
            'hasConfiguredOwned' => $traysData->contains(fn ($t) => $t['total_owned'] > 0),
        ];
    }

    /**
     * Authoritative single-shop card payload.
     */
    public function getShopCard(int $shopId): ?array
    {
        return $this->getDashboardData($shopId)['shopCards']->first();
    }

    /**
     * Authoritative balance for one (shop_id, tray_type_id), optionally excluding
     * a specific date's tray_movements.returned_qty (for API daily-overwrite validation).
     */
    public function getShopTrayBalance(int $shopId, int $trayTypeId, ?string $excludeMovementReturnDate = null): array
    {
        $sent = (int) TrayMovement::query()
            ->where('shop_id', $shopId)
            ->where('tray_type_id', $trayTypeId)
            ->sum('sent_qty');

        $movementReturnedQuery = TrayMovement::query()
            ->where('shop_id', $shopId)
            ->where('tray_type_id', $trayTypeId);

        if ($excludeMovementReturnDate !== null) {
            $movementReturnedQuery->where('date', '!=', $excludeMovementReturnDate);
        }

        $movementReturned = (int) $movementReturnedQuery->sum('returned_qty');

        $ledgerTotals = TrayLedgerEntry::query()
            ->where('shop_id', $shopId)
            ->where('tray_type_id', $trayTypeId)
            ->selectRaw('COALESCE(SUM(returned_qty), 0) as ret, COALESCE(SUM(adjustment_qty), 0) as adj')
            ->first();

        $ledgerReturned = (int) ($ledgerTotals?->ret ?? 0);
        $adjustments = (int) ($ledgerTotals?->adj ?? 0);
        $returned = $movementReturned + $ledgerReturned;
        $holding = $sent - $returned + $adjustments;

        return [
            'sent' => $sent,
            'returned' => $returned,
            'adjustments' => $adjustments,
            'holding' => $holding,
        ];
    }

    /**
     * Grouped tray-type totals for API TrayTypeController (eliminates N+1).
     */
    public function getTrayTypeSummaries(?bool $onlyActive = null): Collection
    {
        $types = TrayType::query()
            ->when($onlyActive !== null, fn ($q) => $q->where('is_active', $onlyActive))
            ->orderBy('id')
            ->get();

        $movementSums = TrayMovement::query()
            ->select('tray_type_id', DB::raw('SUM(sent_qty) as sent'), DB::raw('SUM(returned_qty) as returned'))
            ->groupBy('tray_type_id')
            ->get()
            ->keyBy('tray_type_id');

        $ledgerSums = TrayLedgerEntry::query()
            ->select('tray_type_id', DB::raw('SUM(returned_qty) as returned'), DB::raw('SUM(adjustment_qty) as adjustments'))
            ->groupBy('tray_type_id')
            ->get()
            ->keyBy('tray_type_id');

        return $types->map(function (TrayType $type) use ($movementSums, $ledgerSums) {
            $m = $movementSums->get($type->id);
            $l = $ledgerSums->get($type->id);

            $sent = (int) ($m?->sent ?? 0);
            $returned = (int) ($m?->returned ?? 0) + (int) ($l?->returned ?? 0);
            $adjustments = (int) ($l?->adjustments ?? 0);
            $withShops = $sent - $returned + $adjustments;

            return [
                'id' => $type->id,
                'name' => $type->name,
                'total_owned' => (int) $type->total_owned,
                'with_shops' => $withShops,
                'in_warehouse' => (int) $type->total_owned - $withShops,
                'is_active' => (bool) $type->is_active,
            ];
        });
    }

    /**
     * Combined chronological shop history (Loadout OUT, API Return, Admin Return, Adjustment, Reversal).
     */
    public function getCombinedShopHistory(Shop $shop, int $page = 1, int $perPage = 30): array
    {
        $movements = TrayMovement::query()
            ->with('trayType:id,name,is_active')
            ->where('shop_id', $shop->id)
            ->where(function ($q) {
                $q->where('sent_qty', '>', 0)->orWhere('returned_qty', '>', 0);
            })
            ->get(['id', 'shop_id', 'date', 'tray_type_id', 'sent_qty', 'returned_qty', 'created_at']);

        $ledgerEntries = TrayLedgerEntry::query()
            ->with(['trayType:id,name,is_active', 'creator:id,name', 'reversal:id,reversed_entry_id'])
            ->where('shop_id', $shop->id)
            ->get();

        $events = collect();

        foreach ($movements as $m) {
            $dateStr = $m->date ? $m->date->format('Y-m-d') : '';
            $out = (int) $m->sent_qty;
            $ret = (int) $m->returned_qty;

            $sourceLabel = match (true) {
                $out > 0 && $ret > 0 => 'Loadout + API Return',
                $out > 0 => 'Loadout OUT',
                default => 'API Return',
            };

            $events->push([
                'uid' => 'm-'.$m->id,
                'ledger_id' => null,
                'date' => $dateStr,
                'sort_ts' => $m->created_at?->timestamp ?? 0,
                'sort_sub' => 0,
                'tray_type_id' => $m->tray_type_id,
                'tray_name' => $m->trayType?->name ?? 'Tray #'.$m->tray_type_id,
                'is_active' => (bool) ($m->trayType?->is_active ?? true),
                'entry_type' => 'movement',
                'source_label' => $sourceLabel,
                'out' => $out,
                'returned' => $ret,
                'adjustment' => 0,
                'delta' => $out - $ret,
                'responsible_user' => null,
                'remarks' => null,
                'can_reverse' => false,
                'is_reversed' => false,
            ]);
        }

        foreach ($ledgerEntries as $e) {
            $dateStr = $e->effective_date ? $e->effective_date->format('Y-m-d') : '';
            $ret = (int) $e->returned_qty;
            $adj = (int) $e->adjustment_qty;

            $sourceLabel = match ($e->entry_type) {
                TrayLedgerEntry::TYPE_ADMIN_RETURN => 'Admin Receive',
                TrayLedgerEntry::TYPE_BALANCE_ADJUSTMENT => 'Balance Adjustment',
                TrayLedgerEntry::TYPE_REVERSAL => 'Reversal',
                default => 'Ledger Entry',
            };

            $events->push([
                'uid' => 'l-'.$e->id,
                'ledger_id' => $e->id,
                'date' => $dateStr,
                'sort_ts' => $e->created_at?->timestamp ?? 0,
                'sort_sub' => $e->id,
                'tray_type_id' => $e->tray_type_id,
                'tray_name' => $e->trayType?->name ?? 'Tray #'.$e->tray_type_id,
                'is_active' => (bool) ($e->trayType?->is_active ?? true),
                'entry_type' => $e->entry_type,
                'source_label' => $sourceLabel,
                'out' => 0,
                'returned' => $ret,
                'adjustment' => $adj,
                'delta' => -$ret + $adj,
                'responsible_user' => $e->creator?->name,
                'remarks' => $e->reason,
                'can_reverse' => $e->entry_type !== TrayLedgerEntry::TYPE_REVERSAL && $e->reversal === null,
                'is_reversed' => $e->reversal !== null,
                'reverse_url' => route('admin.cashbook.assets.trays.ledger-reverse', $e->id),
            ]);
        }

        $sorted = $events->sort(function ($a, $b) {
            return [$a['date'], $a['sort_ts'], $a['sort_sub'], $a['tray_type_id']]
                <=> [$b['date'], $b['sort_ts'], $b['sort_sub'], $b['tray_type_id']];
        })->values();

        $running = 0;
        $withRunning = $sorted->map(function ($ev) use (&$running) {
            $running += $ev['delta'];
            $ev['running_holding'] = $running;

            return $ev;
        });

        $total = $withRunning->count();
        $offset = ($page - 1) * $perPage;
        $slice = $withRunning->slice($offset, $perPage)->values();

        return [
            'shop' => [
                'id' => $shop->id,
                'name' => $shop->name,
                'status' => $shop->status,
            ],
            'items' => $slice,
            'final_running_holding' => $running,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => ($offset + $slice->count()) < $total,
            ],
        ];
    }

    /**
     * Latest actual non-zero movement date & breakdown across tray_movements + tray_ledger_entries.
     */
    private function getLatestMovementsByShop(?int $onlyShopId = null): array
    {
        $movDates = DB::table('tray_movements')
            ->when($onlyShopId !== null, fn ($q) => $q->where('shop_id', $onlyShopId))
            ->where(fn ($q) => $q->where('sent_qty', '>', 0)->orWhere('returned_qty', '>', 0))
            ->select('shop_id', DB::raw('MAX(date) as max_date'))
            ->groupBy('shop_id')
            ->pluck('max_date', 'shop_id');

        $ledgerDates = DB::table('tray_ledger_entries')
            ->when($onlyShopId !== null, fn ($q) => $q->where('shop_id', $onlyShopId))
            ->where(fn ($q) => $q->where('returned_qty', '!=', 0)->orWhere('adjustment_qty', '!=', 0))
            ->select('shop_id', DB::raw('MAX(effective_date) as max_date'))
            ->groupBy('shop_id')
            ->pluck('max_date', 'shop_id');

        $maxDates = [];
        foreach ($movDates as $sid => $d) {
            $maxDates[(int) $sid] = (string) $d;
        }
        foreach ($ledgerDates as $sid => $d) {
            $sid = (int) $sid;
            $dStr = (string) $d;
            if (! isset($maxDates[$sid]) || $dStr > $maxDates[$sid]) {
                $maxDates[$sid] = $dStr;
            }
        }

        if (empty($maxDates)) {
            return [];
        }

        $movRows = DB::table('tray_movements')
            ->whereIn('shop_id', array_keys($maxDates))
            ->where(fn ($q) => $q->where('sent_qty', '>', 0)->orWhere('returned_qty', '>', 0))
            ->whereIn('date', array_values(array_unique($maxDates)))
            ->get(['shop_id', 'date', 'tray_type_id', 'sent_qty', 'returned_qty']);

        $ledgerRows = DB::table('tray_ledger_entries')
            ->whereIn('shop_id', array_keys($maxDates))
            ->where(fn ($q) => $q->where('returned_qty', '!=', 0)->orWhere('adjustment_qty', '!=', 0))
            ->whereIn('effective_date', array_values(array_unique($maxDates)))
            ->get(['shop_id', 'effective_date', 'tray_type_id', 'returned_qty', 'adjustment_qty']);

        $result = [];
        foreach ($maxDates as $sid => $date) {
            $result[$sid] = ['date' => $date, 'items' => []];
        }

        foreach ($movRows as $r) {
            $sid = (int) $r->shop_id;
            if (($maxDates[$sid] ?? null) !== (string) $r->date) {
                continue;
            }
            $tid = (int) $r->tray_type_id;
            if (! isset($result[$sid]['items'][$tid])) {
                $result[$sid]['items'][$tid] = ['tray_type_id' => $tid, 'sent_qty' => 0, 'returned_qty' => 0, 'adjustment_qty' => 0];
            }
            $result[$sid]['items'][$tid]['sent_qty'] += (int) $r->sent_qty;
            $result[$sid]['items'][$tid]['returned_qty'] += (int) $r->returned_qty;
        }

        foreach ($ledgerRows as $r) {
            $sid = (int) $r->shop_id;
            if (($maxDates[$sid] ?? null) !== (string) $r->effective_date) {
                continue;
            }
            $tid = (int) $r->tray_type_id;
            if (! isset($result[$sid]['items'][$tid])) {
                $result[$sid]['items'][$tid] = ['tray_type_id' => $tid, 'sent_qty' => 0, 'returned_qty' => 0, 'adjustment_qty' => 0];
            }
            $result[$sid]['items'][$tid]['returned_qty'] += (int) $r->returned_qty;
            $result[$sid]['items'][$tid]['adjustment_qty'] += (int) $r->adjustment_qty;
        }

        foreach ($result as $sid => $info) {
            ksort($result[$sid]['items']);
            $result[$sid]['items'] = array_values($result[$sid]['items']);
        }

        return $result;
    }
}
