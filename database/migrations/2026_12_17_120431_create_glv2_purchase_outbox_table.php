<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('glv2_purchase_outbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('source_uuid');
            $table->unsignedInteger('revision');
            $table->text('snapshot');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->uuid('lease')->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('result', 48)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['source_uuid', 'revision']);
            $table->index(['status', 'available_at', 'id']);
        });
    }

    public function down(): void
    {
        if (! DB::table('glv2_purchase_outbox')->exists()) {
            Schema::dropIfExists('glv2_purchase_outbox');
        } else {
            throw new RuntimeException('Disabling purchase synchronization preserves its audit history.');
        }
    }
};
