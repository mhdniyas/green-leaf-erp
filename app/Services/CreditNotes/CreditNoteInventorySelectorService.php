<?php

declare(strict_types=1);

namespace App\Services\CreditNotes;

use App\Enums\Inventory\ProductGrade;
use App\Enums\Warehouse\WarehouseCreditInventoryAction;
use App\Models\Category;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Shop;
use App\Models\ShopCreditNote;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseCreditNote;
use App\Services\Inventory\StockLedgerService;
use App\Services\Pricing\ApprovedDailyPriceResolver;
use App\Support\CashbookAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CreditNoteInventorySelectorService
{
    public const MODULE_SHOP = 'shop';

    public const MODULE_WAREHOUSE = 'warehouse';

    public const MODULE_PURCHASE = 'purchase';

    /** @var list<string> */
    public const ALLOWED_MODULES = [
        self::MODULE_SHOP,
        self::MODULE_WAREHOUSE,
        self::MODULE_PURCHASE,
    ];

    /** @var list<string> */
    public const ALLOWED_SORT_COLUMNS = [
        'sku',
        'name',
        'unit',
        'category',
        'warehouse',
        'stock',
    ];

    public function __construct(
        private readonly ApprovedDailyPriceResolver $dailyPriceResolver,
        private readonly StockLedgerService $stockLedgerService,
    ) {}

    /**
     * Authorize the user for the requested module and validate/normalize the module context.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function authorizeAndResolveContext(User $user, string $module, array $input): array
    {
        if (! in_array($module, self::ALLOWED_MODULES, true)) {
            abort(404, 'Unsupported credit note module.');
        }

        return match ($module) {
            self::MODULE_SHOP => $this->resolveShopContext($user, $input),
            self::MODULE_WAREHOUSE => $this->resolveWarehouseContext($user, $input),
            self::MODULE_PURCHASE => $this->resolvePurchaseContext($user, $input),
        };
    }

    /**
     * Query eligible products with server-side search, category/stock filters, whitelisted natural sorting, and pagination.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $filters
     * @return array{
     *     items: list<array<string, mixed>>,
     *     pagination: array{current_page: int, last_page: int, per_page: int, total: int, from: ?int, to: ?int},
     *     sort_by: string,
     *     sort_dir: string,
     *     show_stock: bool
     * }
     */
    public function queryProducts(User $user, string $module, array $context, array $filters): array
    {
        $context = $this->authorizeAndResolveContext($user, $module, $context);

        $search = trim((string) ($filters['q'] ?? ''));
        $categoryId = ! empty($filters['category_id']) ? (int) $filters['category_id'] : null;
        $stockFilter = (string) ($filters['stock_filter'] ?? 'all');
        $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array) ($filters['selected_ids'] ?? [])), fn (int $id): bool => $id > 0)));
        $selectedOnly = filter_var($filters['selected_only'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $perPage = (int) ($filters['per_page'] ?? 50);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 50;
        }
        $page = max(1, (int) ($filters['page'] ?? 1));

        $showStock = (bool) ($context['show_stock'] ?? false);
        $stockWarehouseId = isset($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;
        if ($stockWarehouseId !== null) {
            abort_unless(
                $showStock && $this->catalogWarehousesQuery($user)->whereKey($stockWarehouseId)->exists(),
                403,
                'Unauthorized warehouse filter.'
            );
        }

        $sortBy = (string) ($filters['sort_by'] ?? 'sku');
        if (! in_array($sortBy, self::ALLOWED_SORT_COLUMNS, true)) {
            $sortBy = 'sku';
        }
        if ($sortBy === 'stock' && ! $showStock) {
            $sortBy = 'sku';
        }

        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'asc'));
        if (! in_array($sortDir, ['asc', 'desc'], true)) {
            $sortDir = 'asc';
        }

        $baseQuery = $this->eligibleProductsQuery($module, $context)
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->leftJoin('warehouses as default_wh', 'default_wh.id', '=', 'products.default_warehouse_id')
            ->select([
                'products.id',
                'products.public_uuid',
                'products.name',
                'products.sku',
                'products.unit',
                'products.category_id',
                'products.default_warehouse_id',
                'categories.name as category_name',
                'default_wh.name as default_warehouse_name',
            ])
            ->when($search !== '', function (Builder $q) use ($search): void {
                $q->where(function (Builder $sub) use ($search): void {
                    $sub->where('products.name', 'like', "%{$search}%")
                        ->orWhere('products.sku', 'like', "%{$search}%");
                });
            })
            ->when($categoryId !== null, fn (Builder $q) => $q->where('products.category_id', $categoryId))
            ->when($selectedOnly, function (Builder $q) use ($selectedIds): void {
                if (empty($selectedIds)) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->whereIn('products.id', $selectedIds);
                }
            });

        // If sorting by stock or filtering to in-stock only, we resolve stock across the filtered eligible set
        if ($showStock && ($sortBy === 'stock' || $stockFilter === 'in_stock')) {
            $allRows = (clone $baseQuery)->get();
            $allIds = $allRows->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $stockResult = $this->resolveCatalogStockForProducts($allIds, $user, $stockWarehouseId);
            $stockMap = $stockResult['map'];
            $warehouseStocksMap = $stockResult['by_warehouse'];
            $stockFailed = $stockResult['failed'];

            $enriched = $allRows->map(function (Product $product) use ($stockMap): array {
                $stock = $this->computeProductWarehouseStock($stockMap[(int) $product->id] ?? []);

                return [
                    'model' => $product,
                    'stock' => $stock['total'],
                    'grade_stock' => $stock['grades'],
                ];
            });

            if ($stockFilter === 'in_stock' && ! $stockFailed) {
                $enriched = $enriched->filter(fn (array $row): bool => $row['stock'] > 0.0001)->values();
            }

            if ($sortBy === 'stock' && ! $stockFailed) {
                $enriched = $enriched->sort(function (array $a, array $b) use ($sortDir): int {
                    $cmp = $a['stock'] <=> $b['stock'];
                    if ($cmp === 0) {
                        $cmp = (int) $a['model']->id <=> (int) $b['model']->id;
                    }

                    return $sortDir === 'desc' ? -$cmp : $cmp;
                })->values();
            } else {
                // Re-apply SQL-equivalent sort in memory when in_stock filtered
                $enriched = $this->sortEnrichedCollection($enriched, $sortBy === 'stock' ? 'sku' : $sortBy, $sortDir);
            }

            $total = $enriched->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min($page, $lastPage);
            $slice = $enriched->forPage($page, $perPage)->values();

            $pageProductIds = $slice->map(fn (array $r): int => (int) $r['model']->id)->all();
            $unitsByProduct = $this->loadUnitsForProducts($pageProductIds);

            $items = $slice->map(function (array $row) use ($unitsByProduct, $showStock, $stockFailed, $warehouseStocksMap): array {
                /** @var Product $product */
                $product = $row['model'];
                $pId = (int) $product->id;

                return $this->serializeProductRow(
                    product: $product,
                    units: $unitsByProduct[$pId] ?? $this->defaultUnitsForProduct($product),
                    showStock: $showStock,
                    availableStock: $stockFailed ? null : $row['stock'],
                    gradeStock: $stockFailed ? [] : $row['grade_stock'],
                    warehouseStocks: $stockFailed ? [] : ($warehouseStocksMap[$pId] ?? []),
                    stockLookupFailed: $stockFailed,
                );
            })->all();

            return [
                'items' => $items,
                'pagination' => [
                    'current_page' => $page,
                    'last_page' => $lastPage,
                    'per_page' => $perPage,
                    'total' => $total,
                    'from' => $total > 0 ? (($page - 1) * $perPage) + 1 : null,
                    'to' => $total > 0 ? min($total, $page * $perPage) : null,
                ],
                'sort_by' => $sortBy,
                'sort_dir' => $sortDir,
                'show_stock' => $showStock,
                'stock_lookup_failed' => $stockFailed,
            ];
        }

        // Standard SQL-paginated path (fastest for default SKU sort, name, unit, category, warehouse)
        $this->applySqlSorting($baseQuery, $sortBy, $sortDir);

        $paginator = $baseQuery->paginate($perPage, ['*'], 'page', $page);
        $pageModels = collect($paginator->items());
        $pageProductIds = $pageModels->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $unitsByProduct = $this->loadUnitsForProducts($pageProductIds);

        $stockFailed = false;
        $stockMap = [];
        $warehouseStocksMap = [];
        if ($showStock && ! empty($pageProductIds)) {
            $stockResult = $this->resolveCatalogStockForProducts($pageProductIds, $user, $stockWarehouseId);
            $stockMap = $stockResult['map'];
            $warehouseStocksMap = $stockResult['by_warehouse'];
            $stockFailed = $stockResult['failed'];
        }

        $items = $pageModels->map(function (Product $product) use ($unitsByProduct, $showStock, $stockMap, $warehouseStocksMap, $stockFailed): array {
            $pId = (int) $product->id;
            $stock = ($showStock && ! $stockFailed)
                ? $this->computeProductWarehouseStock($stockMap[$pId] ?? [])
                : ['total' => null, 'grades' => []];

            return $this->serializeProductRow(
                product: $product,
                units: $unitsByProduct[$pId] ?? $this->defaultUnitsForProduct($product),
                showStock: $showStock,
                availableStock: $stock['total'],
                gradeStock: $stock['grades'],
                warehouseStocks: ($showStock && ! $stockFailed) ? ($warehouseStocksMap[$pId] ?? []) : [],
                stockLookupFailed: $stockFailed,
            );
        })->values()->all();

        return [
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
            'show_stock' => $showStock,
            'stock_lookup_failed' => $stockFailed,
        ];
    }

    /**
     * Validate selected product IDs server-side and build module-specific initialized line items.
     *
     * @param  array<string, mixed>  $context
     * @param  list<int>  $productIds
     * @param  list<int>  $existingProductIds
     * @return list<array<string, mixed>>
     */
    public function validateAndBuildAddedLines(User $user, string $module, array $context, array $productIds, array $existingProductIds = []): array
    {
        $resolvedContext = $this->authorizeAndResolveContext($user, $module, $context);

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $productIds), fn (int $id): bool => $id > 0)));
        if (empty($cleanIds)) {
            return [];
        }

        $existingLookup = array_flip(array_values(array_unique(array_filter(array_map('intval', $existingProductIds), fn (int $id): bool => $id > 0))));
        $newIds = array_values(array_filter($cleanIds, fn (int $id): bool => ! isset($existingLookup[$id])));
        if (empty($newIds)) {
            throw ValidationException::withMessages([
                'product_ids' => 'All selected products are already added to this credit note.',
            ]);
        }

        $eligibleProducts = $this->eligibleProductsQuery($module, $resolvedContext)
            ->whereIn('products.id', $newIds)
            ->with('orderUnits:id,product_id,unit,label,conversion_to_base')
            ->get(['products.id', 'products.name', 'products.sku', 'products.unit'])
            ->keyBy('id');

        $orderedProducts = [];
        foreach ($newIds as $id) {
            if ($eligibleProducts->has($id)) {
                $orderedProducts[] = $eligibleProducts->get($id);
            }
        }

        if (empty($orderedProducts)) {
            throw ValidationException::withMessages([
                'product_ids' => 'None of the selected products are eligible for this credit note.',
            ]);
        }

        return match ($module) {
            self::MODULE_SHOP => $this->buildShopLines($orderedProducts, $resolvedContext),
            self::MODULE_WAREHOUSE => $this->buildWarehouseLines($orderedProducts, $resolvedContext),
            self::MODULE_PURCHASE => $this->buildPurchaseLines($orderedProducts),
        };
    }

    /**
     * Cached static active categories list for the filter dropdown.
     *
     * @return list<array{id: int, name: string}>
     */
    public function getFilterCategories(): array
    {
        return Cache::remember('credit_note_selector:categories:v1', 300, static function (): array {
            return Category::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (Category $c): array => [
                    'id' => (int) $c->id,
                    'name' => (string) $c->name,
                ])
                ->all();
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function resolveShopContext(User $user, array $input): array
    {
        abort_unless(
            $user->isMainAdmin()
            || $user->hasRole('admin')
            || $user->hasRole('super_admin')
            || $user->hasRole('accounts'),
            403,
            'Unauthorized: Only office administrative and accounts roles may access the Shop Credit Note inventory selector.'
        );

        $shopId = (int) ($input['shop_id'] ?? 0);
        $shop = Shop::query()->with('priceGroup')->find($shopId);
        if (! $shop) {
            throw ValidationException::withMessages(['shop_id' => 'Please select a valid shop before opening Add from Inventory.']);
        }

        $creditNoteId = ! empty($input['credit_note_id']) ? (int) $input['credit_note_id'] : null;
        if ($creditNoteId !== null) {
            $note = ShopCreditNote::query()->findOrFail($creditNoteId);
            if (! $note->isDraft()) {
                abort(422, 'Finalized or cancelled shop credit notes cannot be edited.');
            }
        }

        $businessDate = ! empty($input['credit_note_date'])
            ? (string) $input['credit_note_date']
            : today()->toDateString();

        return [
            'module' => self::MODULE_SHOP,
            'module_label' => 'Shop Credit Note',
            'shop_id' => (int) $shop->id,
            'shop_name' => (string) $shop->name,
            'shop_code' => (string) ($shop->code ?? ''),
            'credit_note_id' => $creditNoteId,
            'credit_note_date' => $businessDate,
            'context_label' => "Shop: {$shop->name}",
            'direction_label' => null,
            'show_stock' => false,
            'warehouse_id' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function resolveWarehouseContext(User $user, array $input): array
    {
        $hasAccess = $user->isMainAdmin()
            || $user->hasRole('admin')
            || ($user->hasRole('accounts') && $user->can(CashbookAccess::WarehouseCreditNotesManage));
        abort_unless($hasAccess, 403, 'Unauthorized.');

        $warehouseId = (int) ($input['warehouse_id'] ?? 0);
        $canAccessWarehouse = $user->isMainAdmin()
            || $user->hasRole('admin')
            || $user->canAccessWarehouse($warehouseId);
        abort_unless($canAccessWarehouse, 403, 'Unauthorized warehouse access.');

        $warehouse = Warehouse::query()->where('is_active', true)->find($warehouseId);
        if (! $warehouse) {
            throw ValidationException::withMessages(['warehouse_id' => 'Please select a valid active warehouse before opening Add from Inventory.']);
        }

        $creditNoteUuid = ! empty($input['credit_note_uuid']) ? (string) $input['credit_note_uuid'] : null;
        if ($creditNoteUuid !== null) {
            $note = WarehouseCreditNote::query()->where('public_uuid', $creditNoteUuid)->firstOrFail();
            abort_unless((int) $note->warehouse_id === (int) $warehouse->id || $note->isDraft(), 422);
            if (! $note->isDraft()) {
                abort(422, 'Finalized or voided warehouse credit notes cannot be edited.');
            }
        }

        $direction = (string) ($input['movement_direction'] ?? 'out');
        if (! in_array($direction, ['in', 'out', 'mixed'], true)) {
            $direction = 'out';
        }
        $reason = (string) ($input['reason'] ?? 'shortage');

        $resolvedAction = match ($direction) {
            'in' => WarehouseCreditInventoryAction::In->value,
            'out' => in_array($reason, ['damage_wastage', 'spoilage'], true)
                ? WarehouseCreditInventoryAction::Damage->value
                : WarehouseCreditInventoryAction::Out->value,
            default => WarehouseCreditInventoryAction::Out->value,
        };

        $directionLabel = match ($direction) {
            'in' => 'Stock IN',
            'out' => $resolvedAction === WarehouseCreditInventoryAction::Damage->value ? 'Stock OUT (Damage)' : 'Stock OUT',
            default => 'Mixed Direction',
        };

        return [
            'module' => self::MODULE_WAREHOUSE,
            'module_label' => 'Warehouse Credit Note',
            'warehouse_id' => (int) $warehouse->id,
            'warehouse_name' => (string) $warehouse->name,
            'warehouse_code' => (string) ($warehouse->code ?? ''),
            'credit_note_uuid' => $creditNoteUuid,
            'movement_direction' => $direction,
            'reason' => $reason,
            'resolved_action' => $resolvedAction,
            'context_label' => "Warehouse: {$warehouse->name}",
            'direction_label' => $directionLabel,
            'show_stock' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function resolvePurchaseContext(User $user, array $input): array
    {
        $hasAccess = $user->isMainAdmin() || $user->can('cashbook.reconciliation.manage');
        abort_unless($hasAccess, 403, 'Unauthorized.');

        $supplierId = (int) ($input['supplier_id'] ?? 0);
        $supplier = Supplier::query()->find($supplierId);
        if (! $supplier) {
            throw ValidationException::withMessages(['supplier_id' => 'Invalid vendor selected.']);
        }

        $purchaseInvoiceId = ! empty($input['purchase_invoice_id']) ? (int) $input['purchase_invoice_id'] : null;
        if ($purchaseInvoiceId !== null) {
            $inv = PurchaseInvoice::query()->find($purchaseInvoiceId);
            if (! $inv || (int) $inv->supplier_id !== (int) $supplier->id) {
                throw ValidationException::withMessages(['purchase_invoice_id' => 'Selected purchase invoice does not belong to this vendor.']);
            }
        }

        $inventoryAction = (string) ($input['inventory_action'] ?? 'none');
        if (! in_array($inventoryAction, ['none', 'out', 'in', 'damage'], true)) {
            $inventoryAction = 'none';
        }
        $deductStockForDamage = filter_var($input['deduct_stock_for_damage'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $warehouseId = ! empty($input['warehouse_id']) ? (int) $input['warehouse_id'] : null;
        $deductsStock = $inventoryAction === 'out' || ($inventoryAction === 'damage' && $deductStockForDamage);
        $warehouse = null;
        if ($warehouseId !== null) {
            if ($deductsStock) {
                abort_unless(
                    $user->isMainAdmin() || $user->hasRole('admin') || $user->canAccessWarehouse($warehouseId),
                    403,
                    'Unauthorized warehouse access.'
                );
            }

            $warehouse = Warehouse::query()->where('is_active', true)->find($warehouseId);
        }

        $showStock = $warehouse !== null && $deductsStock;

        $directionLabel = match ($inventoryAction) {
            'in' => 'Stock IN',
            'out' => 'Stock OUT',
            'damage' => $deductStockForDamage ? 'Damage (Stock OUT)' : 'Damage (No Stock)',
            default => 'No Stock Movement',
        };

        return [
            'module' => self::MODULE_PURCHASE,
            'module_label' => 'Purchase Credit Note V2',
            'supplier_id' => (int) $supplier->id,
            'supplier_public_uuid' => (string) $supplier->public_uuid,
            'supplier_name' => (string) $supplier->name,
            'purchase_invoice_id' => $purchaseInvoiceId,
            'inventory_action' => $inventoryAction,
            'deduct_stock_for_damage' => $deductStockForDamage,
            'warehouse_id' => $warehouse?->id,
            'warehouse_name' => $warehouse?->name,
            'context_label' => "Vendor: {$supplier->name}",
            'direction_label' => $directionLabel,
            'show_stock' => $showStock,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return Builder<Product>
     */
    private function eligibleProductsQuery(string $module, array $context): Builder
    {
        $query = Product::query()->where('products.is_active', true);

        if ($module === self::MODULE_PURCHASE) {
            /** @var Supplier $supplier */
            $supplier = Supplier::query()->findOrFail((int) $context['supplier_id']);
            $purchaseInvoiceId = ! empty($context['purchase_invoice_id']) ? (int) $context['purchase_invoice_id'] : null;
            $allowedIds = $supplier->relatedProductIds($purchaseInvoiceId);

            if (empty($allowedIds)) {
                return $query->whereRaw('1 = 0');
            }

            $query->whereIn('products.id', $allowedIds);
        }

        return $query;
    }

    /**
     * @param  Builder<Product>  $query
     */
    private function applySqlSorting(Builder $query, string $sortBy, string $sortDir): void
    {
        $driver = $query->getModel()->getConnection()->getDriverName();
        $dir = $sortDir === 'desc' ? 'desc' : 'asc';

        if ($sortBy === 'sku') {
            $priorityExpr = Product::numericSkuPriorityExpression('products.sku', $driver);
            $valueExpr = Product::numericSkuValueExpression('products.sku', $driver);

            $query->orderByRaw("{$priorityExpr} {$dir}")
                ->orderByRaw("{$valueExpr} {$dir}")
                ->orderBy('products.sku', $dir)
                ->orderBy('products.id', $dir);

            return;
        }

        match ($sortBy) {
            'name' => $query->orderBy('products.name', $dir)->orderBy('products.id', $dir),
            'unit' => $query->orderBy('products.unit', $dir)->orderBy('products.id', $dir),
            'category' => $query->orderBy('categories.name', $dir)->orderBy('products.id', $dir),
            'warehouse' => $query->orderBy('default_wh.name', $dir)->orderBy('products.id', $dir),
            default => $query->orderBy('products.id', $dir),
        };
    }

    /**
     * @param  Collection<int, array{model: Product, stock: float, grade_stock: array<string, float>}>  $collection
     * @return Collection<int, array{model: Product, stock: float, grade_stock: array<string, float>}>
     */
    private function sortEnrichedCollection(Collection $collection, string $sortBy, string $sortDir): Collection
    {
        $isDesc = $sortDir === 'desc';

        return $collection->sort(function (array $a, array $b) use ($sortBy, $isDesc): int {
            /** @var Product $pa */
            $pa = $a['model'];
            /** @var Product $pb */
            $pb = $b['model'];

            $cmp = match ($sortBy) {
                'sku' => strcmp(Product::sortableSku((string) $pa->sku), Product::sortableSku((string) $pb->sku)),
                'name' => strnatcasecmp((string) $pa->name, (string) $pb->name),
                'unit' => strnatcasecmp((string) $pa->unit, (string) $pb->unit),
                'category' => strnatcasecmp((string) ($pa->category_name ?? ''), (string) ($pb->category_name ?? '')),
                'warehouse' => strnatcasecmp((string) ($pa->default_warehouse_name ?? ''), (string) ($pb->default_warehouse_name ?? '')),
                default => 0,
            };

            if ($cmp === 0) {
                $cmp = (int) $pa->id <=> (int) $pb->id;
            }

            return $isDesc ? -$cmp : $cmp;
        })->values();
    }

    /**
     * @param  array<string, float>  $gradeMap
     * @return array{total: float, grades: array<string, float>}
     */
    private function computeProductWarehouseStock(array $gradeMap): array
    {
        $grades = [
            'A' => round((float) ($gradeMap['A'] ?? 0.0), 3),
            'B' => round((float) ($gradeMap['B'] ?? 0.0), 3),
            'C' => round((float) ($gradeMap['C'] ?? 0.0), 3),
            'U' => round((float) ($gradeMap['U'] ?? 0.0), 3),
        ];

        return [
            'total' => round($grades['A'] + $grades['B'] + $grades['C'] + $grades['U'], 3),
            'grades' => $grades,
        ];
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, list<array{unit: string, label: string, conversion_to_base: float}>>
     */
    private function loadUnitsForProducts(array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->with('orderUnits:id,product_id,unit,label,conversion_to_base')
            ->get(['id', 'unit']);

        $result = [];
        foreach ($products as $product) {
            $result[(int) $product->id] = $this->defaultUnitsForProduct($product);
        }

        return $result;
    }

    /**
     * @return list<array{unit: string, label: string, conversion_to_base: float}>
     */
    private function defaultUnitsForProduct(Product $product): array
    {
        $baseUnit = trim((string) ($product->unit ?: 'kg'));
        $units = [[
            'unit' => $baseUnit,
            'label' => $baseUnit,
            'conversion_to_base' => 1.0,
        ]];

        if ($product->relationLoaded('orderUnits')) {
            foreach ($product->orderUnits as $pu) {
                $unitCode = trim((string) $pu->unit);
                if ($unitCode === '' || strcasecmp($unitCode, $baseUnit) === 0) {
                    continue;
                }
                if ($pu->conversion_to_base === null || (float) $pu->conversion_to_base <= 0.0) {
                    continue;
                }
                $units[] = [
                    'unit' => $unitCode,
                    'label' => trim((string) ($pu->label ?: $unitCode)),
                    'conversion_to_base' => round((float) $pu->conversion_to_base, 4),
                ];
            }
        }

        return $units;
    }

    /**
     * @param  list<array{unit: string, label: string, conversion_to_base: float}>  $units
     * @param  array<string, float>  $gradeStock
     * @return array<string, mixed>
     */
    private function serializeProductRow(
        Product $product,
        array $units,
        bool $showStock,
        ?float $availableStock,
        array $gradeStock,
        array $warehouseStocks = [],
        bool $stockLookupFailed = false,
    ): array {
        $stockStatus = 'na';
        if ($showStock) {
            if ($stockLookupFailed || $availableStock === null) {
                $stockStatus = 'error';
            } elseif ($availableStock > 0.0001) {
                $stockStatus = 'in_stock';
            } else {
                $stockStatus = 'zero';
            }
        }

        return [
            'id' => (int) $product->id,
            'sku' => (string) ($product->sku ?? ''),
            'name' => (string) $product->name,
            'unit' => (string) ($product->unit ?: 'kg'),
            'category_id' => $product->category_id ? (int) $product->category_id : null,
            'category_name' => (string) ($product->category_name ?? 'Uncategorized'),
            'warehouse_id' => $product->default_warehouse_id ? (int) $product->default_warehouse_id : null,
            'warehouse_name' => (string) ($product->default_warehouse_name ?? '—'),
            'warehouse_stocks' => $warehouseStocks,
            'units' => $units,
            'show_stock' => $showStock,
            'available_stock' => $availableStock,
            'grade_stock' => $gradeStock,
            'stock_status' => $stockStatus,
        ];
    }

    /**
     * @param  list<Product>  $products
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function buildShopLines(array $products, array $context): array
    {
        $shop = Shop::query()->with('priceGroup')->findOrFail((int) $context['shop_id']);
        $businessDate = (string) ($context['credit_note_date'] ?? today()->toDateString());

        $lines = [];
        foreach ($products as $product) {
            $resolvedRate = 0.0;
            try {
                $priceData = $this->dailyPriceResolver->resolve($product, $shop, $businessDate, ProductGrade::GradeA);
                $resolvedRate = round((float) ($priceData['price'] ?? 0.0), 2);
            } catch (ValidationException) {
                $resolvedRate = 0.0;
            }

            $lines[] = [
                'source_shop_invoice_id' => null,
                'shop_invoice_item_id' => null,
                'invoice_number' => null,
                'invoice_date' => null,
                'original_quantity' => 0,
                'original_unit_price' => 0,
                'original_line_total' => 0,
                'product_id' => (int) $product->id,
                'product_sku' => (string) ($product->sku ?? ''),
                'product_name' => (string) $product->name,
                'product_grade' => ProductGrade::GradeA->value,
                'unit' => (string) ($product->unit ?: 'kg'),
                'credit_quantity' => '',
                'credit_rate' => $resolvedRate > 0 ? $resolvedRate : '',
                'line_credit_amount' => 0,
                'direction' => 'credit',
                'adjustment_type' => 'RTN',
                'reason_type' => 'return_to_warehouse',
                'inventory_action' => 'return_to_stock',
                'expected_returned_grade' => ProductGrade::GradeA->value,
                'damage_reason' => 'transit_damage',
                'notes' => '',
            ];
        }

        return $lines;
    }

    /**
     * @param  list<Product>  $products
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function buildWarehouseLines(array $products, array $context): array
    {
        $action = (string) ($context['resolved_action'] ?? WarehouseCreditInventoryAction::Out->value);
        $warehouseId = ! empty($context['warehouse_id']) ? (int) $context['warehouse_id'] : null;
        $isStockOutAction = $action !== WarehouseCreditInventoryAction::In->value;

        $stockMap = [];
        $stockFailed = false;
        if ($isStockOutAction && $warehouseId !== null && ! empty($products)) {
            $productIds = array_map(static fn (Product $p): int => (int) $p->id, $products);
            $stockResult = $this->resolveWarehouseStockForProducts($warehouseId, $productIds);
            $stockMap = $stockResult['map'];
            $stockFailed = $stockResult['failed'];
        }

        $lines = [];
        foreach ($products as $product) {
            $units = $this->defaultUnitsForProduct($product);
            $pId = (int) $product->id;
            $gradeMap = $stockMap[$pId] ?? [];

            $selectedGrade = ProductGrade::GradeA->value;
            $availableQty = null;

            if ($isStockOutAction && ! $stockFailed) {
                $eligibleGrades = [];
                foreach ([ProductGrade::GradeA->value, ProductGrade::GradeB->value, ProductGrade::GradeC->value, ProductGrade::Unsorted->value] as $g) {
                    if ((float) ($gradeMap[$g] ?? 0.0) > 0.0001) {
                        $eligibleGrades[] = $g;
                    }
                }

                // Auto-select single eligible grade when Grade A has zero stock; never silently transfer grades.
                if ((float) ($gradeMap[ProductGrade::GradeA->value] ?? 0.0) > 0.0001) {
                    $selectedGrade = ProductGrade::GradeA->value;
                } elseif (count($eligibleGrades) === 1) {
                    $selectedGrade = $eligibleGrades[0];
                } elseif (count($eligibleGrades) > 1) {
                    $selectedGrade = $eligibleGrades[0];
                }

                $availableQty = round((float) ($gradeMap[$selectedGrade] ?? 0.0), 3);
            }

            $lines[] = [
                'product_id' => $pId,
                'product_name' => (string) $product->name,
                'product_sku' => (string) ($product->sku ?? ''),
                'grade' => $selectedGrade,
                'inventory_action' => $action,
                'unit' => $units[0]['unit'],
                'units' => $units,
                'quantity' => '',
                'valuation_rate' => '0',
                'notes' => '',
                'available_qty' => $availableQty,
                'loading_stock' => false,
                'stock_error' => $stockFailed ? 'Unable to verify available stock.' : '',
                'stock_req_seq' => 0,
            ];
        }

        return $lines;
    }

    /**
     * @param  list<Product>  $products
     * @return list<array<string, mixed>>
     */
    private function buildPurchaseLines(array $products): array
    {
        $lines = [];
        foreach ($products as $product) {
            $baseUnit = trim((string) ($product->unit ?: 'kg'));
            $lines[] = [
                'isFromInvoice' => false,
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'productSearch' => (string) $product->name,
                'productDropdownOpen' => false,
                'grade' => ProductGrade::GradeA->value,
                'unit' => $baseUnit,
                'quantity' => 1,
                'unit_price' => 0,
                'purchaser_cart_item_id' => null,
                'purchased_qty' => null,
                'returnable_qty' => null,
            ];
        }

        return $lines;
    }

    /**
     * Resolve stock availability in the filtered warehouse or across authorized warehouses.
     *
     * @param  list<int>  $productIds
     * @return array{
     *     map: array<int, array<string, float>>,
     *     by_warehouse: array<int, list<array{warehouse_id: int, warehouse_name: string, stock: float}>>,
     *     failed: bool
     * }
     */
    private function resolveCatalogStockForProducts(array $productIds, User $user, ?int $warehouseId): array
    {
        if (empty($productIds)) {
            return ['map' => [], 'by_warehouse' => [], 'failed' => false];
        }

        try {
            $warehouses = $this->catalogWarehousesQuery($user)
                ->when($warehouseId !== null, fn (Builder $query) => $query->whereKey($warehouseId))
                ->orderBy('id')
                ->get(['id', 'name']);

            $map = [];
            $byWarehouse = [];

            foreach ($warehouses as $wh) {
                $whId = (int) $wh->id;
                $breakdowns = $this->stockLedgerService->availableLoadoutStockBreakdownsForProducts($productIds, $whId);

                foreach ($breakdowns as $pId => $grades) {
                    $pId = (int) $pId;
                    $gA = round((float) ($grades['A']['grade_stock'] ?? 0.0), 3);
                    $gB = round((float) ($grades['B']['grade_stock'] ?? 0.0), 3);
                    $gC = round((float) ($grades['C']['grade_stock'] ?? 0.0), 3);
                    $gU = round((float) ($grades['U']['grade_stock'] ?? 0.0), 3);

                    $map[$pId]['A'] = round(($map[$pId]['A'] ?? 0.0) + $gA, 3);
                    $map[$pId]['B'] = round(($map[$pId]['B'] ?? 0.0) + $gB, 3);
                    $map[$pId]['C'] = round(($map[$pId]['C'] ?? 0.0) + $gC, 3);
                    $map[$pId]['U'] = round(($map[$pId]['U'] ?? 0.0) + $gU, 3);

                    $whTotal = round($gA + $gB + $gC + $gU, 3);
                    if ($whTotal > 0.0001) {
                        $byWarehouse[$pId][] = [
                            'warehouse_id' => $whId,
                            'warehouse_name' => (string) $wh->name,
                            'stock' => $whTotal,
                        ];
                    }
                }
            }

            return ['map' => $map, 'by_warehouse' => $byWarehouse, 'failed' => false];
        } catch (\Throwable $e) {
            Log::warning('CreditNoteInventorySelector: failed to resolve catalog stock', [
                'warehouse_id' => $warehouseId,
                'product_count' => count($productIds),
                'error' => $e->getMessage(),
            ]);

            return ['map' => [], 'by_warehouse' => [], 'failed' => true];
        }
    }

    /** @return Collection<int, Warehouse> */
    public function getFilterWarehouses(User $user): Collection
    {
        return $this->catalogWarehousesQuery($user)->orderBy('name')->get(['id', 'name']);
    }

    /** @return Builder<Warehouse> */
    private function catalogWarehousesQuery(User $user): Builder
    {
        $query = Warehouse::query()->where('is_active', true);
        if (! $user->isMainAdmin() && ! $user->hasRole('admin') && ! $user->hasAllWarehouseAccess()) {
            $query->whereIn('id', $user->warehouses()->select('warehouses.id')->toBase());
        }

        return $query;
    }

    /**
     * Resolve warehouse-wide stock availability per product and grade using the authoritative StockLedgerService.
     *
     * @param  list<int>  $productIds
     * @return array{map: array<int, array<string, float>>, failed: bool}
     */
    private function resolveWarehouseStockForProducts(int $warehouseId, array $productIds): array
    {
        if (empty($productIds)) {
            return ['map' => [], 'failed' => false];
        }

        try {
            $breakdowns = $this->stockLedgerService->availableLoadoutStockBreakdownsForProducts($productIds, $warehouseId);
            $map = [];
            foreach ($breakdowns as $pId => $grades) {
                $map[(int) $pId] = [
                    'A' => round((float) ($grades['A']['grade_stock'] ?? 0.0), 3),
                    'B' => round((float) ($grades['B']['grade_stock'] ?? 0.0), 3),
                    'C' => round((float) ($grades['C']['grade_stock'] ?? 0.0), 3),
                    'U' => round((float) ($grades['U']['grade_stock'] ?? 0.0), 3),
                ];
            }

            return ['map' => $map, 'failed' => false];
        } catch (\Throwable $e) {
            Log::warning('CreditNoteInventorySelector: failed to resolve warehouse stock', [
                'warehouse_id' => $warehouseId,
                'product_count' => count($productIds),
                'error' => $e->getMessage(),
            ]);

            return ['map' => [], 'failed' => true];
        }
    }
}
