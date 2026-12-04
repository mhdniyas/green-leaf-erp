<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('stock_allocation_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_order_item_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->date('business_date');
            $table->decimal('quantity', 12, 3);
            $table->timestamp('created_at');
            $table->timestamp('recorded_at');
            $table->string('source', 20)->default('event');
            $table->index(['shop_order_item_id', 'created_at', 'id'], 'stock_allocation_item_history_idx');
            $table->index(['product_id', 'business_date', 'warehouse_id'], 'stock_allocation_product_date_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_allocation_history');
    }
};
