<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_routing_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('package_supplier_mapping_id')->constrained('package_supplier_mappings')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();

            // Snapshot of the chosen verified mapping and its cost at approval. Never a secret.
            $table->string('supplier_sku');
            $table->decimal('cost_usd', 10, 4)->nullable();
            $table->string('currency', 3)->default('USD');
            $table->decimal('expected_margin_usd', 10, 2)->nullable();
            $table->json('evidence');
            // D4: why the customer agreed to the slower Robux->Topix delivery. Required for that route.
            $table->text('customer_consent_note')->nullable();

            // approved | submitted | reconciliation_required | refused | failed
            $table->string('status', 32);
            // pending | accepted | reconciliation_required | refused | failed. Null before the result.
            $table->string('outcome_code', 32)->nullable();

            // Holds order_id while this decision is active; null once finished. The unique index allows only one active
            // decision per order, also when two admins approve at the same moment.
            $table->unsignedBigInteger('active_order_id')->nullable()->unique();
            $table->timestamps();

            $table->index(['order_id', 'status']);
            $table->index(['supplier_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_routing_decisions');
    }
};
