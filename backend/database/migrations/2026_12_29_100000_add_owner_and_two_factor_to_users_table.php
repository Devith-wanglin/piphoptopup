<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // Only an owner may approve manual supplier routing (decision D5).
            $table->boolean('is_owner')->default(false)->after('role');
            // Encrypted by the model cast. Null until the owner starts the 2FA setup.
            $table->text('two_factor_secret')->nullable();
            // Null until a code proved that the phone has the secret. Routing stays locked until then.
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['is_owner', 'two_factor_secret', 'two_factor_confirmed_at']);
        });
    }
};
