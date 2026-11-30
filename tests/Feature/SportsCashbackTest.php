<?php

use App\Models\SportsCashbackGrant;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WinhouseTransaction;
use App\Services\SportsCashbackService;
use App\Services\WalletReconciliationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

function enableCashback(array $overrides = []): void
{
    $defaults = [
        'winhouse_iframe_key' => 'test_iframe_key',
        'winhouse_api_key' => 'test_api_key',
        'sports_cashback_enabled' => '1',
        'sports_cashback_period' => 'daily',
        'sports_cashback_percent' => '10',
        'sports_cashback_min_loss' => '100',
        'sports_cashback_max_amount' => '5000',
        'sports_cashback_daily_budget' => '0',
        'sports_cashback_valid_days' => '7',
        'sports_cashback_auto_payout' => '0',
    ];

    foreach (array_merge($defaults, $overrides) as $key => $val) {
        \App\Models\PlatformSetting::query()->updateOrCreate(['key' => $key], ['value' => (string) $val]);
    }
    \App\Models\PlatformSetting::flushValueCache();
}

function recordBet(User $user, string $ticketId, float $amount, float $withdrawableDebit, Carbon $at): WinhouseTransaction
{
    $tx = WinhouseTransaction::create([
        'provider_transaction_id' => 'bet-'.$ticketId.'-'.uniqid(),
        'action' => 'bet',
        'user_id' => $user->id,
        'ticket_id' => $ticketId,
        'amount' => $amount,
        'currency' => 'ETB',
        'response_balance' => (float) $user->credits,
        'payload_hash' => hash('sha256', $ticketId),
        'metadata' => ['withdrawable_debit' => $withdrawableDebit],
    ]);
    $tx->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

    return $tx;
}

function recordWin(User $user, string $ticketId, float $amount, float $bonusKept, Carbon $at): WinhouseTransaction
{
    $tx = WinhouseTransaction::create([
        'provider_transaction_id' => 'win-'.$ticketId.'-'.uniqid(),
        'action' => 'win',
        'user_id' => $user->id,
        'ticket_id' => $ticketId,
        'amount' => $amount,
        'currency' => 'ETB',
        'response_balance' => (float) $user->credits,
        'payload_hash' => hash('sha256', 'win-'.$ticketId),
        'metadata' => ['bonus_kept' => $bonusKept],
    ]);
    $tx->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

    return $tx;
}

it('calculates real-cash settled net loss and credits play-only cashback with ledger parity', function () {
    enableCashback(['sports_cashback_period' => 'daily', 'sports_cashback_percent' => '10']);

    $user = player(credits: 500, withdrawable: 500);
    // Opening balance ledger row so WalletReconciliationService sees a balanced wallet.
    WalletTransaction::create([
        'ledger_key' => 'opening-'.$user->id,
        'user_id' => $user->id,
        'type' => 'deposit',
        'amount' => 500,
        'status' => 'success',
        'method' => 'migration',
        'reason' => 'Opening balance',
        'currency' => 'ETB',
    ]);

    $yesterday = now()->subDay()->setTime(14, 0);
    // Ticket 1: 600 real-cash bet, lost
    recordBet($user, 'T1', 600, 600, $yesterday);
    // Ticket 2: 400 real-cash bet, won 200 (net loss 200)
    recordBet($user, 'T2', 400, 400, $yesterday);
    recordWin($user, 'T2', 200, 0, $yesterday->copy()->addHours(2));
    // Ticket 3: 500 pure bonus bet (withdrawable_debit = 0), lost -> must NOT count
    recordBet($user, 'T3', 500, 0, $yesterday);
    // Ticket 4: 1000 real-cash bet, still OPEN -> must NOT count
    recordBet($user, 'T4', 1000, 1000, $yesterday);

    Http::fake([
        '*/tenant/api/tickets*' => Http::response([
            'total' => 4,
            'tickets' => [
                ['ticket_id' => 'T1', 'player_id' => 'player_'.$user->id, 'status' => 'lost', 'stake' => 600, 'payout' => 0],
                ['ticket_id' => 'T2', 'player_id' => 'player_'.$user->id, 'status' => 'won', 'stake' => 400, 'payout' => 200],
                ['ticket_id' => 'T3', 'player_id' => 'player_'.$user->id, 'status' => 'lost', 'stake' => 500, 'payout' => 0],
                ['ticket_id' => 'T4', 'player_id' => 'player_'.$user->id, 'status' => 'open', 'stake' => 1000, 'payout' => 0],
            ],
        ]),
    ]);

    // Expected real-cash settled net loss: (600 + 400) - 200 = 800 ETB -> 10% = 80 ETB play-only
    $this->actingAs($user)
        ->post(route('player.sports-cashback.claim'))
        ->assertRedirect()
        ->assertSessionHas('status');

    $user->refresh();
    expect((float) $user->credits)->toBe(580.0);
    expect((float) $user->withdrawable_balance)->toBe(500.0);

    $grant = SportsCashbackGrant::query()->where('user_id', $user->id)->first();
    expect($grant)->not->toBeNull();
    expect((float) $grant->net_loss)->toBe(800.0);
    expect((float) $grant->amount)->toBe(80.0);

    // Ledger parity check via WalletReconciliationService
    $reconcile = app(WalletReconciliationService::class)->inspect();
    expect($reconcile['balance_mismatches'])->toBeEmpty();
    expect($reconcile['invalid_withdrawable'])->toBeEmpty();

    // Idempotency: claiming a second time for the same period is refused
    $this->actingAs($user)
        ->post(route('player.sports-cashback.claim'))
        ->assertRedirect()
        ->assertSessionHas('error');

    $user->refresh();
    expect((float) $user->credits)->toBe(580.0);
    expect(SportsCashbackGrant::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('excludes agent shop counter accounts from sportsbook cashback', function () {
    enableCashback();
    $shop = player(credits: 1000, withdrawable: 1000, attributes: ['member_type' => 'shop', 'username' => 'shop_agent_1']);
    recordBet($shop, 'SHOP1', 500, 500, now()->subDay()->setTime(12, 0));

    Http::fake([
        '*/tenant/api/tickets*' => Http::response([
            'total' => 1,
            'tickets' => [
                ['ticket_id' => 'SHOP1', 'player_id' => 'player_'.$shop->id, 'status' => 'lost', 'stake' => 500, 'payout' => 0],
            ],
        ]),
    ]);

    $service = app(SportsCashbackService::class);
    expect($service->summaryFor($shop))->toBeNull();
    expect($service->claim($shop, 'auto'))->toBeNull();
    expect((float) $shop->fresh()->credits)->toBe(1000.0);
});

it('respects max cap, min loss, and runs auto-payout idempotently', function () {
    enableCashback([
        'sports_cashback_percent' => '10',
        'sports_cashback_min_loss' => '200',
        'sports_cashback_max_amount' => '150',
        'sports_cashback_auto_payout' => '1',
    ]);

    $bigLoser = player(credits: 0, withdrawable: 0);
    $smallLoser = player(credits: 0, withdrawable: 0);
    $yesterday = now()->subDay()->setTime(15, 0);

    recordBet($bigLoser, 'BIG1', 3000, 3000, $yesterday); // 10% = 300 -> capped at 150
    recordBet($smallLoser, 'SM1', 150, 150, $yesterday); // below min_loss 200 -> 0

    Http::fake([
        '*/tenant/api/tickets*' => function ($request) use ($bigLoser, $smallLoser) {
            $pid = $request['player_id'] ?? '';
            if ($pid === 'player_'.$bigLoser->id) {
                return Http::response(['total' => 1, 'tickets' => [['ticket_id' => 'BIG1', 'player_id' => $pid, 'status' => 'lost', 'stake' => 3000, 'payout' => 0]]]);
            }

            return Http::response(['total' => 1, 'tickets' => [['ticket_id' => 'SM1', 'player_id' => $pid, 'status' => 'lost', 'stake' => 150, 'payout' => 0]]]);
        },
    ]);

    $service = app(SportsCashbackService::class);
    $first = $service->runAutoPayout();
    expect($first['paid'])->toBe(1);
    expect($first['total'])->toBe(150.0);
    expect((float) $bigLoser->fresh()->credits)->toBe(150.0);
    expect((float) $bigLoser->fresh()->withdrawable_balance)->toBe(0.0);
    expect((float) $smallLoser->fresh()->credits)->toBe(0.0);

    // Second run pays nobody again
    $second = $service->runAutoPayout();
    expect($second['paid'])->toBe(0);
});

it('expires overdue cashback removing only play-only credit and never withdrawable cash', function () {
    enableCashback();
    $user = player(credits: 250, withdrawable: 200); // only 50 play-only left

    $grant = SportsCashbackGrant::create([
        'user_id' => $user->id,
        'period_key' => 'daily:2026-10-01',
        'period_start' => now()->subDays(10),
        'period_end' => now()->subDays(9),
        'real_staked' => 1000,
        'real_returned' => 0,
        'net_loss' => 1000,
        'percent' => 10,
        'amount' => 100,
        'status' => SportsCashbackGrant::STATUS_ACTIVE,
        'source' => 'player',
        'expires_at' => now()->subMinute(),
    ]);

    $closed = app(SportsCashbackService::class)->expireDue();
    expect($closed)->toBe(1);

    $user->refresh();
    expect((float) $user->credits)->toBe(200.0);
    expect((float) $user->withdrawable_balance)->toBe(200.0);
    expect($grant->fresh()->status)->toBe(SportsCashbackGrant::STATUS_EXPIRED);
    expect((float) $grant->fresh()->forfeited)->toBe(50.0);
});

it('survives a missing sports_cashback_grants table gracefully', function () {
    Schema::dropIfExists('sports_cashback_grants');
    SportsCashbackService::resetTableCheck();

    $user = player(credits: 100, withdrawable: 100);
    expect(SportsCashbackService::tablesReady())->toBeFalse();
    expect(app(SportsCashbackService::class)->summaryFor($user))->toBeNull();
});

it('lets a super admin configure sportsbook cashback from the settings tab', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'admin_role' => User::ADMIN_ROLE_SUPER, 'active' => true]);

    $this->actingAs($admin)
        ->get(route('admin.settings.index', ['tab' => 'cashback']))
        ->assertOk()
        ->assertSee('Sportsbook Cashback');

    $this->actingAs($admin)
        ->put(route('admin.settings.update'), [
            'section' => 'cashback',
            'sports_cashback_enabled' => '1',
            'sports_cashback_period' => 'weekly',
            'sports_cashback_percent' => '12.5',
            'sports_cashback_min_loss' => '250',
            'sports_cashback_max_amount' => '3000',
            'sports_cashback_daily_budget' => '50000',
            'sports_cashback_valid_days' => '14',
            'sports_cashback_auto_payout' => '1',
        ])
        ->assertRedirect(route('admin.settings.index', ['tab' => 'cashback']));

    $settings = app(SportsCashbackService::class)->settings();
    expect($settings['enabled'])->toBeTrue();
    expect($settings['period'])->toBe('weekly');
    expect($settings['percent'])->toBe(12.5);
    expect($settings['min_loss'])->toBe(250.0);
    expect($settings['max_amount'])->toBe(3000.0);
    expect($settings['auto_payout'])->toBeTrue();
});
