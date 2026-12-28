<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_alerts', function (Blueprint $table): void {
            $table->id();
            // AlertType, AlertSeverity and AlertStatus
            $table->string('type', 50);
            $table->string('severity', 20);
            $table->string('status', 20)->default('OPEN');
            // Set while the alert is OPEN or ACKNOWLEDGED, and null when it ends. The unique key allows only one open
            // alert for the same problem at the same time.
            $table->string('open_key', 191)->nullable()->unique();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('supplier_product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            // Safe facts only: no key, no token, no customer data.
            $table->json('context')->nullable();
            $table->timestamp('detected_at');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_note', 500)->nullable();
            $table->timestamp('suppressed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'detected_at']);
            $table->index(['severity', 'status']);
            $table->index('type');
            $table->index('supplier_id');
            $table->index('package_id');
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_alerts');
    }
};
