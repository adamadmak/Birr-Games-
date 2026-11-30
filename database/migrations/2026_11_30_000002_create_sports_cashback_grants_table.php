<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sports_cashback_grants')) {
            return;
        }

        Schema::create('sports_cashback_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('period_key', 32);
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->decimal('real_staked', 18, 2)->default(0);
            $table->decimal('real_returned', 18, 2)->default(0);
            $table->decimal('net_loss', 18, 2)->default(0);
            $table->decimal('percent', 5, 2);
            $table->decimal('amount', 18, 2);
            $table->decimal('forfeited', 18, 2)->default(0);
            $table->string('status', 20)->default('active');
            $table->string('source', 20)->default('player');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('forfeit_reason', 60)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'period_key'], 'sports_cb_user_period_unique');
            $table->index(['status', 'expires_at'], 'sports_cb_status_expires_idx');
            $table->index('created_at', 'sports_cb_created_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sports_cashback_grants');
    }
};
