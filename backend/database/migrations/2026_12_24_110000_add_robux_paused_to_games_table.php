<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Only used by Roblox: an admin stops the sale of Robux for a while, and gift cards stay on sale.
     */
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table): void {
            $table->boolean('robux_paused')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table): void {
            $table->dropColumn('robux_paused');
        });
    }
};
