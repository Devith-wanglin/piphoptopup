<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fulfillment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->index()->constrained()->restrictOnDelete();
            $table->string('method');
            $table->enum('status', ['success', 'failed']);
            $table->text('error_message')->nullable();
            $table->decimal('cost_usd', 10, 2)->nullable();
            $table->string('supplier_ref')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fulfillment_attempts');
    }
};
