<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            // As the supplier writes it: "mlbb:86" at Topix, "instant_transfer" at LimbLox.
            $table->string('product_code');
            // One stock for all amounts and for all customers of the supplier. It is never a number of packages.
            $table->boolean('is_shared_pool')->default(false);
            $table->timestamps();

            $table->unique(['supplier_id', 'product_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_products');
    }
};
