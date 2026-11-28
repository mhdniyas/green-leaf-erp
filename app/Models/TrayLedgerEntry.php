<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TrayLedgerEntry extends Model
{
    use HasFactory;

    public const TYPE_ADMIN_RETURN = 'admin_return';

    public const TYPE_BALANCE_ADJUSTMENT = 'balance_adjustment';

    public const TYPE_REVERSAL = 'reversal';

    protected $fillable = [
        'shop_id',
        'tray_type_id',
        'entry_type',
        'effective_date',
        'returned_qty',
        'adjustment_qty',
        'previous_balance',
        'new_balance',
        'reason',
        'idempotency_key',
        'reversed_entry_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'tray_type_id' => 'integer',
            'effective_date' => 'date:Y-m-d',
            'returned_qty' => 'integer',
            'adjustment_qty' => 'integer',
            'previous_balance' => 'integer',
            'new_balance' => 'integer',
            'reversed_entry_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function trayType(): BelongsTo
    {
        return $this->belongsTo(TrayType::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_entry_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversed_entry_id');
    }
}
