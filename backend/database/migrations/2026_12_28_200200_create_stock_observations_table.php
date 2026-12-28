<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only changes, see StockSyncService. A row for every check would be thousands per day.
        Schema::create('stock_observations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_sync_run_id')->nullable()->constrained()->nullOnDelete();
            // What has changed: status, cost or quantity.
            $table->string('kind', 20);
            $table->string('previous_status', 20);
            $table->string('stock_status', 20);
            $table->string('stock_reason', 40)->nullable();
            $table->unsignedBigInteger('quantity')->nullable();
            $table->decimal('cost_usd', 10, 4)->nullable();
            $table->timestamp('observed_at');

            $table->index(['supplier_product_id', 'observed_at']);
            $table->index('observed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_observations');
    }
};
