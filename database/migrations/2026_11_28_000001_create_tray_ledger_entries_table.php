<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tray_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('tray_type_id')->constrained('tray_types')->cascadeOnDelete();
            $table->string('entry_type', 32); // admin_return, balance_adjustment, reversal
            $table->date('effective_date');
            $table->integer('returned_qty')->default(0);
            $table->integer('adjustment_qty')->default(0);
            $table->integer('previous_balance')->nullable();
            $table->integer('new_balance')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->foreignId('reversed_entry_id')->nullable()->constrained('tray_ledger_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'tray_type_id', 'effective_date'], 'tray_ledger_shop_type_date_idx');
            $table->index(['shop_id', 'effective_date'], 'tray_ledger_shop_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tray_ledger_entries');
    }
};
