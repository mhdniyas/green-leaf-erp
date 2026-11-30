<?php

declare(strict_types=1);

namespace App\Services\CreditNotes;

use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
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
use App\Services\Pricing\ApprovedDailyPriceResolver;
use App\Support\CashbookAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        'stock',
    ];

    public function __construct(
        private readonly ApprovedDailyPriceResolver $dailyPriceResolver,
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
        $this->authorizeAndResolveContext($user, $module, $context);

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
        $warehouseId = ! empty($context['warehouse_id']) ? (int) $context['warehouse_id'] : null;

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
            ->select([
                'products.id',
                'products.public_uuid',
                'products.name',
                'products.sku',
                'products.unit',
                'products.category_id',
                'categories.name as category_name',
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

        $stockMap = [];
        if ($showStock && $warehouseId !== null) {
            $stockMap = $this->computeWarehouseStockMap($warehouseId);
        }

        // If sorting by stock or filtering to in-stock only, we resolve stock across the filtered eligible set
        if ($showStock && ($sortBy === 'stock' || $stockFilter === 'in_stock')) {
            $allRows = (clone $baseQuery)->get();
            $enriched = $allRows->map(function (Product $product) use ($stockMap): array {
                $stock = $this->computeProductWarehouseStock($stockMap[(int) $product->id] ?? []);

                return [
                    'model' => $product,
                    'stock' => $stock['total'],
                    'grade_stock' => $stock['grades'],
                ];
            });

            if ($stockFilter === 'in_stock') {
                $enriched = $enriched->filter(fn (array $row): bool => $row['stock'] > 0.0001)->values();
            }

            if ($sortBy === 'stock') {
                $enriched = $enriched->sort(function (array $a, array $b) use ($sortDir): int {
                    $cmp = $a['stock'] <=> $b['stock'];
                    if ($cmp === 0) {
                        $cmp = (int) $a['model']->id <=> (int) $b['model']->id;
                    }

                    return $sortDir === 'desc' ? -$cmp : $cmp;
                })->values();
            } else {
                // Re-apply SQL-equivalent sort in memory when in_stock filtered
                $enriched = $this->sortEnrichedCollection($enriched, $sortBy, $sortDir);
            }

            $total = $enriched->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min($page, $lastPage);
            $slice = $enriched->forPage($page, $perPage)->values();

            $pageProductIds = $slice->map(fn (array $r): int => (int) $r['model']->id)->all();
            $unitsByProduct = $this->loadUnitsForProducts($pageProductIds);

            $items = $slice->map(function (array $row) use ($unitsByProduct, $showStock): array {
                /** @var Product $product */
                $product = $row['model'];

                return $this->serializeProductRow(
                    product: $product,
                    units: $unitsByProduct[(int) $product->id] ?? $this->defaultUnitsForProduct($product),
                    showStock: $showStock,
                    availableStock: $row['stock'],
                    gradeStock: $row['grade_stock'],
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
            ];
        }

        // Standard SQL-paginated path (fastest for default SKU sort, name, unit, category)
        $this->applySqlSorting($baseQuery, $sortBy, $sortDir);

        $paginator = $baseQuery->paginate($perPage, ['*'], 'page', $page);
        $pageModels = collect($paginator->items());
        $pageProductIds = $pageModels->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $unitsByProduct = $this->loadUnitsForProducts($pageProductIds);

        $items = $pageModels->map(function (Product $product) use ($unitsByProduct, $showStock, $stockMap): array {
            $stock = $showStock ? $this->computeProductWarehouseStock($stockMap[(int) $product->id] ?? []) : ['total' => null, 'grades' => []];

            return $this->serializeProductRow(
                product: $product,
                units: $unitsByProduct[(int) $product->id] ?? $this->defaultUnitsForProduct($product),
                showStock: $showStock,
                availableStock: $stock['total'],
                gradeStock: $stock['grades'],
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
        ];
    }

    /**
     * Validate selected product IDs server-side and build module-specific initialized line items.
     *
     * @param  array<string, mixed>  $context
     * @param  list<int>  $productIds
     * @return list<array<string, mixed>>
     */
    public function validateAndBuildAddedLines(User $user, string $module, array $context, array $productIds): array
    {
        $resolvedContext = $this->authorizeAndResolveContext($user, $module, $context);

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $productIds), fn (int $id): bool => $id > 0)));
        if (empty($cleanIds)) {
            return [];
        }

        $eligibleProducts = $this->eligibleProductsQuery($module, $resolvedContext)
            ->whereIn('products.id', $cleanIds)
            ->with('orderUnits:id,product_id,unit,label,conversion_to_base')
            ->get(['products.id', 'products.name', 'products.sku', 'products.unit'])
            ->keyBy('id');

        $orderedProducts = [];
        foreach ($cleanIds as $id) {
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
        $warehouse = Warehouse::query()->where('is_active', true)->find($warehouseId);
        if (! $warehouse) {
            throw ValidationException::withMessages(['warehouse_id' => 'Please select a valid active warehouse before opening Add from Inventory.']);
        }

        $canAccessWarehouse = $user->isMainAdmin()
            || $user->hasRole('admin')
            || $user->canAccessWarehouse((int) $warehouse->id);
        abort_unless($canAccessWarehouse, 403, 'Unauthorized warehouse access.');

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
        if ($warehouseId !== null && ! Warehouse::query()->where('is_active', true)->whereKey($warehouseId)->exists()) {
            $warehouseId = null;
        }

        $showStock = $warehouseId !== null && ($inventoryAction === 'out' || ($inventoryAction === 'damage' && $deductStockForDamage));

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
            'warehouse_id' => $warehouseId,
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
    ): array {
        return [
            'id' => (int) $product->id,
            'sku' => (string) ($product->sku ?? ''),
            'name' => (string) $product->name,
            'unit' => (string) ($product->unit ?: 'kg'),
            'category_id' => $product->category_id ? (int) $product->category_id : null,
            'category_name' => (string) ($product->category_name ?? 'Uncategorized'),
            'units' => $units,
            'show_stock' => $showStock,
            'available_stock' => $availableStock,
            'grade_stock' => $gradeStock,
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

        $lines = [];
        foreach ($products as $product) {
            $units = $this->defaultUnitsForProduct($product);
            $lines[] = [
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'product_sku' => (string) ($product->sku ?? ''),
                'grade' => ProductGrade::GradeA->value,
                'inventory_action' => $action,
                'unit' => $units[0]['unit'],
                'units' => $units,
                'quantity' => '',
                'valuation_rate' => '0',
                'notes' => '',
                'available_qty' => null,
                'loading_stock' => false,
                'stock_error' => '',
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
     * Compute warehouse-wide stock availability per product and grade in bulk SQL queries (no N+1).
     *
     * @return array<int, array<string, float>>
     */
    private function computeWarehouseStockMap(int $warehouseId): array
    {
        $map = [];

        $activeBatchIdsSub = DB::table('stock_batches')
            ->where('warehouse_id', $warehouseId)
            ->where('warehouse_receive_pending', false)
            ->whereIn('status', [BatchStatus::Sorted->value, BatchStatus::Pending->value])
            ->whereNull('deleted_at')
            ->select('id');

        $mvSub = DB::table('stock_movements')
            ->whereIn('batch_id', $activeBatchIdsSub)
            ->selectRaw(
                'batch_id, '.
                'SUM(CASE WHEN type = ? THEN quantity ELSE 0 END) as in_qty, '.
                'SUM(CASE WHEN type = ? THEN quantity ELSE 0 END) as reversal_qty, '.
                'SUM(CASE WHEN type = ? THEN quantity ELSE 0 END) as wastage_mv_qty, '.
                'SUM(CASE WHEN type IN (?, ?, ?) THEN quantity ELSE 0 END) as write_off_qty',
                [
                    StockMovementType::In->value,
                    StockMovementType::SaleReversal->value,
                    StockMovementType::Wastage->value,
                    StockMovementType::Out->value,
                    StockMovementType::Sale->value,
                    StockMovementType::Adjustment->value,
                ]
            )
            ->groupBy('batch_id');

        $sortedRows = DB::table('stock_batches as sb')
            ->leftJoinSub($mvSub, 'sm', 'sm.batch_id', '=', 'sb.id')
            ->where('sb.warehouse_id', $warehouseId)
            ->where('sb.warehouse_receive_pending', false)
            ->where('sb.status', BatchStatus::Sorted->value)
            ->whereNull('sb.deleted_at')
            ->select([
                'sb.product_id',
                'sb.purchase_grade',
                'sb.total_kg',
                DB::raw('COALESCE(sm.in_qty, 0) as in_qty'),
                DB::raw('COALESCE(sm.reversal_qty, 0) as reversal_qty'),
                DB::raw('(COALESCE(sm.write_off_qty, 0) + COALESCE(sm.wastage_mv_qty, 0)) as out_qty'),
            ])
            ->get();

        foreach ($sortedRows as $row) {
            $baseIn = (float) $row->in_qty > 0.0001
                ? ((float) $row->in_qty + (float) $row->reversal_qty)
                : ((float) $row->total_kg + (float) $row->reversal_qty);
            $qty = max(0.0, $baseIn - (float) $row->out_qty);
            if ($qty <= 0.0001) {
                continue;
            }
            $pId = (int) $row->product_id;
            $g = $this->resolveBatchGrade($row->purchase_grade);
            $map[$pId][$g] = round(($map[$pId][$g] ?? 0.0) + $qty, 3);
        }

        $wastageSub = DB::table('wastage_entries')
            ->whereIn('batch_id', $activeBatchIdsSub)
            ->selectRaw('batch_id, SUM(quantity) as wasted_qty')
            ->groupBy('batch_id');

        $pendingRows = DB::table('stock_batches as sb')
            ->leftJoinSub($mvSub, 'sm', 'sm.batch_id', '=', 'sb.id')
            ->leftJoinSub($wastageSub, 'we', 'we.batch_id', '=', 'sb.id')
            ->where('sb.warehouse_id', $warehouseId)
            ->where('sb.warehouse_receive_pending', false)
            ->where('sb.status', BatchStatus::Pending->value)
            ->where('sb.total_kg', '>', 0.0001)
            ->whereNull('sb.deleted_at')
            ->select([
                'sb.id',
                'sb.product_id',
                'sb.purchase_grade',
                'sb.total_kg',
                'sb.received_at',
                DB::raw('COALESCE(sm.write_off_qty, 0) as write_off_qty'),
                DB::raw('COALESCE(sm.wastage_mv_qty, 0) as wastage_mv_qty'),
                DB::raw('COALESCE(sm.reversal_qty, 0) as reversal_qty'),
                DB::raw('COALESCE(we.wasted_qty, 0) as wasted_qty'),
            ])
            ->get()
            ->filter(function (object $row): bool {
                $wasted = max((float) $row->wasted_qty, (float) $row->wastage_mv_qty);
                $netWriteOff = max(0.0, (float) $row->write_off_qty - (float) $row->reversal_qty);

                return ((float) $row->total_kg - $wasted - $netWriteOff) > 0.0001;
            })
            ->values();

        if ($pendingRows->isNotEmpty()) {
            $pendingProductIds = $pendingRows->pluck('product_id')->unique()->values()->all();
            $pendingDates = $pendingRows->map(fn (object $b): string => substr((string) $b->received_at, 0, 10))->unique()->values()->all();

            $allocatedByProductDate = DB::table('shop_order_items')
                ->join('shop_orders', 'shop_orders.id', '=', 'shop_order_items.shop_order_id')
                ->whereIn('shop_order_items.product_id', $pendingProductIds)
                ->whereIn(DB::raw('DATE(shop_orders.business_date)'), $pendingDates)
                ->where('shop_orders.state', 'approved')
                ->where('shop_order_items.sorting_status', 'allocated')
                ->selectRaw('shop_order_items.product_id, DATE(shop_orders.business_date) as business_date, SUM(shop_order_items.approved_qty) as approved_qty')
                ->groupBy('shop_order_items.product_id', DB::raw('DATE(shop_orders.business_date)'))
                ->get()
                ->mapWithKeys(fn ($row): array => [$row->product_id.'|'.$row->business_date => (float) $row->approved_qty]);

            $allocatedConsumed = [];
            foreach ($pendingRows->sortBy('id') as $row) {
                $wasted = max((float) $row->wasted_qty, (float) $row->wastage_mv_qty);
                $netWriteOff = max(0.0, (float) $row->write_off_qty - (float) $row->reversal_qty);
                $physicalQty = max(0.0, (float) $row->total_kg - $wasted - $netWriteOff);

                $rDate = substr((string) $row->received_at, 0, 10);
                $key = $row->product_id.'|'.$rDate;
                $remainingAlloc = max(0.0, (float) ($allocatedByProductDate[$key] ?? 0.0) - (float) ($allocatedConsumed[$key] ?? 0.0));
                $alloc = min($physicalQty, $remainingAlloc);
                $allocatedConsumed[$key] = (float) ($allocatedConsumed[$key] ?? 0.0) + $alloc;

                $transferable = max(0.0, $physicalQty - $alloc);
                if ($transferable <= 0.0001) {
                    continue;
                }

                $pId = (int) $row->product_id;
                $g = $this->resolveBatchGrade($row->purchase_grade);
                $map[$pId][$g] = round(($map[$pId][$g] ?? 0.0) + $transferable, 3);
            }
        }

        return $map;
    }

    private function resolveBatchGrade(?string $purchaseGrade): string
    {
        if ($purchaseGrade === null || trim($purchaseGrade) === '') {
            return ProductGrade::Unsorted->value;
        }

        return ProductGrade::tryResolve($purchaseGrade)?->value ?? trim($purchaseGrade);
    }
}
