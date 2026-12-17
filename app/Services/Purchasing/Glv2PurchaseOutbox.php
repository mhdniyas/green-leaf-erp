<?php

namespace App\Services\Purchasing;

use App\Models\PurchaseInvoice;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;

final class Glv2PurchaseOutbox
{
    public static function capture(PurchaseInvoice $invoice, bool $enroll = false): void
    {
        if (! app()->environment(['local', 'testing']) || ! config('glv2_purchases.capture')) {
            return;
        }

        if (! $invoice->purchaser_cart_id || ! $invoice->public_uuid || $invoice->shop_id) {
            return;
        }

        if (DB::transactionLevel() === 0) {
            throw new LogicException('Capture the purchase in its originating transaction.');
        }

        $prior = self::query()->where('source_uuid', $invoice->public_uuid)->orderByDesc('revision')->first();
        if ($prior === null && ! $enroll) {
            return;
        }

        $cart = $invoice->purchaserCart;
        if ($cart === null || $invoice->isGreenLeafDirectPurchase()) {
            return;
        }

        $products = $cart->relationLoaded('items') ? $cart->items->pluck('product_id') : $cart->items()->pluck('product_id');
        $cancelled = $invoice->isCancelled();
        $legacy = DB::table('journal_entries as entry')
            ->join('journal_transactions as line', 'line.journal_entry_id', '=', 'entry.id')
            ->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('entry.source_type', PurchaseInvoice::class)
            ->where('entry.source_id', $invoice->id)
            ->where('account.code', '1300')
            ->selectRaw("COALESCE(SUM(CASE WHEN line.type = 'credit' THEN line.amount ELSE -line.amount END), 0) AS paid")
            ->value('paid');

        $snapshot = [
            'purchaser' => (int) $cart->user_id,
            'vendor' => (int) $invoice->supplier_id,
            'products' => $products->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all(),
            'date' => $cart->business_date->toDateString(),
            'net' => (string) BigDecimal::of($invoice->amount)->minus($invoice->discount_amount ?? '0')->toScale(2),
            'paid' => $invoice->paid_amount ?? '0.00',
            'method' => (string) $invoice->payment_method,
            'payer' => $invoice->payment_paid_by ?? 'unknown',
            'legacy_paid' => (string) BigDecimal::of($legacy)->toScale(2),
            'cancelled' => $cancelled,
        ];

        if ($prior !== null && self::snapshot($prior) === $snapshot) {
            return;
        }

        self::query()->insert([
            'source_uuid' => $invoice->public_uuid,
            'revision' => ($prior->revision ?? 0) + 1,
            'snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)),
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function snapshot(object $event): array
    {
        return json_decode(Crypt::decryptString($event->snapshot), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function query(): Builder
    {
        return DB::table('glv2_purchase_outbox');
    }
}
