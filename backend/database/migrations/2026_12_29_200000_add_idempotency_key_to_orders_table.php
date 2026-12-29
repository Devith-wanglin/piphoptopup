<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The key that a browser sends with a new order, so a repeated request never makes a second order. The index serves the
 * order list of a customer. `user_id` is as old as the table, and is only added where it is missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'user_id')) {
                $table->foreignId('user_id')->nullable()->after('order_number')->index()->constrained()->nullOnDelete();
            }

            if (! Schema::hasColumn('orders', 'idempotency_key')) {
                $table->string('idempotency_key', 64)->nullable()->unique()->after('order_number');
            }

            if (! Schema::hasIndex('orders', ['user_id', 'created_at'])) {
                $table->index(['user_id', 'created_at']);
            }
        });
    }

    /**
     * `user_id` stays, because it is not from this migration. Its foreign key keeps using its own index.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
    }
};
