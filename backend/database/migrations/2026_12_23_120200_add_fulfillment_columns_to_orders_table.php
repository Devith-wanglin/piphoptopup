<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array COLUMNS = ['fulfillment_method', 'fulfillment_supplier', 'fulfillment_ref', 'age_verified'];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('fulfillment_method')->nullable();
            $table->string('fulfillment_supplier')->nullable();
            $table->string('fulfillment_ref')->nullable();
            $table->boolean('age_verified')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
