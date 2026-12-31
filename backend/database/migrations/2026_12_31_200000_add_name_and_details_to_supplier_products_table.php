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
            // Only for a supplier whose product codes say nothing, such as the numbers of GameCore: its name of the product, and
            // what GameCoreCatalog::describe() has read from it.
            $table->string('name')->nullable()->after('product_code');
            $table->json('details')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_products', fn (Blueprint $table) => $table->dropColumn(['name', 'details']));
    }
};
