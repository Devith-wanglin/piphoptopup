<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the admin got the Telegram message about the payment, and the one about the result of the delivery. Orders from
 * before stay empty, and get no message about what has already happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('telegram_notified_at')->nullable()->after('completed_at');
            $table->timestamp('telegram_fulfillment_notified_at')->nullable()->after('telegram_notified_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['telegram_notified_at', 'telegram_fulfillment_notified_at']);
        });
    }
};
