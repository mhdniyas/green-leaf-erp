<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInventoryEmptyBatch;
use App\Models\InventoryEmptyProcess;
use App\Repositories\Inventory\StockMovementRepository;
use App\Services\Inventory\LegacyStockMutationGuard;
use App\Services\Inventory\StockAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class EmptyInventoryController extends Controller
{
    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->hasRole('admin'), 403);
    }

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);
        $active = InventoryEmptyProcess::whereIn('status', ['pending', 'running'])->latest()->first();

        return view('admin.inventory-empty.index', ['activeProcess' => $active, 'recordCount' => $this->productIds()->count()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        LegacyStockMutationGuard::reject();
    }

    public function progress(Request $request, InventoryEmptyProcess $process): JsonResponse
    {
        $this->authorizeAdmin($request);
        $process->load('currentProduct:id,name');

        return response()->json([
            'status' => $process->status,
            'total' => $process->total_records,
            'processed' => $process->processed_records,
            'successful' => $process->successful_records,
            'failed' => $process->failed_records,
            'current_product' => $process->currentProduct?->name,
            'percent' => $process->total_records ? (int) round($process->processed_records / $process->total_records * 100) : 100,
            'is_active' => in_array($process->status, ['pending', 'running'], true),
        ]);
    }

    public function step(Request $request, InventoryEmptyProcess $process): JsonResponse
    {
        $this->authorizeAdmin($request);

        if (in_array($process->status, ['pending', 'running'], true)) {
            $batch = new ProcessInventoryEmptyBatch($process->id);
            $batch->processSingleBatch($process, app(StockAdjustmentService::class), 5);
        }

        $process->refresh()->load('currentProduct:id,name');

        return response()->json([
            'status' => $process->status,
            'total' => $process->total_records,
            'processed' => $process->processed_records,
            'successful' => $process->successful_records,
            'failed' => $process->failed_records,
            'current_product' => $process->currentProduct?->name,
            'percent' => $process->total_records ? (int) round($process->processed_records / $process->total_records * 100) : 100,
            'is_active' => in_array($process->status, ['pending', 'running'], true),
        ]);
    }

    public function cancel(Request $request, InventoryEmptyProcess $process): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);
        abort_unless(in_array($process->status, ['pending', 'running'], true), 422, 'Only active processes can be cancelled.');

        $adminName = $request->user()?->name ?? 'Admin';
        $process->update([
            'status' => 'cancelled',
            'error_message' => "Cancelled by admin {$adminName} on ".now()->toDateTimeString(),
            'completed_at' => now(),
            'current_product_id' => null,
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'status' => 'cancelled',
                'message' => 'Empty warehouse process was cancelled.',
            ]);
        }

        return redirect()->route('admin.inventory-empty.index')->with('success', 'Empty warehouse process was cancelled.');
    }

    public function retry(Request $request, InventoryEmptyProcess $process): RedirectResponse
    {
        $this->authorizeAdmin($request);

        LegacyStockMutationGuard::reject();
    }

    private function productIds(): Collection
    {
        return app(StockMovementRepository::class)
            ->currentStockByProductAndGrade()
            ->pluck('product_id')
            ->unique()
            ->values();
    }
}
