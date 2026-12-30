<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_products', function (Blueprint $table): void {
            // For the shared stock of a Robux route: an admin has stopped its sale. The route Instant Transfer uses
            // games.robux_paused instead.
            $table->boolean('is_paused')->default(false);
        });

        Schema::table('suppliers', function (Blueprint $table): void {
            $table->decimal('balance_usd', 12, 4)->nullable();
            $table->timestamp('balance_checked_at')->nullable();
            // Below it, the admin gets an alert. Null means the limit of the settings.
            $table->decimal('low_balance_usd', 10, 2)->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            // The gamepass of the customer that a seller buys, for the route Gamepass.
            $table->unsignedBigInteger('gamepass_id')->nullable()->index()->after('roblox_user_id');
        });

        // Not from a package, so that the admin sees the stock and the price of a route before it is sold.
        $limblox = DB::table('suppliers')->where('code', 'limblox')->value('id');
        DB::table('supplier_products')->insertOrIgnore(array_map(fn (string $route): array => [
            'supplier_id' => $limblox,
            'product_code' => $route,
            'is_shared_pool' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], ['instant_transfer', 'group_payout', 'gamepass']));
        // The owner starts the sale after the prices are set. The rows can be older than this column, after a rollback.
        DB::table('supplier_products')->whereIn('product_code', ['group_payout', 'gamepass'])->update(['is_paused' => true]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['gamepass_id']);
            $table->dropColumn('gamepass_id');
        });
        Schema::table('suppliers', fn (Blueprint $table) => $table->dropColumn(['balance_usd', 'balance_checked_at', 'low_balance_usd']));
        // The stock of the routes stays, because packages may already use it.
        Schema::table('supplier_products', fn (Blueprint $table) => $table->dropColumn('is_paused'));
    }
};
