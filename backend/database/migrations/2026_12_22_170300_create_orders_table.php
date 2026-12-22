<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('order_number')->unique();
            $table->foreignId('user_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->foreignId('game_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('package_id')->index()->constrained()->restrictOnDelete();
            $table->string('player_id');
            $table->string('zone_id')->nullable();
            $table->string('player_name');
            $table->decimal('amount_usd', 10, 2);
            $table->unsignedInteger('amount_khr');
            $table->string('payment_method');
            $table->enum('status', [
                'pending_payment',
                'paid',
                'processing',
                'completed',
                'manual_review',
                'failed',
            ])->default('pending_payment')->index();
            $table->string('supplier_ref')->nullable();
            $table->text('delivered_pin')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
