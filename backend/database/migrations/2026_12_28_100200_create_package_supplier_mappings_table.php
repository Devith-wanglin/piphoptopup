<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_supplier_mappings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_product_id')->constrained()->restrictOnDelete();
            // How much one sale takes from a shared pool, such as 100 Robux. Null for a product with a stock of its own.
            $table->unsignedInteger('pool_units')->nullable();
            // MappingState
            $table->string('state', 20)->default('unverified');
            $table->string('region', 50)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->unique(['package_id', 'supplier_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_supplier_mappings');
    }
};
