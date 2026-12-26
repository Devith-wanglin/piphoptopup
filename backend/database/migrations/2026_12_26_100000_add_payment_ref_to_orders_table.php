<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The name of an order at the payment gateway. AnajakPay is asked with it, and reports payments with it. Orders from
 * before are empty: they were all paid through Bakong, which is asked with the MD5 of the QR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('payment_ref', 50)->nullable()->unique()->after('payment_method');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['payment_ref']);
            $table->dropColumn('payment_ref');
        });
    }
};
