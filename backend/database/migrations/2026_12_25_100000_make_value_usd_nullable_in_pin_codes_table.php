<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A gift card from Topix has a value in Robux and none in USD.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pin_codes', function (Blueprint $table): void {
            $table->decimal('value_usd', 8, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('pin_codes')->whereNull('value_usd')->update(['value_usd' => 0]);

        Schema::table('pin_codes', function (Blueprint $table): void {
            $table->decimal('value_usd', 8, 2)->nullable(false)->change();
        });
    }
};
