<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('winhouse_transactions')) {
            Schema::table('winhouse_transactions', function (Blueprint $table): void {
                $table->index('provider_transaction_id', 'wh_tx_provider_tx_id_idx');
                $table->index(['ticket_id', 'action', 'user_id'], 'wh_tx_ticket_action_user_idx');
            });
        }

        if (Schema::hasTable('winhouse_sessions')) {
            Schema::table('winhouse_sessions', function (Blueprint $table): void {
                $table->index(['user_id', 'status', 'id'], 'wh_sess_user_status_id_idx');
                $table->index(['status', 'last_activity_at'], 'wh_sess_status_activity_idx');
            });
        }

        if (Schema::hasTable('game_rounds')) {
            Schema::table('game_rounds', function (Blueprint $table): void {
                $table->index(['user_id', 'created_at', 'game'], 'gr_user_created_game_idx');
                $table->index(['user_id', 'provider', 'external_round_id'], 'gr_user_provider_ext_idx');
            });
        }

        if (Schema::hasTable('agent_orders')) {
            Schema::table('agent_orders', function (Blueprint $table): void {
                $table->index(['status', 'type', 'created_at'], 'ao_status_type_created_idx');
                $table->index(['agent_id', 'status', 'type', 'created_at'], 'ao_agent_status_type_created_idx');
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->index(['role', 'credits'], 'users_role_credits_idx');
                $table->index(['role', 'created_at'], 'users_role_created_idx');
            });
        }

        if (Schema::hasTable('wallet_transactions')) {
            Schema::table('wallet_transactions', function (Blueprint $table): void {
                $table->index(['user_id', 'status', 'amount'], 'wt_user_status_amount_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('winhouse_transactions')) {
            Schema::table('winhouse_transactions', function (Blueprint $table): void {
                $table->dropIndex('wh_tx_provider_tx_id_idx');
                $table->dropIndex('wh_tx_ticket_action_user_idx');
            });
        }

        if (Schema::hasTable('winhouse_sessions')) {
            Schema::table('winhouse_sessions', function (Blueprint $table): void {
                $table->dropIndex('wh_sess_user_status_id_idx');
                $table->dropIndex('wh_sess_status_activity_idx');
            });
        }

        if (Schema::hasTable('game_rounds')) {
            Schema::table('game_rounds', function (Blueprint $table): void {
                $table->dropIndex('gr_user_created_game_idx');
                $table->dropIndex('gr_user_provider_ext_idx');
            });
        }

        if (Schema::hasTable('agent_orders')) {
            Schema::table('agent_orders', function (Blueprint $table): void {
                $table->dropIndex('ao_status_type_created_idx');
                $table->dropIndex('ao_agent_status_type_created_idx');
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex('users_role_credits_idx');
                $table->dropIndex('users_role_created_idx');
            });
        }

        if (Schema::hasTable('wallet_transactions')) {
            Schema::table('wallet_transactions', function (Blueprint $table): void {
                $table->dropIndex('wt_user_status_amount_idx');
            });
        }
    }
};
