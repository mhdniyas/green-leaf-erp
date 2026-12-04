<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CreditNotes\CreditNoteInventorySelectorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CreditNoteInventorySelectorController extends Controller
{
    private const SESSION_ACTIVE_KEY = 'credit_note_inventory_selector';

    private const SESSION_RESTORE_KEY = 'credit_note_inventory_restore';

    private const TOKEN_TTL_SECONDS = 7200;

    public function __construct(
        private readonly CreditNoteInventorySelectorService $selectorService,
    ) {}

    /**
     * Snapshot the current credit note form state into user-scoped session and return a clean selector URL.
     */
    public function prepare(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);

        $validated = $request->validate([
            'module' => ['required', 'string', Rule::in(CreditNoteInventorySelectorService::ALLOWED_MODULES)],
            'return_url' => ['required', 'string', 'max:500'],
            'context' => ['required', 'array'],
            'form_state' => ['required', 'array'],
            'existing_product_ids' => ['nullable', 'array'],
            'existing_product_ids.*' => ['integer', 'min:1'],
        ]);

        $module = (string) $validated['module'];
        $returnUrl = $this->sanitizeReturnUrl((string) $validated['return_url']);
        $context = $this->selectorService->authorizeAndResolveContext($user, $module, (array) $validated['context']);

        $token = (string) Str::uuid();
        $this->pruneExpiredEntries($request, $user);

        $sessionKey = self::SESSION_ACTIVE_KEY.".{$user->id}.{$token}";
        $request->session()->put($sessionKey, [
            'user_id' => (int) $user->id,
            'module' => $module,
            'return_url' => $returnUrl,
            'context' => $context,
            'form_state' => (array) $validated['form_state'],
            'existing_product_ids' => array_values(array_unique(array_map('intval', (array) ($validated['existing_product_ids'] ?? [])))),
            'created_at' => now()->timestamp,
        ]);

        return response()->json([
            'success' => true,
            'token' => $token,
            'redirect_url' => route('admin.cashbook.credit-notes.inventory-selector.show', ['token' => $token]),
        ]);
    }

    /**
     * Render the dedicated full-page Inventory Selector UI.
     */
    public function show(Request $request, string $token): View|RedirectResponse
    {
        $user = $this->requireUser($request);
        $entry = $this->getActiveEntry($request, $user, $token);

        if ($entry === null) {
            $restored = $this->getRestoredEntry($request, $user, $token);
            if ($restored !== null && ! empty($restored['return_url'])) {
                return redirect()
                    ->to($this->appendSelectorToken((string) $restored['return_url'], $token))
                    ->with('info', 'Inventory selection was already applied to your credit note.');
            }

            return redirect()
                ->route('admin.cashbook.index')
                ->with('error', 'Inventory selector session expired. Please open Add from Inventory from the credit note form again.');
        }

        $context = $this->selectorService->authorizeAndResolveContext(
            $user,
            (string) $entry['module'],
            (array) $entry['context'],
        );

        return view('admin.cashbook.credit-notes.inventory-selector', [
            'token' => $token,
            'module' => (string) $entry['module'],
            'context' => $context,
            'categories' => $this->selectorService->getFilterCategories(),
            'warehouses' => $context['show_stock'] ? $this->selectorService->getFilterWarehouses($user) : collect(),
            'existingProductIds' => array_values(array_map('intval', (array) ($entry['existing_product_ids'] ?? []))),
            'productsUrl' => route('admin.cashbook.credit-notes.inventory-selector.products', ['token' => $token]),
            'commitUrl' => route('admin.cashbook.credit-notes.inventory-selector.commit', ['token' => $token]),
            'cancelUrl' => route('admin.cashbook.credit-notes.inventory-selector.cancel', ['token' => $token]),
        ]);
    }

    /**
     * Server-side paginated/sorted/filtered product catalog JSON endpoint.
     */
    public function products(Request $request, string $token): JsonResponse
    {
        $user = $this->requireUser($request);
        $entry = $this->getActiveEntry($request, $user, $token);

        if ($entry === null) {
            $restored = $this->getRestoredEntry($request, $user, $token);
            if ($restored !== null && ! empty($restored['return_url'])) {
                return response()->json([
                    'success' => false,
                    'consumed' => true,
                    'return_url' => $this->appendSelectorToken((string) $restored['return_url'], $token),
                    'message' => 'This inventory selection has already been applied or cancelled.',
                ], 410);
            }

            return response()->json([
                'success' => false,
                'consumed' => false,
                'message' => 'Inventory selector session expired. Please return to the credit note form and open Add from Inventory again.',
            ], 410);
        }

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'stock_filter' => ['nullable', 'string', Rule::in(['all', 'in_stock'])],
            'sort_by' => ['nullable', 'string', Rule::in(CreditNoteInventorySelectorService::ALLOWED_SORT_COLUMNS)],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([25, 50, 100])],
            'selected_only' => ['nullable'],
            'selected_ids' => ['nullable', 'string', 'max:10000'],
        ]);

        $selectedIds = [];
        if (! empty($validated['selected_ids'])) {
            $selectedIds = array_values(array_unique(array_filter(
                array_map('intval', explode(',', (string) $validated['selected_ids'])),
                fn (int $id): bool => $id > 0,
            )));
        }

        $result = $this->selectorService->queryProducts(
            user: $user,
            module: (string) $entry['module'],
            context: (array) $entry['context'],
            filters: [
                'q' => $validated['q'] ?? '',
                'category_id' => $validated['category_id'] ?? null,
                'warehouse_id' => $validated['warehouse_id'] ?? null,
                'stock_filter' => $validated['stock_filter'] ?? 'all',
                'sort_by' => $validated['sort_by'] ?? 'sku',
                'sort_dir' => $validated['sort_dir'] ?? 'asc',
                'page' => $validated['page'] ?? 1,
                'per_page' => $validated['per_page'] ?? 50,
                'selected_only' => $validated['selected_only'] ?? false,
                'selected_ids' => $selectedIds,
            ],
        );

        return response()->json(array_merge(['success' => true], $result));
    }

    /**
     * Validate selected products server-side, merge into preserved draft state, and redirect back.
     */
    public function commit(Request $request, string $token): RedirectResponse
    {
        $user = $this->requireUser($request);
        $entry = $this->getActiveEntry($request, $user, $token);

        if ($entry === null) {
            $restored = $this->getRestoredEntry($request, $user, $token);
            if ($restored !== null && ! empty($restored['return_url'])) {
                return redirect()->to($this->appendSelectorToken((string) $restored['return_url'], $token));
            }

            return redirect()
                ->route('admin.cashbook.index')
                ->with('error', 'Inventory selector session expired.');
        }

        $validated = $request->validate([
            'product_ids' => ['required', 'array', 'min:1'],
            'product_ids.*' => ['integer', 'min:1'],
        ]);

        $module = (string) $entry['module'];
        $context = (array) $entry['context'];
        $productIds = array_values(array_unique(array_map('intval', (array) $validated['product_ids'])));
        $existingProductIds = array_values(array_unique(array_map('intval', (array) ($entry['existing_product_ids'] ?? []))));

        $addedLines = $this->selectorService->validateAndBuildAddedLines(
            user: $user,
            module: $module,
            context: $context,
            productIds: $productIds,
            existingProductIds: $existingProductIds,
        );

        $formState = (array) $entry['form_state'];
        $formState = $this->mergeAddedLinesIntoFormState($module, $formState, $addedLines);

        $restoreKey = self::SESSION_RESTORE_KEY.".{$user->id}.{$token}";
        $request->session()->put($restoreKey, [
            'user_id' => (int) $user->id,
            'module' => $module,
            'return_url' => (string) $entry['return_url'],
            'form_state' => $formState,
            'added_count' => count($addedLines),
            'created_at' => now()->timestamp,
        ]);

        $request->session()->forget(self::SESSION_ACTIVE_KEY.".{$user->id}.{$token}");

        return redirect()->to($this->appendSelectorToken((string) $entry['return_url'], $token));
    }

    /**
     * Cancel selection and return to the credit note form with original unsaved state intact.
     */
    public function cancel(Request $request, string $token): RedirectResponse
    {
        $user = $this->requireUser($request);
        $entry = $this->getActiveEntry($request, $user, $token);

        if ($entry === null) {
            $restored = $this->getRestoredEntry($request, $user, $token);
            if ($restored !== null && ! empty($restored['return_url'])) {
                return redirect()->to($this->appendSelectorToken((string) $restored['return_url'], $token));
            }

            return redirect()
                ->route('admin.cashbook.index')
                ->with('error', 'Inventory selector session expired.');
        }

        $restoreKey = self::SESSION_RESTORE_KEY.".{$user->id}.{$token}";
        $request->session()->put($restoreKey, [
            'user_id' => (int) $user->id,
            'module' => (string) $entry['module'],
            'return_url' => (string) $entry['return_url'],
            'form_state' => (array) $entry['form_state'],
            'added_count' => 0,
            'created_at' => now()->timestamp,
        ]);

        $request->session()->forget(self::SESSION_ACTIVE_KEY.".{$user->id}.{$token}");

        return redirect()->to($this->appendSelectorToken((string) $entry['return_url'], $token));
    }

    /**
     * Read and consume a restored form state for the authenticated user and expected module.
     *
     * @return array{form_state: array<string, mixed>, added_count: int}|null
     */
    public static function consumeRestoredState(Request $request, User $user, string $expectedModule): ?array
    {
        $token = trim((string) $request->query('selector_token', ''));
        if ($token === '' || ! Str::isUuid($token)) {
            return null;
        }

        $restoreKey = self::SESSION_RESTORE_KEY.".{$user->id}.{$token}";
        $data = $request->session()->get($restoreKey);
        if (! is_array($data)) {
            return null;
        }

        if ((int) ($data['user_id'] ?? 0) !== (int) $user->id || ($data['module'] ?? '') !== $expectedModule) {
            return null;
        }

        return [
            'form_state' => (array) ($data['form_state'] ?? []),
            'added_count' => (int) ($data['added_count'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $formState
     * @param  list<array<string, mixed>>  $addedLines
     * @return array<string, mixed>
     */
    private function mergeAddedLinesIntoFormState(string $module, array $formState, array $addedLines): array
    {
        if ($module === CreditNoteInventorySelectorService::MODULE_SHOP) {
            $existing = array_values((array) ($formState['lines'] ?? []));
            $formState['lines'] = array_merge($existing, $addedLines);

            return $formState;
        }

        if ($module === CreditNoteInventorySelectorService::MODULE_WAREHOUSE) {
            $existing = array_values(array_filter(
                (array) ($formState['rows'] ?? []),
                fn ($r): bool => is_array($r) && ! empty($r['product_id']),
            ));
            $formState['rows'] = array_merge($existing, $addedLines);

            return $formState;
        }

        // Purchase Credit Notes V2
        $existing = array_values(array_filter(
            (array) ($formState['items'] ?? []),
            fn ($it): bool => is_array($it) && ! empty($it['product_id']),
        ));
        $formState['items'] = array_merge($existing, $addedLines);

        return $formState;
    }

    private function requireUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Unauthorized.');

        return $user;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getActiveEntry(Request $request, User $user, string $token): ?array
    {
        if (! Str::isUuid($token)) {
            return null;
        }

        $entry = $request->session()->get(self::SESSION_ACTIVE_KEY.".{$user->id}.{$token}");
        if (! is_array($entry)) {
            return null;
        }

        if ((int) ($entry['user_id'] ?? 0) !== (int) $user->id) {
            return null;
        }

        $createdAt = (int) ($entry['created_at'] ?? 0);
        if ((now()->timestamp - $createdAt) > self::TOKEN_TTL_SECONDS) {
            $request->session()->forget(self::SESSION_ACTIVE_KEY.".{$user->id}.{$token}");

            return null;
        }

        return $entry;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getRestoredEntry(Request $request, User $user, string $token): ?array
    {
        if (! Str::isUuid($token)) {
            return null;
        }

        $data = $request->session()->get(self::SESSION_RESTORE_KEY.".{$user->id}.{$token}");
        if (! is_array($data)) {
            return null;
        }

        if ((int) ($data['user_id'] ?? 0) !== (int) $user->id) {
            return null;
        }

        $createdAt = (int) ($data['created_at'] ?? 0);
        if ((now()->timestamp - $createdAt) > self::TOKEN_TTL_SECONDS) {
            $request->session()->forget(self::SESSION_RESTORE_KEY.".{$user->id}.{$token}");

            return null;
        }

        return $data;
    }

    private function pruneExpiredEntries(Request $request, User $user): void
    {
        $now = now()->timestamp;
        foreach ([self::SESSION_ACTIVE_KEY, self::SESSION_RESTORE_KEY] as $prefix) {
            $bucket = (array) $request->session()->get("{$prefix}.{$user->id}", []);
            $filtered = array_filter(
                $bucket,
                fn ($entry): bool => is_array($entry) && ($now - (int) ($entry['created_at'] ?? 0)) <= self::TOKEN_TTL_SECONDS,
            );
            if (count($filtered) !== count($bucket)) {
                $request->session()->put("{$prefix}.{$user->id}", $filtered);
            }
        }
    }

    /**
     * Prevent open redirects by allowing only internal application paths.
     */
    private function sanitizeReturnUrl(string $url): string
    {
        $parsed = parse_url($url);
        $path = $parsed['path'] ?? '/';
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        $query = [];
        if (! empty($parsed['query'])) {
            parse_str($parsed['query'], $query);
            unset($query['selector_token']);
        }

        return $path.(empty($query) ? '' : '?'.http_build_query($query));
    }

    private function appendSelectorToken(string $returnUrl, string $token): string
    {
        $separator = str_contains($returnUrl, '?') ? '&' : '?';

        return $returnUrl.$separator.'selector_token='.urlencode($token);
    }
}
