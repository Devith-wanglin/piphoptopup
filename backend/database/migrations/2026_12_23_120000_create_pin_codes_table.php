<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pin_codes', function (Blueprint $table): void {
            $table->id();
            $table->text('code');
            // The encrypted code is different every time, so only a hash can find a code that was added twice.
            $table->char('code_hash', 64)->unique();
            $table->decimal('value_usd', 8, 2);
            $table->enum('status', ['available', 'reserved', 'used', 'void'])->default('available');
            $table->foreignId('order_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'value_usd']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pin_codes');
    }
};
