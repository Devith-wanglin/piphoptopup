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
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            // The name in the settings, such as SUPPLIER_DRIVER, and in orders.fulfillment_supplier.
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });

        // Not in a seeder, because every environment needs them and nobody can add one without code.
        DB::table('suppliers')->insert(array_map(
            fn (array $supplier): array => [...$supplier, 'created_at' => now(), 'updated_at' => now()],
            [['code' => 'topix', 'name' => 'Topix'], ['code' => 'limblox', 'name' => 'LimbLox']],
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('suppliers');
    }
};
