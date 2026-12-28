<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_sync_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            // One run is one request: a price list of Topix, or the pool of LimbLox.
            $table->string('scope', 50);
            // Supplier and scope while the run is waiting or running. So the database allows only one at a time.
            $table->string('active_key', 80)->nullable()->unique();
            // Null for the scheduler.
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            // SyncRunStatus
            $table->string('status', 20);
            $table->string('error_category', 40)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->unsignedInteger('products_seen')->nullable();
            $table->unsignedInteger('products_changed')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['supplier_id', 'scope', 'status']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_sync_runs');
    }
};
