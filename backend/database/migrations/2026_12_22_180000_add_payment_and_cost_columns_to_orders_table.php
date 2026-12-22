<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->decimal('cost_price_snapshot', 10, 2)->nullable()->after('amount_khr');
            $table->text('qr_string')->nullable()->after('payment_method');
            $table->string('qr_image_url')->nullable()->after('qr_string');
            $table->timestamp('expires_at')->nullable()->after('qr_image_url');
            $table->string('failure_reason', 50)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['cost_price_snapshot', 'qr_string', 'qr_image_url', 'expires_at', 'failure_reason']);
        });
    }
};
