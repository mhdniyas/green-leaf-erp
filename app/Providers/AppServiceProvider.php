<?php

namespace App\Providers;

use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DailyPriceApproval;
use App\Models\DailyPricePublication;
use App\Models\DailyProductPrice;
use App\Models\DailyProductPriceRevision;
use App\Models\GoodsReceived;
use App\Models\GoodsReceivedItem;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseGradePrice;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaserCart;
use App\Models\PurchaserCartItem;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\Shop;
use App\Models\ShopInvoice;
use App\Models\ShopInvoiceItem;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\StockAdjustment;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseCreditNote;
use App\Models\WastageEntry;
use App\Observers\PurchaserCacheInvalidationObserver;
use App\Observers\StockAllocationHistoryObserver;
use App\Observers\UserObserver;
use App\Policies\CustomerPolicy;
use App\Policies\GoodsReceivedPolicy;
use App\Policies\PurchaseInvoicePolicy;
use App\Policies\PurchaseOrderPolicy;
use App\Policies\SalesInvoicePolicy;
use App\Policies\SalesOrderPolicy;
use App\Policies\SupplierPolicy;
use App\Policies\UserPolicy;
use App\Policies\WarehouseCreditNotePolicy;
use App\Services\Purchasing\PurchaserBusinessDayService;
use App\Services\Purchasing\PurchaserCartBatchStateResolver;
use App\Services\Purchasing\PurchaserReadCacheService;
use App\Support\CashbookAccess;
use App\Support\WarehouseSalesCache;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(PurchaserBusinessDayService::class);
        $this->app->scoped(PurchaserCartBatchStateResolver::class);
        $this->app->scoped(PurchaserReadCacheService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Supplier::class, SupplierPolicy::class);
        Gate::policy(PurchaseOrder::class, PurchaseOrderPolicy::class);
        Gate::policy(GoodsReceived::class, GoodsReceivedPolicy::class);
        Gate::policy(PurchaseInvoice::class, PurchaseInvoicePolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(SalesOrder::class, SalesOrderPolicy::class);
        Gate::policy(SalesInvoice::class, SalesInvoicePolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(WarehouseCreditNote::class, WarehouseCreditNotePolicy::class);

        Gate::before(function (User $user, string $ability): ?bool {
            if ($user->hasRole('admin') || $user->isMainAdmin()) {
                return true;
            }

            return null;
        });

        Gate::define('cashbook.access', fn (User $user): bool => CashbookAccess::canAccessCashbook($user));
        Gate::define('cashbook.admin.access', fn (User $user): bool => CashbookAccess::canAccessCashbook($user) || $user->hasRole('shop'));

        RateLimiter::for('login', function ($request) {
            $email = Str::lower((string) $request->input('email'));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        RateLimiter::for('public-form', function ($request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        User::observe(UserObserver::class);

        $purchaserObserver = PurchaserCacheInvalidationObserver::class;
        ShopOrder::observe($purchaserObserver);
        ShopOrderItem::observe($purchaserObserver);
        ShopOrder::observe(StockAllocationHistoryObserver::class);
        ShopOrderItem::observe(StockAllocationHistoryObserver::class);
        ShopInvoice::observe($purchaserObserver);
        ShopInvoiceItem::observe($purchaserObserver);
        PurchaserCart::observe($purchaserObserver);
        PurchaserCartItem::observe($purchaserObserver);
        PurchaseInvoice::observe($purchaserObserver);
        DailyProductPrice::observe($purchaserObserver);
        DailyProductPriceRevision::observe($purchaserObserver);
        DailyPriceApproval::observe($purchaserObserver);
        DailyPricePublication::observe($purchaserObserver);
        PurchaseGradePrice::observe($purchaserObserver);
        Product::observe($purchaserObserver);
        Category::observe($purchaserObserver);
        ProductUnit::observe($purchaserObserver);
        BusinessSetting::observe($purchaserObserver);
        StockMovement::observe($purchaserObserver);
        StockBatch::observe($purchaserObserver);
        StockAdjustment::observe($purchaserObserver);
        WastageEntry::observe($purchaserObserver);
        GoodsReceived::observe($purchaserObserver);
        GoodsReceivedItem::observe($purchaserObserver);
        Warehouse::observe($purchaserObserver);

        Product::saved(fn () => WarehouseSalesCache::forgetProducts());
        Product::deleted(fn () => WarehouseSalesCache::forgetProducts());
        Warehouse::saved(fn () => WarehouseSalesCache::forgetWarehouses());
        Warehouse::deleted(fn () => WarehouseSalesCache::forgetWarehouses());
        Shop::saved(fn () => WarehouseSalesCache::forgetShops());
        Shop::deleted(fn () => WarehouseSalesCache::forgetShops());
        User::saved(fn () => WarehouseSalesCache::forgetStaff());
        User::deleted(fn () => WarehouseSalesCache::forgetStaff());
        BusinessSetting::saved(fn () => WarehouseSalesCache::forgetSettings());
        BusinessSetting::deleted(fn () => WarehouseSalesCache::forgetSettings());

        Activity::creating(function (Activity $activity): void {
            if (app()->runningInConsole() && ! app()->environment('testing')) {
                return;
            }

            $properties = $activity->properties?->toArray() ?? [];

            $activity->properties = array_merge([
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'method' => request()->method(),
                'url' => request()->fullUrl(),
            ], $properties);
        });
    }
}
