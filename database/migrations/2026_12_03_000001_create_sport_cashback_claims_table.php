<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sport_cashback_claims')) {
            Schema::create('sport_cashback_claims', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                // Stored as ISO date string YYYY-MM-DD for 100% cross-database uniqueness across SQLite/MySQL/Postgres.
                $table->string('period_date', 10)->index();
                $table->decimal('total_staked', 14, 2)->default(0);
                $table->decimal('total_won', 14, 2)->default(0);
                $table->decimal('total_void', 14, 2)->default(0);
                $table->decimal('net_loss', 14, 2)->default(0);
                $table->decimal('rate_pct', 5, 2)->default(10.00);
                $table->decimal('cashback_amount', 14, 2)->default(0);
                $table->string('credit_type', 20)->default('real');
                $table->string('source', 24)->default('player_claim');
                $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
                $table->timestamp('claimed_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'period_date'], 'sport_cashback_user_date_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sport_cashback_claims');
    }
};
