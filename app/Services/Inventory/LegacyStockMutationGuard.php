<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\GoodsReceived;
use App\Models\GoodsReceivedItem;
use App\Models\ProductUnit;
use App\Models\StockBatch;
use Illuminate\Validation\ValidationException;

final class LegacyStockMutationGuard
{
    public const MESSAGE = 'This stock-changing workflow is retired. Use Update Qty, warehouse receiving/loadout, grade stock, a credit note, or warehouse/direct sales.';

    public static function reject(): never
    {
        throw ValidationException::withMessages(['inventory' => self::MESSAGE]);
    }

    /** Call inside the receipt transaction so confirmation cannot race the edit. */
    public static function hasConfirmedReceipt(GoodsReceived $receipt): bool
    {
        $batches = $receipt->stockBatches()->lockForUpdate()->get(['id', 'warehouse_receive_pending']);

        return $batches->contains(fn (StockBatch $batch): bool => ! $batch->warehouse_receive_pending);
    }

    public static function assertUnreceived(GoodsReceived $receipt): void
    {
        if (self::hasConfirmedReceipt($receipt)) {
            self::reject();
        }
    }

    /** @param array<string, mixed> $input */
    public static function assertSameReceiptItem(?GoodsReceivedItem $item, array $input): void
    {
        if ($item === null
            || (int) ($input['product_id'] ?? 0) !== (int) $item->product_id
            || ! is_numeric($input['received_qty'] ?? null)
            || ! is_finite((float) $input['received_qty'])
            || abs((float) $input['received_qty'] - (float) $item->received_qty) > 0.0001
            || ProductUnit::normalizeUnit((string) ($input['received_unit'] ?? $item->received_unit)) !== ProductUnit::normalizeUnit((string) $item->received_unit)) {
            self::reject();
        }
    }
}
