@props([
    'activeReport' => 'shop',
])

@php
    $user = auth()->user();
    $canViewReport = function (string|array|null $permission) use ($user): bool {
        if (! $user) {
            return false;
        }
        if (
            (method_exists($user, 'isMainAdmin') && $user->isMainAdmin())
            || $user->hasRole('admin')
            || $user->hasRole('super_admin')
        ) {
            return true;
        }

        if ($permission === null) {
            return false;
        }
        if (is_array($permission)) {
            foreach ($permission as $perm) {
                if ($user->can($perm)) {
                    return true;
                }
            }

            return false;
        }

        return $user->can($permission);
    };

    $items = [
        [
            'key' => 'shop',
            'label' => 'Shop Credit Note Report',
            'route' => 'admin.cashbook.reports.shops.credit-notes.report',
            'permission' => \App\Support\CashbookAccess::ReportsView,
            'icon' => 'store',
        ],
        [
            'key' => 'warehouse',
            'label' => 'Warehouse Credit Note Report',
            'route' => 'admin.cashbook.reports.warehouse.credit-notes',
            'permission' => \App\Support\CashbookAccess::WarehouseCreditNotesView,
            'icon' => 'warehouse',
        ],
        [
            'key' => 'purchase',
            'label' => 'Purchase Credit Note Report',
            'route' => 'admin.cashbook.reports.purchase.credit-notes',
            'permission' => \App\Support\CashbookAccess::ReconciliationView,
            'icon' => 'shopping-bag',
        ],
        [
            'key' => 'all',
            'label' => 'All Credit Notes Report',
            'route' => 'admin.cashbook.reports.all-credit-notes',
            'permission' => [
                \App\Support\CashbookAccess::ReportsView,
                \App\Support\CashbookAccess::WarehouseCreditNotesView,
                \App\Support\CashbookAccess::ReconciliationView,
            ],
            'icon' => 'layers',
        ],
    ];
@endphp

<nav aria-label="Credit Note Reports Switcher" class="flex flex-wrap items-center gap-1.5 rounded-2xl border border-slate-200 bg-white p-1.5 shadow-2xs">
    @foreach ($items as $item)
        @if (! $canViewReport($item['permission']))
            @continue
        @endif

        @php
            $isActive = $activeReport === $item['key'];
            $routeExists = \Illuminate\Support\Facades\Route::has($item['route']);
        @endphp

        @if ($routeExists)
            <a href="{{ route($item['route']) }}"
                class="inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 text-xs font-extrabold transition-all {{ $isActive ? 'bg-slate-900 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' }}"
                @if ($isActive) aria-current="page" @endif>
                <i data-lucide="{{ $item['icon'] }}" class="w-3.5 h-3.5 {{ $isActive ? 'text-emerald-400' : 'text-slate-400' }}"></i>
                <span>{{ $item['label'] }}</span>
            </a>
        @else
            <span class="inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 text-xs font-bold text-slate-400 bg-slate-50 cursor-not-allowed select-none"
                aria-disabled="true"
                title="Upcoming report module">
                <i data-lucide="{{ $item['icon'] }}" class="w-3.5 h-3.5 text-slate-300"></i>
                <span>{{ $item['label'] }}</span>
                <span class="rounded-full bg-slate-200/80 px-1.5 py-0.5 text-[9px] font-black uppercase tracking-wider text-slate-500">Soon</span>
            </span>
        @endif
    @endforeach
</nav>
