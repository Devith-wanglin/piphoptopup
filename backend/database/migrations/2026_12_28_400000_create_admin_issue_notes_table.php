<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_issue_notes', function (Blueprint $table): void {
            $table->id();
            // Linked to an alert, an order, or both. Notes of an order issue have only order_id.
            $table->foreignId('inventory_alert_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            // note | acknowledged | resolved. Action rows keep the state of an order issue in the Action Center.
            $table->string('action', 20)->default('note');
            $table->text('body')->nullable();
            // Safe facts only: issue_type, previous/new status. No secret.
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['inventory_alert_id', 'created_at']);
            $table->index(['order_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_issue_notes');
    }
};
