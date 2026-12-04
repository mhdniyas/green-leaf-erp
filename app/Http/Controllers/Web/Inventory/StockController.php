<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Inventory;

use App\Exports\Inventory\StockLevelsExport;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\StockAdjustment;
use App\Models\Warehouse;
use App\Repositories\Inventory\CategoryRepository;
use App\Repositories\Inventory\StockMovementRepository;
use App\Services\Purchasing\PurchaserBusinessDayService;
use App\Services\Purchasing\PurchaserReadCacheService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class StockController extends Controller
{
    public function __construct(
        private readonly StockMovementRepository $stockMovements,
        private readonly PurchaserBusinessDayService $businessDayService,
        private readonly CategoryRepository $categories,
        private readonly PurchaserReadCacheService $readCache,
    ) {}

    public function index(Request $request): View|JsonResponse
    {
        $data = $this->buildFilteredStockData($request);

        $perPage = in_array($request->integer('per_page'), [12, 24, 48], true)
            ? $request->integer('per_page')
            : 24;

        $page = Paginator::resolveCurrentPage('page');
        $productGroups = $data['productGroups'];
        $stock = new LengthAwarePaginator(
            $productGroups->forPage($page, $perPage),
            $productGroups->count(),
            $perPage,
            $page,
            ['path' => route('inventory.stock.index'), 'pageName' => 'page'],
        );

        // Fetch dispatches only for products shown on this page.
        $pageProductIds = $stock->getCollection()->keys()->map(fn ($id): int => (int) $id)->values();
        $allocations = collect();
        if ($pageProductIds->isNotEmpty()) {
            $orderIds = ShopOrder::query()
                ->where('business_date', $data['date'])
                ->where('state', 'approved')
                ->pluck('id');

            if ($orderIds->isNotEmpty()) {
                $allocations = ShopOrderItem::query()
                    ->whereIn('shop_order_id', $orderIds)
                    ->whereIn('product_id', $pageProductIds)
                    ->with(['order:id,shop_id,business_date,state', 'order.shop:id,name'])
                    ->get()
                    ->groupBy('product_id');
            }
        }

        $viewData = [
            'stock' => $stock,
            'date' => $data['date'],
            'allocations' => $allocations,
            'negativeProductCount' => $data['negativeProductCount'],
            'belowBufferProductCount' => $data['belowBufferProductCount'],
            'carryoverProductCount' => $data['carryoverProductCount'],
            'adjustmentTotals' => $data['adjustmentTotals'],
            'search' => $data['search'],
            'sort' => $data['sort'],
            'perPage' => $perPage,
            'warehouses' => $data['warehouses'],
            'selectedWarehouseId' => $data['selectedWarehouseId'],
            'categories' => $data['categories'],
            'selectedCategoryId' => $data['selectedCategoryId'],
            'selectedCategorySlug' => $data['selectedCategorySlug'],
            'nonZeroOnly' => $data['nonZeroOnly'],
            'showEmptyStock' => $data['showEmptyStock'],
            'showAdjustmentTotals' => true,
            'showEmptyWarehouseProducts' => $data['showEmptyWarehouseProducts'],
        ];

        if ($request->boolean('partial')) {
            return response()->json([
                'summary_html' => view('inventory.stock.partials._summary_cards', $viewData)->render(),
                'results_html' => view('inventory.stock.partials._results', $viewData)->render(),
                'date' => $data['date'],
                'total' => $stock->total(),
            ]);
        }

        return view('inventory.stock.index', $viewData);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $data = $this->buildFilteredStockData($request);
        $export = new StockLevelsExport($data['productGroups']);
        $filename = 'stock-levels-'.$data['date'].'.csv';

        return response()->streamDownload(function () use ($export, $data): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $export->headings());
            foreach ($data['productGroups'] as $grades) {
                fputcsv($handle, $export->map($grades));
            }
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function exportExcel(Request $request): BinaryFileResponse
    {
        $data = $this->buildFilteredStockData($request);
        $filename = 'stock-levels-'.$data['date'].'.xlsx';

        return Excel::download(new StockLevelsExport($data['productGroups']), $filename);
    }

    public function exportPdf(Request $request): Response
    {
        $data = $this->buildFilteredStockData($request);
        $warehouseName = $data['selectedWarehouseId']
            ? ($data['warehouses']->firstWhere('id', $data['selectedWarehouseId'])?->name ?? null)
            : null;
        $categoryName = $data['selectedCategoryId']
            ? ($data['categories']->firstWhere('id', $data['selectedCategoryId'])?->name ?? null)
            : null;

        $pdf = Pdf::loadView('inventory.stock.pdf', [
            'productGroups' => $data['productGroups'],
            'date' => $data['date'],
            'warehouseName' => $warehouseName,
            'categoryName' => $categoryName,
            'search' => $data['search'],
            'sort' => $data['sort'],
            'nonZeroOnly' => $data['nonZeroOnly'],
            'negativeProductCount' => $data['negativeProductCount'],
            'belowBufferProductCount' => $data['belowBufferProductCount'],
            'carryoverProductCount' => $data['carryoverProductCount'],
            'adjustmentTotals' => $data['adjustmentTotals'],
        ])->setPaper('a4', 'landscape');

        return $pdf->download('stock-levels-'.$data['date'].'.pdf');
    }

    /**
     * @return array{
     *     date: string,
     *     warehouses: Collection<int, object>,
     *     selectedWarehouseId: int|null,
     *     categories: Collection<int, object>,
     *     selectedCategoryId: int|null,
     *     selectedCategorySlug: string,
     *     search: string,
     *     sort: string,
     *     nonZeroOnly: bool,
     *     showEmptyStock: bool,
     *     showEmptyWarehouseProducts: bool,
     *     productGroups: Collection<int|string, Collection<int, object>>,
     *     negativeProductCount: int,
     *     belowBufferProductCount: int,
     *     carryoverProductCount: int,
     *     adjustmentTotals: object
     * }
     */
    private function buildFilteredStockData(Request $request): array
    {
        $date = $this->resolveTargetDate($request->input('date'));

        $cachedWarehouses = $this->readCache->remember(
            scopes: ['inventory_stock'],
            dataset: 'active_warehouses_v1',
            ttlSeconds: 300,
            callback: static fn (): array => Warehouse::query()
                ->active()
                ->orderBy('name')
                ->get(['id', 'name', 'code'])
                ->map(static fn (Warehouse $w): array => [
                    'id' => (int) $w->id,
                    'name' => $w->name,
                    'code' => $w->code,
                ])
                ->all()
        );
        $warehouses = collect($cachedWarehouses)->map(static fn (array $w): object => (object) $w);

        $user = $request->user();
        $selectedWarehouseId = $request->integer('warehouse_id') ?: null;
        if ($user && ! $user->hasRole('admin') && ! $user->hasAllWarehouseAccess()) {
            $assignedWarehouseIds = $user->warehouses()->pluck('warehouses.id')->map(fn ($id): int => (int) $id)->all();
            if ($assignedWarehouseIds !== []) {
                if ($selectedWarehouseId !== null) {
                    abort_unless(in_array($selectedWarehouseId, $assignedWarehouseIds, true), 403, 'Unauthorized warehouse access.');
                } else {
                    $selectedWarehouseId = $assignedWarehouseIds[0];
                }
                $warehouses = $warehouses->whereIn('id', $assignedWarehouseIds)->values();
            }
        }
        $selectedWarehouseId = $selectedWarehouseId !== null && $warehouses->contains('id', $selectedWarehouseId)
            ? $selectedWarehouseId
            : null;

        $assignedCategoryIds = $user?->hasAssignedCategoryFilter()
            ? array_map('intval', $user->assignedCategoryIds())
            : null;

        $cachedCategories = $this->readCache->remember(
            scopes: ['products', 'inventory_stock'],
            dataset: 'active_categories_v1',
            ttlSeconds: 300,
            callback: fn (): array => $this->categories->findAllActive()
                ->map(static fn ($c): array => [
                    'id' => (int) $c->id,
                    'name' => $c->name,
                    'slug' => Str::slug($c->name),
                ])
                ->all()
        );

        $categories = collect($cachedCategories)
            ->when($assignedCategoryIds !== null, fn (Collection $items) => $items->whereIn('id', $assignedCategoryIds))
            ->map(static fn (array $c): object => (object) $c)
            ->values();

        $selectedCategorySlug = $request->string('category')->toString();
        $selectedCategory = $categories->first(fn (object $category): bool => $category->slug === $selectedCategorySlug);
        $selectedCategoryId = $selectedCategory?->id;
        $categoryIds = $selectedCategoryId ? [$selectedCategoryId] : $assignedCategoryIds;
        $search = trim($request->string('search')->toString());

        $cachedBaseStock = $this->readCache->remember(
            scopes: ['inventory_stock'],
            dataset: 'stock_by_product_grade_v3',
            ttlSeconds: 180,
            callback: fn (): array => $this->stockMovements
                ->currentStockByProductAndGrade($date, $selectedWarehouseId)
                ->map(static fn (object $row): array => [
                    'product_id' => (int) $row->product_id,
                    'product_route_key' => $row->product_route_key,
                    'product_name' => $row->product_name,
                    'product_sku' => $row->product_sku,
                    'product_unit' => $row->product_unit,
                    'product_image' => $row->product_image,
                    'category_name' => $row->category_name ?? 'Other',
                    'buffer_qty' => $row->buffer_qty,
                    'carryover_enabled' => (bool) ($row->carryover_enabled ?? false),
                    'grade' => $row->grade,
                    'current_stock' => (float) $row->current_stock,
                ])
                ->values()
                ->all(),
            businessDate: $date,
            filters: ['warehouse_id' => $selectedWarehouseId]
        );

        $productCategoryMap = $this->getActiveProductCategoryMap();
        $stockRows = collect($cachedBaseStock)
            ->when($categoryIds !== null, function (Collection $rows) use ($categoryIds, $productCategoryMap): Collection {
                return $rows->filter(function (array $row) use ($categoryIds, $productCategoryMap): bool {
                    $catId = $productCategoryMap[$row['product_id']] ?? null;

                    return $catId !== null && in_array($catId, $categoryIds, true);
                });
            })
            ->map(static fn (array $row): object => (object) $row)
            ->values();

        $nonZeroOnly = $request->has('non_zero')
            ? $request->boolean('non_zero')
            : ($request->has('show_empty') ? ! $request->boolean('show_empty') : true);
        $showEmptyStock = ! $nonZeroOnly;
        $showEmptyWarehouseProducts = $showEmptyStock;

        if ($showEmptyWarehouseProducts) {
            $stockProductIds = $stockRows->pluck('product_id')->unique()->flip();
            $activeZeroProducts = $this->readCache->remember(
                scopes: ['products'],
                dataset: 'active_zero_stock_products_v1',
                ttlSeconds: 300,
                callback: static fn (): array => Product::query()
                    ->active()
                    ->with('category:id,name')
                    ->ordered()
                    ->get(['id', 'public_uuid', 'name', 'sku', 'unit', 'image', 'buffer_qty', 'carryover_enabled', 'category_id'])
                    ->map(static fn (Product $product): array => [
                        'product_id' => (int) $product->id,
                        'category_id' => $product->category_id !== null ? (int) $product->category_id : null,
                        'product_route_key' => $product->getRouteKey(),
                        'product_name' => $product->name,
                        'product_sku' => $product->sku,
                        'product_unit' => $product->unit,
                        'product_image' => $product->image,
                        'category_name' => $product->category?->name ?? 'Other',
                        'buffer_qty' => $product->buffer_qty,
                        'carryover_enabled' => (bool) $product->carryover_enabled,
                        'grade' => 'Unsorted',
                        'current_stock' => 0.0,
                    ])
                    ->all()
            );

            $zeroStockRows = collect($activeZeroProducts)
                ->filter(function (array $row) use ($stockProductIds, $categoryIds): bool {
                    if ($stockProductIds->has($row['product_id'])) {
                        return false;
                    }
                    if ($categoryIds !== null && ! in_array($row['category_id'], $categoryIds, true)) {
                        return false;
                    }

                    return true;
                })
                ->map(static fn (array $row): object => (object) $row);

            $stockRows = $stockRows->concat($zeroStockRows);
        }

        $stockByProduct = $stockRows->groupBy('product_id');

        $productGroups = $stockByProduct
            ->when($nonZeroOnly, function (Collection $groups): Collection {
                return $groups->filter(fn (Collection $grades): bool => $grades->contains(
                    fn (object $entry): bool => abs((float) $entry->current_stock) > 0.0001
                ));
            })
            ->filter(function (Collection $grades) use ($search): bool {
                if ($search === '') {
                    return true;
                }

                $entry = $grades->first();
                $haystack = mb_strtolower(implode(' ', [
                    (string) $entry->product_name,
                    (string) ($entry->product_sku ?? ''),
                    (string) ($entry->category_name ?? ''),
                ]));

                return str_contains($haystack, mb_strtolower($search));
            });

        $negativeProductCount = $productGroups
            ->filter(fn (Collection $rows): bool => (float) $rows->sum('current_stock') < -0.001)
            ->count();
        $belowBufferProductCount = $productGroups
            ->filter(function (Collection $rows): bool {
                $totalStock = (float) $rows->sum('current_stock');
                $bufferQty = (float) ($rows->first()->buffer_qty ?? 0);

                return $bufferQty > 0 && $totalStock < $bufferQty;
            })
            ->count();
        $carryoverProductCount = $productGroups
            ->filter(fn (Collection $rows): bool => (bool) ($rows->first()->carryover_enabled ?? false))
            ->count();

        $adjustmentTotalsArr = $this->readCache->remember(
            scopes: ['inventory_stock'],
            dataset: 'stock_adjustment_totals_v1',
            ttlSeconds: 180,
            callback: static function () use ($date, $selectedWarehouseId, $categoryIds): array {
                $row = StockAdjustment::query()
                    ->where('business_date', $date)
                    ->when($selectedWarehouseId, fn ($query) => $query->where('warehouse_id', $selectedWarehouseId))
                    ->when($categoryIds !== null, fn ($query) => $query->whereHas('product', fn ($productQuery) => $productQuery->whereIn('category_id', $categoryIds)))
                    ->selectRaw("COALESCE(SUM(CASE WHEN category = 'wastage' THEN ABS(variance_qty) ELSE 0 END), 0) as wastage_qty")
                    ->selectRaw("COALESCE(SUM(CASE WHEN category = 'old_stock' THEN variance_qty ELSE 0 END), 0) as old_stock_qty")
                    ->first();

                return [
                    'wastage_qty' => (float) ($row?->wastage_qty ?? 0.0),
                    'old_stock_qty' => (float) ($row?->old_stock_qty ?? 0.0),
                ];
            },
            businessDate: $date,
            filters: ['warehouse_id' => $selectedWarehouseId, 'category_ids' => $categoryIds]
        );
        $adjustmentTotals = (object) $adjustmentTotalsArr;

        $sort = $request->string('sort')->toString();
        $sort = in_array($sort, ['sku_asc', 'name_asc', 'name_desc', 'stock_high', 'stock_low', 'below_buffer'], true)
            ? $sort
            : 'sku_asc';

        $productGroups = match ($sort) {
            'name_asc' => $productGroups->sortBy(fn (Collection $grades): string => mb_strtolower((string) $grades->first()->product_name)),
            'name_desc' => $productGroups->sortByDesc(fn (Collection $grades): string => mb_strtolower((string) $grades->first()->product_name)),
            'stock_high' => $productGroups->sortByDesc(fn (Collection $grades): float => (float) $grades->sum('current_stock')),
            'stock_low' => $productGroups->sortBy(fn (Collection $grades): float => (float) $grades->sum('current_stock')),
            'below_buffer' => $productGroups->sortByDesc(function (Collection $grades): int {
                $first = $grades->first();

                return (float) $first->buffer_qty > 0 && (float) $grades->sum('current_stock') < (float) $first->buffer_qty ? 1 : 0;
            }),
            default => $productGroups,
        };

        return [
            'date' => $date,
            'warehouses' => $warehouses,
            'selectedWarehouseId' => $selectedWarehouseId,
            'categories' => $categories,
            'selectedCategoryId' => $selectedCategoryId,
            'selectedCategorySlug' => $selectedCategorySlug,
            'search' => $search,
            'sort' => $sort,
            'nonZeroOnly' => $nonZeroOnly,
            'showEmptyStock' => $showEmptyStock,
            'showEmptyWarehouseProducts' => $showEmptyWarehouseProducts,
            'productGroups' => $productGroups,
            'negativeProductCount' => $negativeProductCount,
            'belowBufferProductCount' => $belowBufferProductCount,
            'carryoverProductCount' => $carryoverProductCount,
            'adjustmentTotals' => $adjustmentTotals,
        ];
    }

    private function resolveTargetDate(mixed $rawDate): string
    {
        if (is_string($rawDate) && trim($rawDate) !== '') {
            $trimmed = trim($rawDate);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
                try {
                    return Carbon::createFromFormat('Y-m-d', $trimmed)->toDateString();
                } catch (Throwable) {
                    abort(422, 'Invalid date parameter.');
                }
            }

            try {
                return Carbon::parse($trimmed)->toDateString();
            } catch (Throwable) {
                abort(422, 'Invalid date parameter.');
            }
        }

        $tomorrow = Carbon::tomorrow()->format('Y-m-d');
        $today = Carbon::today()->format('Y-m-d');

        $hasTodayOrders = ShopOrder::whereDate('business_date', $today)->where('state', 'approved')->exists();
        $hasTomorrowOrders = ShopOrder::whereDate('business_date', $tomorrow)->where('state', 'approved')->exists();

        if ($hasTomorrowOrders && ! $hasTodayOrders) {
            return $tomorrow;
        }

        return $this->businessDayService->operationalDate()->toDateString();
    }

    /**
     * @return array<int, int|null>
     */
    private function getActiveProductCategoryMap(): array
    {
        return $this->readCache->remember(
            scopes: ['products'],
            dataset: 'product_category_map_v1',
            ttlSeconds: 300,
            callback: static fn (): array => Product::query()
                ->pluck('category_id', 'id')
                ->map(static fn ($catId): ?int => $catId !== null ? (int) $catId : null)
                ->all()
        );
    }
}
