<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            // The name that we gave to the order at the supplier. The supplier sends it back in its webhook.
            $table->string('fulfillment_request_ref', 100)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['fulfillment_request_ref']);
            $table->dropColumn('fulfillment_request_ref');
        });
    }
};
