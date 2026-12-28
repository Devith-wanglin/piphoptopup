<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_alert_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20)->default('telegram');
            // DeliveryStatus
            $table->string('status', 20)->default('PENDING');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            // Safe text only. The token never reaches this column.
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
            $table->index('inventory_alert_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
    }
};
