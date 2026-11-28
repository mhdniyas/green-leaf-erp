<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Admin\Cashbook;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\TrayLedgerEntry;
use App\Models\TrayMovement;
use App\Models\TrayType;
use App\Services\Tray\TrayBalanceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminTrayAssetController extends Controller
{
    public function __construct(private readonly TrayBalanceService $balanceService) {}

    /**
     * Display the Admin Cashbook -> Assets -> Trays shop-wise holding dashboard.
     */
    public function index(Request $request): View
    {
        return view('admin.cashbook.assets.trays.index', $this->balanceService->getDashboardData());
    }

    /**
     * Progressive-loaded chronological movement history for a single shop.
     */
    public function shopHistory(Request $request, Shop $shop): JsonResponse
    {
        $perPage = min(100, max(10, (int) $request->input('per_page', 30)));
        $page = max(1, (int) $request->input('page', 1));

        return response()->json($this->balanceService->getCombinedShopHistory($shop, $page, $perPage));
    }

    /**
     * Record physical trays received from a shop (supports multiple returns on the same day).
     */
    public function receiveTrays(Request $request, Shop $shop): JsonResponse
    {
        $validated = $request->validate([
            'return_date' => 'required|date_format:Y-m-d',
            'idempotency_key' => 'nullable|string|max:100',
            'remarks' => 'nullable|string|max:500',
            'trays' => 'required|array|min:1',
            'trays.*.tray_type_id' => 'required|integer|exists:tray_types,id',
            'trays.*.quantity' => 'required|integer|min:0',
        ]);

        $nonZeroItems = collect($validated['trays'])
            ->filter(fn ($item) => (int) $item['quantity'] > 0)
            ->values();

        if ($nonZeroItems->isEmpty()) {
            throw ValidationException::withMessages([
                'trays' => ['Enter at least one tray quantity greater than zero.'],
            ]);
        }

        $idempotencyKey = ! empty($validated['idempotency_key'])
            ? trim((string) $validated['idempotency_key'])
            : null;
        $returnDate = $validated['return_date'];
        $remarks = isset($validated['remarks']) && trim((string) $validated['remarks']) !== ''
            ? trim((string) $validated['remarks'])
            : null;
        $userId = $request->user()?->id;

        $duplicate = DB::transaction(function () use ($shop, $nonZeroItems, $idempotencyKey, $returnDate, $remarks, $userId) {
            // Serialize concurrent returns/adjustments for this shop
            Shop::query()->whereKey($shop->id)->lockForUpdate()->first();

            if ($idempotencyKey !== null) {
                $existing = TrayLedgerEntry::query()
                    ->where('idempotency_key', 'like', "{$idempotencyKey}:%")
                    ->get();

                if ($existing->isNotEmpty()) {
                    $existingMap = $existing->pluck('returned_qty', 'tray_type_id')->map(fn ($v) => (int) $v)->all();
                    $incomingMap = $nonZeroItems->pluck('quantity', 'tray_type_id')->map(fn ($v) => (int) $v)->all();
                    ksort($existingMap);
                    ksort($incomingMap);

                    $sameShop = (int) $existing->first()->shop_id === $shop->id;
                    $sameDate = $existing->first()->effective_date?->format('Y-m-d') === $returnDate;

                    if (! $sameShop || ! $sameDate || $existingMap !== $incomingMap) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => ['Idempotency key already used with a different payload.'],
                        ]);
                    }

                    return true;
                }
            }

            foreach ($nonZeroItems as $index => $item) {
                $typeId = (int) $item['tray_type_id'];
                $qty = (int) $item['quantity'];

                $bal = $this->balanceService->getShopTrayBalance($shop->id, $typeId);
                $available = $bal['holding'];

                if ($qty > $available) {
                    $typeName = TrayType::query()->whereKey($typeId)->value('name') ?? "Tray #{$typeId}";
                    throw ValidationException::withMessages([
                        'trays' => ["Cannot return {$qty} of {$typeName}; current holding is {$available}."],
                    ]);
                }

                TrayLedgerEntry::create([
                    'shop_id' => $shop->id,
                    'tray_type_id' => $typeId,
                    'entry_type' => TrayLedgerEntry::TYPE_ADMIN_RETURN,
                    'effective_date' => $returnDate,
                    'returned_qty' => $qty,
                    'adjustment_qty' => 0,
                    'previous_balance' => $available,
                    'new_balance' => $available - $qty,
                    'reason' => $remarks,
                    'idempotency_key' => $idempotencyKey !== null ? "{$idempotencyKey}:{$typeId}:{$index}" : null,
                    'created_by' => $userId,
                ]);
            }

            return false;
        });

        $dashboard = $this->balanceService->getDashboardData();

        return response()->json([
            'success' => true,
            'duplicate' => $duplicate,
            'message' => $duplicate
                ? 'Return already recorded (duplicate submission prevented).'
                : "Received trays recorded for {$shop->name}.",
            'shop_card' => $dashboard['shopCards']->firstWhere('shop_id', $shop->id),
            'summary' => [
                'totalOwned' => $dashboard['totalOwned'],
                'totalWithShops' => $dashboard['totalWithShops'],
                'totalSent' => $dashboard['totalSent'],
                'totalReturned' => $dashboard['totalReturned'],
                'totalAdjustments' => $dashboard['totalAdjustments'],
                'shopsHoldingCount' => $dashboard['shopsHoldingCount'],
                'trays' => $dashboard['trays'],
            ],
        ]);
    }

    /**
     * Record an audited physical balance correction for a shop.
     */
    public function adjustBalance(Request $request, Shop $shop): JsonResponse
    {
        $validated = $request->validate([
            'effective_date' => 'required|date_format:Y-m-d',
            'reason' => 'required|string|min:3|max:500',
            'confirm' => 'required|accepted',
            'idempotency_key' => 'nullable|string|max:100',
            'trays' => 'required|array|min:1',
            'trays.*.tray_type_id' => 'required|integer|exists:tray_types,id',
            'trays.*.actual_holding' => 'required|integer',
        ]);

        $idempotencyKey = ! empty($validated['idempotency_key'])
            ? trim((string) $validated['idempotency_key'])
            : null;
        $effectiveDate = $validated['effective_date'];
        $reason = trim((string) $validated['reason']);
        $userId = $request->user()?->id;

        $result = DB::transaction(function () use ($shop, $validated, $idempotencyKey, $effectiveDate, $reason, $userId) {
            Shop::query()->whereKey($shop->id)->lockForUpdate()->first();

            if ($idempotencyKey !== null) {
                $existing = TrayLedgerEntry::query()
                    ->where('idempotency_key', 'like', "{$idempotencyKey}:%")
                    ->get();

                if ($existing->isNotEmpty()) {
                    $existingMap = $existing->pluck('new_balance', 'tray_type_id')->map(fn ($v) => (int) $v)->all();
                    $incomingMap = collect($validated['trays'])
                        ->filter(fn ($t) => isset($existingMap[(int) $t['tray_type_id']]))
                        ->pluck('actual_holding', 'tray_type_id')
                        ->map(fn ($v) => (int) $v)
                        ->all();
                    ksort($existingMap);
                    ksort($incomingMap);

                    $sameShop = (int) $existing->first()->shop_id === $shop->id;
                    $sameDate = $existing->first()->effective_date?->format('Y-m-d') === $effectiveDate;

                    if (! $sameShop || ! $sameDate || $existingMap !== $incomingMap) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => ['Idempotency key already used with a different payload.'],
                        ]);
                    }

                    return ['duplicate' => true, 'changed' => 0];
                }
            }

            $changed = 0;
            foreach ($validated['trays'] as $index => $item) {
                $typeId = (int) $item['tray_type_id'];
                $actual = (int) $item['actual_holding'];

                $bal = $this->balanceService->getShopTrayBalance($shop->id, $typeId);
                $previous = $bal['holding'];
                $delta = $actual - $previous;

                if ($delta === 0) {
                    continue;
                }

                TrayLedgerEntry::create([
                    'shop_id' => $shop->id,
                    'tray_type_id' => $typeId,
                    'entry_type' => TrayLedgerEntry::TYPE_BALANCE_ADJUSTMENT,
                    'effective_date' => $effectiveDate,
                    'returned_qty' => 0,
                    'adjustment_qty' => $delta,
                    'previous_balance' => $previous,
                    'new_balance' => $actual,
                    'reason' => $reason,
                    'idempotency_key' => $idempotencyKey !== null ? "{$idempotencyKey}:{$typeId}:{$index}" : null,
                    'created_by' => $userId,
                ]);
                $changed++;
            }

            if ($changed === 0) {
                throw ValidationException::withMessages([
                    'trays' => ['No balance changes detected between recorded and actual holdings.'],
                ]);
            }

            return ['duplicate' => false, 'changed' => $changed];
        });

        $dashboard = $this->balanceService->getDashboardData();

        return response()->json([
            'success' => true,
            'duplicate' => $result['duplicate'],
            'message' => $result['duplicate']
                ? 'Adjustment already recorded (duplicate submission prevented).'
                : "Balance adjustment saved for {$shop->name}.",
            'shop_card' => $dashboard['shopCards']->firstWhere('shop_id', $shop->id),
            'summary' => [
                'totalOwned' => $dashboard['totalOwned'],
                'totalWithShops' => $dashboard['totalWithShops'],
                'totalSent' => $dashboard['totalSent'],
                'totalReturned' => $dashboard['totalReturned'],
                'totalAdjustments' => $dashboard['totalAdjustments'],
                'shopsHoldingCount' => $dashboard['shopsHoldingCount'],
                'trays' => $dashboard['trays'],
            ],
        ]);
    }

    /**
     * Reverse an incorrect admin return or balance adjustment entry.
     */
    public function reverseLedgerEntry(Request $request, TrayLedgerEntry $entry): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        $reason = trim((string) $validated['reason']);
        $userId = $request->user()?->id;

        DB::transaction(function () use ($entry, $reason, $userId) {
            Shop::query()->whereKey($entry->shop_id)->lockForUpdate()->first();
            $fresh = TrayLedgerEntry::query()->with('reversal')->lockForUpdate()->findOrFail($entry->id);

            if ($fresh->entry_type === TrayLedgerEntry::TYPE_REVERSAL) {
                throw ValidationException::withMessages([
                    'entry' => ['A reversal entry cannot be reversed.'],
                ]);
            }

            if ($fresh->reversal !== null) {
                throw ValidationException::withMessages([
                    'entry' => ['This entry has already been reversed.'],
                ]);
            }

            $bal = $this->balanceService->getShopTrayBalance($fresh->shop_id, $fresh->tray_type_id);
            $previous = $bal['holding'];
            $negReturned = -$fresh->returned_qty;
            $negAdjustment = -$fresh->adjustment_qty;
            $newBalance = $previous - $negReturned + $negAdjustment;

            TrayLedgerEntry::create([
                'shop_id' => $fresh->shop_id,
                'tray_type_id' => $fresh->tray_type_id,
                'entry_type' => TrayLedgerEntry::TYPE_REVERSAL,
                'effective_date' => now()->format('Y-m-d'),
                'returned_qty' => $negReturned,
                'adjustment_qty' => $negAdjustment,
                'previous_balance' => $previous,
                'new_balance' => $newBalance,
                'reason' => $reason,
                'reversed_entry_id' => $fresh->id,
                'created_by' => $userId,
            ]);
        });

        $dashboard = $this->balanceService->getDashboardData();

        return response()->json([
            'success' => true,
            'message' => 'Entry reversed successfully.',
            'shop_card' => $dashboard['shopCards']->firstWhere('shop_id', $entry->shop_id),
            'summary' => [
                'totalOwned' => $dashboard['totalOwned'],
                'totalWithShops' => $dashboard['totalWithShops'],
                'totalSent' => $dashboard['totalSent'],
                'totalReturned' => $dashboard['totalReturned'],
                'totalAdjustments' => $dashboard['totalAdjustments'],
                'shopsHoldingCount' => $dashboard['shopsHoldingCount'],
                'trays' => $dashboard['trays'],
            ],
        ]);
    }

    /**
     * Download individual shop tray holding bill-style PDF.
     */
    public function shopPdf(Shop $shop): Response
    {
        $card = $this->balanceService->getShopCard($shop->id);
        $date = now()->format('Y-m-d');
        $slug = Str::slug($shop->name) ?: 'shop-'.$shop->id;

        return Pdf::loadView('admin.cashbook.assets.trays.pdf.shop_holding', [
            'shop' => $shop,
            'card' => $card,
            'generatedAt' => now()->format('d M Y, h:i A'),
        ])->setPaper('a4', 'portrait')->download("tray-holding-{$slug}-{$date}.pdf");
    }

    /**
     * Download complete tray holding report PDF respecting active dashboard filters.
     */
    public function completePdf(Request $request): Response
    {
        $dashboard = $this->balanceService->getDashboardData();
        $search = trim((string) $request->input('search', ''));
        $trayTypeId = $request->filled('tray_type_id') ? (int) $request->input('tray_type_id') : null;
        $scope = (string) $request->input('scope', 'holding');
        $sortBy = (string) $request->input('sort', 'holding_desc');

        $shops = $dashboard['shopCards']->filter(function (array $card) use ($search, $trayTypeId, $scope) {
            if ($search !== '' && ! str_contains(mb_strtolower($card['shop_name']), mb_strtolower($search))) {
                return false;
            }
            if ($scope === 'holding' && $card['total_holding'] === 0 && ! $card['has_discrepancy']) {
                return false;
            }
            if ($trayTypeId !== null) {
                $match = collect($card['breakdown'])->firstWhere('tray_type_id', $trayTypeId);
                if (! $match || $match['holding'] === 0) {
                    return false;
                }
            }

            return true;
        });

        $shops = match ($sortBy) {
            'name_asc' => $shops->sortBy('shop_name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'last_movement_desc' => $shops->sortByDesc(fn ($c) => $c['last_movement_date'] ?? '')->values(),
            default => $shops->sortByDesc('total_holding')->values(),
        };

        $date = now()->format('Y-m-d');

        return Pdf::loadView('admin.cashbook.assets.trays.pdf.complete_holding', [
            'dashboard' => $dashboard,
            'filteredShops' => $shops,
            'filters' => [
                'search' => $search,
                'tray_type_id' => $trayTypeId,
                'scope' => $scope,
                'sort' => $sortBy,
            ],
            'generatedAt' => now()->format('d M Y, h:i A'),
        ])->setPaper('a4', 'portrait')->download("tray-holding-complete-{$date}.pdf");
    }

    /**
     * Store a newly created tray type from the Admin page.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'total_owned' => 'required|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        TrayType::create([
            'name' => trim($validated['name']),
            'total_owned' => (int) $validated['total_owned'],
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()->route('admin.cashbook.assets.trays.index')
            ->with('success', "Tray type '{$validated['name']}' created successfully.");
    }

    /**
     * Display detailed tray type statistics and per-shop balance.
     */
    public function show(TrayType $trayType): View
    {
        $movements = TrayMovement::query()
            ->where('tray_type_id', $trayType->id)
            ->with('shop')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate(50);

        // Calculate authoritative per-shop balances for this tray type (movements + ledger entries)
        $dashboard = $this->balanceService->getDashboardData();
        $shopBalances = $dashboard['shopCards']
            ->map(function (array $card) use ($trayType) {
                $row = collect($card['breakdown'])->firstWhere('tray_type_id', $trayType->id);
                if (! $row || ($row['sent'] === 0 && $row['returned'] === 0 && $row['adjustments'] === 0)) {
                    return null;
                }

                return [
                    'shop_id' => $card['shop_id'],
                    'shop_name' => $card['shop_name'],
                    'sent' => $row['sent'],
                    'returned' => $row['returned'],
                    'adjustments' => $row['adjustments'],
                    'held' => $row['holding'],
                ];
            })
            ->filter()
            ->sortByDesc('held')
            ->values();

        $typeSummary = collect($dashboard['trays'])->firstWhere('id', $trayType->id);
        $totalSent = (int) ($typeSummary['sent_total'] ?? 0);
        $totalReturned = (int) ($typeSummary['returned_total'] ?? 0);
        $withShops = (int) ($typeSummary['with_shops'] ?? 0);
        $inWarehouse = (int) $trayType->total_owned - $withShops;

        return view('admin.cashbook.assets.trays.show', [
            'trayType' => $trayType,
            'totalOwned' => (int) $trayType->total_owned,
            'withShops' => $withShops,
            'inWarehouse' => $inWarehouse,
            'totalSent' => $totalSent,
            'totalReturned' => $totalReturned,
            'shopBalances' => $shopBalances,
            'movements' => $movements,
        ]);
    }

    /**
     * Show the form for editing a tray type.
     */
    public function edit(TrayType $trayType): View
    {
        return view('admin.cashbook.assets.trays.edit', [
            'trayType' => $trayType,
        ]);
    }

    /**
     * Update the specified tray type.
     */
    public function update(Request $request, TrayType $trayType): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'total_owned' => 'required|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $trayType->update([
            'name' => trim($validated['name']),
            'total_owned' => (int) $validated['total_owned'],
            'is_active' => $request->boolean('is_active'),
        ]);

        return redirect()->route('admin.cashbook.assets.trays.index')
            ->with('success', "Tray type '{$trayType->name}' updated successfully.");
    }

    /**
     * Show form for editing shop daily tray sent/returned quantities for a specific date.
     */
    public function editShopDate(Shop $shop, string $date): View
    {
        $trayTypes = TrayType::query()->where('is_active', true)->orderBy('id')->get();

        $existingMovements = TrayMovement::query()
            ->where('shop_id', $shop->id)
            ->where('date', $date)
            ->get()
            ->keyBy('tray_type_id');

        $rows = $trayTypes->map(function (TrayType $type) use ($existingMovements) {
            $m = $existingMovements->get($type->id);
            $sent = (int) ($m ? $m->sent_qty : 0);
            $returned = (int) ($m ? $m->returned_qty : 0);
            $net = $sent - $returned;

            return [
                'tray_type_id' => $type->id,
                'tray_name' => $type->name,
                'sent' => $sent,
                'returned' => $returned,
                'net' => $net,
            ];
        });

        return view('admin.cashbook.assets.trays.shop-date-edit', [
            'shop' => $shop,
            'date' => $date,
            'rows' => $rows,
            'totalHeld' => $rows->sum('net'),
        ]);
    }

    /**
     * Update shop daily tray sent/returned quantities for a specific date.
     */
    public function updateShopDate(Request $request, Shop $shop, string $date): RedirectResponse
    {
        $validated = $request->validate([
            'trays' => 'required|array',
            'trays.*.tray_type_id' => 'required|integer|exists:tray_types,id',
            'trays.*.sent_qty' => 'required|integer|min:0',
            'trays.*.returned_qty' => 'required|integer|min:0',
        ]);

        $userId = $request->user()?->id;

        DB::transaction(function () use ($shop, $date, $validated, $userId) {
            Shop::query()->whereKey($shop->id)->lockForUpdate()->first();

            foreach ($validated['trays'] as $item) {
                $typeId = (int) $item['tray_type_id'];
                $sent = (int) $item['sent_qty'];
                $returned = (int) $item['returned_qty'];

                $existing = TrayMovement::query()
                    ->where('shop_id', $shop->id)
                    ->where('date', $date)
                    ->where('tray_type_id', $typeId)
                    ->first();

                $oldSent = (int) ($existing?->sent_qty ?? 0);
                $oldReturned = (int) ($existing?->returned_qty ?? 0);

                if ($existing && $oldSent === $sent && $oldReturned === $returned) {
                    continue;
                }

                $beforeBal = $this->balanceService->getShopTrayBalance($shop->id, $typeId);
                $projectedHolding = $beforeBal['holding'] - ($oldSent - $oldReturned) + ($sent - $returned);

                if ($projectedHolding < 0) {
                    $typeName = TrayType::query()->whereKey($typeId)->value('name') ?? "Tray #{$typeId}";
                    throw ValidationException::withMessages([
                        'trays' => ["Invalid daily edit for {$typeName}: resulting holding ({$projectedHolding}) cannot be negative."],
                    ]);
                }

                TrayMovement::updateOrCreate(
                    [
                        'shop_id' => $shop->id,
                        'date' => $date,
                        'tray_type_id' => $typeId,
                    ],
                    [
                        'sent_qty' => $sent,
                        'returned_qty' => $returned,
                    ]
                );

                TrayLedgerEntry::create([
                    'shop_id' => $shop->id,
                    'tray_type_id' => $typeId,
                    'entry_type' => TrayLedgerEntry::TYPE_BALANCE_ADJUSTMENT,
                    'effective_date' => $date,
                    'returned_qty' => 0,
                    'adjustment_qty' => 0,
                    'previous_balance' => $beforeBal['holding'],
                    'new_balance' => $projectedHolding,
                    'reason' => "Legacy Edit Day ({$date}): sent {$oldSent}->{$sent}, returned {$oldReturned}->{$returned}",
                    'created_by' => $userId,
                ]);
            }
        });

        return redirect()->route('admin.cashbook.assets.trays.index')
            ->with('success', "Daily tray data for {$shop->name} on {$date} updated successfully.");
    }
}
