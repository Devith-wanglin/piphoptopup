<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->uuid('public_token')->nullable()->after('order_number');
        });

        DB::table('orders')->whereNull('public_token')->select('id')->chunkById(500, function (Collection $orders): void {
            foreach ($orders as $order) {
                DB::table('orders')->where('id', $order->id)->update(['public_token' => (string) Str::uuid()]);
            }
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->uuid('public_token')->nullable(false)->change();
            $table->unique('public_token');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['public_token']);
            $table->dropColumn('public_token');
        });
    }
};
