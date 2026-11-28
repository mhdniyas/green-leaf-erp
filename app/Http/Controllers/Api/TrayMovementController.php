<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\TrayMovement;
use App\Models\TrayType;
use App\Services\Tray\TrayBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrayMovementController extends Controller
{
    public function __construct(private readonly TrayBalanceService $balanceService) {}

    /**
     * Get daily tray table overview for selected date.
     * Table cells show NET = SENT - RETURNED.
     */
    public function index(Request $request): JsonResponse
    {
        $date = $request->input('date', now()->format('Y-m-d'));

        // Load active tray types
        $trayTypes = TrayType::query()->where('is_active', true)->orderBy('id')->get();

        // Also check if any inactive tray types have movements on this date
        $activeTypeIds = $trayTypes->pluck('id')->toArray();
        $dateTypeIds = TrayMovement::query()
            ->where('date', $date)
            ->where(function ($q) {
                $q->where('sent_qty', '>', 0)->orWhere('returned_qty', '>', 0);
            })
            ->pluck('tray_type_id')
            ->unique()
            ->toArray();

        $additionalTypeIds = array_diff($dateTypeIds, $activeTypeIds);
        if (! empty($additionalTypeIds)) {
            $extraTypes = TrayType::query()->whereIn('id', $additionalTypeIds)->get();
            $trayTypes = $trayTypes->concat($extraTypes)->sortBy('id')->values();
        }

        // Get shops list
        $shops = Shop::query()->where('status', 'active')->orderBy('name')->get();

        // Fetch movements for the date
        $movements = TrayMovement::query()
            ->where('date', $date)
            ->get()
            ->groupBy('shop_id');

        $shopsData = [];
        foreach ($shops as $shop) {
            $shopMovements = $movements->get($shop->id, collect());
            $traysMap = $shopMovements->keyBy('tray_type_id');

            $traysList = [];
            $totalNet = 0;

            foreach ($trayTypes as $type) {
                $movement = $traysMap->get($type->id);
                $sent = (int) ($movement ? $movement->sent_qty : 0);
                $returned = (int) ($movement ? $movement->returned_qty : 0);
                $net = $sent - $returned;

                $traysList[] = [
                    'tray_type_id' => $type->id,
                    'name' => $type->name,
                    'sent' => $sent,
                    'returned' => $returned,
                    'net' => $net,
                    'quantity' => $net, // backward-compatible & matches NET spec
                ];
                $totalNet += $net;
            }

            $shopsData[] = [
                'shop_id' => $shop->id,
                'shop_name' => $shop->name,
                'trays' => $traysList,
                'total' => $totalNet,
            ];
        }

        return response()->json([
            'date' => $date,
            'tray_types' => $trayTypes->map(fn ($type) => [
                'id' => $type->id,
                'name' => $type->name,
                'total_owned' => (int) $type->total_owned,
            ])->values(),
            'shops' => $shopsData,
        ]);
    }

    /**
     * Save/update sent tray loadout for a shop on a date.
     */
    public function saveLoadout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'shop_id' => 'required|integer|exists:shops,id',
            'date' => 'required|date_format:Y-m-d',
            'trays' => 'required|array',
            'trays.*.tray_type_id' => 'required|integer|exists:tray_types,id',
            'trays.*.quantity' => 'required|integer|min:0',
        ]);

        $shopId = (int) $validated['shop_id'];
        $date = $validated['date'];

        DB::transaction(function () use ($shopId, $date, $validated) {
            foreach ($validated['trays'] as $trayItem) {
                $typeId = (int) $trayItem['tray_type_id'];
                $qty = (int) $trayItem['quantity'];

                TrayMovement::updateOrCreate(
                    [
                        'shop_id' => $shopId,
                        'date' => $date,
                        'tray_type_id' => $typeId,
                    ],
                    [
                        'sent_qty' => $qty,
                    ]
                );
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Tray loadout saved successfully',
        ]);
    }

    /**
     * Save/update returned tray quantities for a shop on a date.
     * Validates that return quantity does not exceed current shop balance.
     */
    public function saveReturn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'shop_id' => 'required|integer|exists:shops,id',
            'date' => 'required|date_format:Y-m-d',
            'trays' => 'required|array',
            'trays.*.tray_type_id' => 'required|integer|exists:tray_types,id',
            'trays.*.quantity' => 'required|integer|min:0',
        ]);

        $shopId = (int) $validated['shop_id'];
        $date = $validated['date'];

        DB::transaction(function () use ($shopId, $date, $validated) {
            // Serialize concurrent API and Admin returns for this shop
            Shop::query()->whereKey($shopId)->lockForUpdate()->first();

            // Validate return rule for each tray type inside the lock
            foreach ($validated['trays'] as $trayItem) {
                $typeId = (int) $trayItem['tray_type_id'];
                $requestedReturnQty = (int) $trayItem['quantity'];

                if ($requestedReturnQty === 0) {
                    continue;
                }

                // Authoritative balance across tray_movements + tray_ledger_entries
                // excluding current date's tray_movements.returned_qty (daily overwrite semantics)
                $balanceInfo = $this->balanceService->getShopTrayBalance($shopId, $typeId, $date);
                $currentBalance = $balanceInfo['holding'];

                if ($requestedReturnQty > $currentBalance) {
                    throw ValidationException::withMessages([
                        'trays' => ['Return quantity is greater than current tray balance.'],
                    ]);
                }
            }

            foreach ($validated['trays'] as $trayItem) {
                $typeId = (int) $trayItem['tray_type_id'];
                $qty = (int) $trayItem['quantity'];

                TrayMovement::updateOrCreate(
                    [
                        'shop_id' => $shopId,
                        'date' => $date,
                        'tray_type_id' => $typeId,
                    ],
                    [
                        'returned_qty' => $qty,
                    ]
                );
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Tray return saved successfully',
        ]);
    }

    /**
     * Get current tray balance for a shop across all history.
     */
    public function balance(Request $request): JsonResponse
    {
        $request->validate([
            'shop_id' => 'required|integer|exists:shops,id',
        ]);

        $shopId = (int) $request->input('shop_id');
        $shop = Shop::findOrFail($shopId);
        $card = $this->balanceService->getShopCard($shopId);

        $traysResult = collect($card['breakdown'] ?? [])->map(fn ($b) => [
            'tray_type_id' => $b['tray_type_id'],
            'name' => $b['name'],
            'sent' => $b['sent'],
            'returned' => $b['returned'],
            'adjustments' => $b['adjustments'],
            'held' => $b['holding'],
            'balance' => $b['holding'],
        ])->values()->all();

        $totalBalance = (int) ($card['total_holding'] ?? 0);

        return response()->json([
            'shop_id' => $shop->id,
            'shop_name' => $shop->name,
            'trays' => $traysResult,
            'total_held' => $totalBalance,
            'total_balance' => $totalBalance,
        ]);
    }
}
