<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Inventory;

use App\Enums\Inventory\ProductGrade;
use App\Http\Controllers\Controller;
use App\Models\DailyInventoryCloseLine;
use App\Repositories\Inventory\StockMovementRepository;
use App\Services\Inventory\LegacyStockMutationGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class DailyInventoryCloseController extends Controller
{
    public function __construct(
        private readonly StockMovementRepository $stockMovements,
    ) {}

    public function index(Request $request): View
    {
        $date = $request->filled('date')
            ? Carbon::parse((string) $request->input('date'))->toDateString()
            : today()->toDateString();
        $stockRows = $this->stockRows($date);
        $closedLines = DailyInventoryCloseLine::query()
            ->whereDate('business_date', $date)
            ->get()
            ->keyBy(fn (DailyInventoryCloseLine $line): string => $this->lineKey((int) $line->product_id, (string) $line->grade));

        return view('inventory.daily-close.index', compact('date', 'stockRows', 'closedLines'));
    }

    public function store(Request $request): RedirectResponse
    {
        LegacyStockMutationGuard::reject();
    }

    private function stockRows(string $date)
    {
        return $this->stockMovements
            ->currentStockByProductAndGrade($date)
            ->sortBy([
                fn ($row): int => (float) $row->current_stock < 0 ? 0 : 1,
                fn ($row): string => (string) $row->product_name,
            ])
            ->values();
    }

    private function lineKey(int $productId, string $grade): string
    {
        $normalized = ProductGrade::tryResolve($grade)?->value ?? $grade;

        return $productId.'|'.$normalized;
    }
}
