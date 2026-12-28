<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_products', function (Blueprint $table): void {
            // StockStatus of the last check, and why.
            $table->string('stock_status', 20)->default('UNKNOWN')->index();
            $table->string('stock_reason', 40)->nullable();
            // Only for a supplier that really gives a number. After a failed check, these are still the last good values.
            $table->unsignedBigInteger('quantity')->nullable();
            $table->unsignedBigInteger('max_per_order')->nullable();
            // For a shared pool, the price of 1,000 units.
            $table->decimal('cost_usd', 10, 4)->nullable();
            // The last good answer, and the last question.
            $table->timestamp('observed_at')->nullable();
            $table->timestamp('attempted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('supplier_products', function (Blueprint $table): void {
            $table->dropIndex(['stock_status']);
            $table->dropColumn(['stock_status', 'stock_reason', 'quantity', 'max_per_order', 'cost_usd', 'observed_at', 'attempted_at']);
        });
    }
};
