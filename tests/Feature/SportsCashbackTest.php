<?php

use App\Models\PlatformSetting;
use App\Models\SportCashbackClaim;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WinhouseTransaction;
use App\Services\SportsCashbackService;
use App\Services\WalletReconciliationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

function recordSportsTx(User $user, string $action, string $ticketId, float $amount, Carbon $at, array $metadata = []): WinhouseTransaction
{
    $tx = WinhouseTransaction::create([
        'provider_transaction_id' => $action.'-'.$ticketId.'-'.uniqid(),
        'action' => $action,
        'user_id' => $user->id,
        'ticket_id' => $ticketId,
        'amount' => $amount,
        'currency' => 'ETB',
        'response_balance' => (float) $user->credits,
        'payload_hash' => hash('sha256', $action.'-'.$ticketId.'-'.uniqid()),
        'metadata' => $metadata,
    ]);
    $tx->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

    return $tx;
}

it('uses 10% daily cashback defaults and credits real withdrawable balance with ledger parity', function () {
    $service = app(SportsCashbackService::class);
    $cfg = $service->config();

    expect($cfg['enabled'])->toBeTrue();
    expect($cfg['rate_pct'])->toBe(10.0);
    expect($cfg['min_net_loss'])->toBe(200.0);
    expect($cfg['max_payout'])->toBe(2000.0);
    expect($cfg['credit_as_real'])->toBeTrue();
    expect($cfg['claim_window_days'])->toBe(7);

    $user = player(credits: 500, withdrawable: 500);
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
    // Settled bets: 1,000 + 500 = 1,500; won 200; void 100 -> net loss 1,200 -> 10% = 120 ETB
    recordSportsTx($user, 'bet', 'T1', 1000, $yesterday);
    recordSportsTx($user, 'bet', 'T2', 500, $yesterday);
    recordSportsTx($user, 'win', 'T2', 200, $yesterday->copy()->addHour());
    recordSportsTx($user, 'void', 'T1', 100, $yesterday->copy()->addHours(2));
    // Open bet explicitly flagged open in callback metadata must be excluded
    recordSportsTx($user, 'bet', 'T3', 1000, $yesterday, ['callback' => ['status' => 'open']]);

    $this->actingAs($user)
        ->post(route('sports-cashback.claim'), ['period_date' => $yesterday->toDateString()])
        ->assertRedirect()
        ->assertSessionHas('status');

    $user->refresh();
    expect((float) $user->credits)->toBe(620.0);
    expect((float) $user->withdrawable_balance)->toBe(620.0);

    $claim = SportCashbackClaim::query()->where('user_id', $user->id)->first();
    expect($claim)->not->toBeNull();
    expect((float) $claim->net_loss)->toBe(1200.0);
    expect((float) $claim->cashback_amount)->toBe(120.0);
    expect($claim->isRealBalance())->toBeTrue();

    // Ledger parity check via WalletReconciliationService
    $reconcile = app(WalletReconciliationService::class)->inspect();
    expect($reconcile['balance_mismatches'])->toBeEmpty();
    expect($reconcile['invalid_withdrawable'])->toBeEmpty();

    // Idempotency: claiming the same day twice is refused
    $this->actingAs($user)
        ->post(route('sports-cashback.claim'), ['period_date' => $yesterday->toDateString()])
        ->assertSessionHasErrors('cashback');

    expect((float) $user->fresh()->credits)->toBe(620.0);
    expect(SportCashbackClaim::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('rejects open-day claims and excludes agent shop counter accounts', function () {
    $player = player(credits: 1000, withdrawable: 1000);
    $shop = player(credits: 1000, withdrawable: 1000, attributes: ['member_type' => 'shop', 'username' => 'shop_agent_1']);

    $today = now();
    $yesterday = now()->subDay()->setTime(12, 0);

    recordSportsTx($player, 'bet', 'TODAY1', 500, $today);
    recordSportsTx($shop, 'bet', 'SHOP1', 500, $yesterday);

    $service = app(SportsCashbackService::class);

    // Open-day (today) claim must throw ValidationException
    expect(fn () => $service->claimForDate($player, $today))
        ->toThrow(ValidationException::class);

    // Shop counter account must never appear in eligible preview or be claimable
    $preview = $service->eligibleSummaryForDate($yesterday->copy()->startOfDay());
    $candidateIds = array_map(fn (array $c) => $c['user']->id, $preview['candidates']);
    expect($candidateIds)->not->toContain($shop->id);

    expect(fn () => $service->claimForDate($shop, $yesterday))
        ->toThrow(ValidationException::class);
    expect((float) $shop->fresh()->credits)->toBe(1000.0);
});

it('enforces min loss, daily cap, bonus-only batch payout, and artisan command idempotency', function () {
    $this->setting('sport_cashback_real_balance', '0');

    $highRoller = player(credits: 0, withdrawable: 0);
    $lowLoss = player(credits: 0, withdrawable: 0);
    $superAdmin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'admin_role' => User::ADMIN_ROLE_SUPER,
        'active' => true,
    ]);

    $yesterday = now()->subDay()->setTime(15, 0);
    // 25,000 loss -> 10% = 2,500 -> capped at 2,000 ETB
    recordSportsTx($highRoller, 'bet', 'HIGH1', 25000, $yesterday);
    // 150 loss -> below 200 ETB threshold -> ineligible
    recordSportsTx($lowLoss, 'bet', 'LOW1', 150, $yesterday);

    $service = app(SportsCashbackService::class);
    $batch = $service->issueBatchForDate($yesterday->copy()->startOfDay(), SportCashbackClaim::SOURCE_ADMIN_BATCH, $superAdmin);

    expect($batch['issued_count'])->toBe(1);
    expect($batch['total_paid'])->toBe(2000.0);

    $highRoller->refresh();
    expect((float) $highRoller->credits)->toBe(2000.0);
    expect((float) $highRoller->withdrawable_balance)->toBe(0.0);
    expect((float) $lowLoss->fresh()->credits)->toBe(0.0);

    $claim = SportCashbackClaim::query()->where('user_id', $highRoller->id)->first();
    expect($claim)->not->toBeNull();
    expect($claim->isRealBalance())->toBeFalse();
    expect($claim->source)->toBe(SportCashbackClaim::SOURCE_ADMIN_BATCH);
    expect((int) $claim->issued_by_user_id)->toBe($superAdmin->id);

    // Artisan command on already-settled date is idempotent (0 new payouts)
    $exitCode = Artisan::call('sports:issue-cashback', ['--date' => $yesterday->toDateString()]);
    expect($exitCode)->toBe(0);
    expect(Artisan::output())->toContain('issued to 0 player(s)');
});

it('renders player hub, sportsbook cashback bar, promotions card, and enforces admin RBAC', function () {
    $player = player(credits: 100, withdrawable: 100);
    $superAdmin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'admin_role' => User::ADMIN_ROLE_SUPER,
        'active' => true,
    ]);
    $supportAdmin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'admin_role' => User::ADMIN_ROLE_SUPPORT,
        'active' => true,
    ]);

    // Guest player hub
    $this->get(route('sports-cashback.index'))
        ->assertOk()
        ->assertSee('Lose on Sports?')
        ->assertSee('አማርኛ')
        ->assertSee('Cashback Calculator');

    // Authenticated player hub
    $this->actingAs($player)
        ->get(route('sports-cashback.index'))
        ->assertOk()
        ->assertSee("Today's Live Sports Progress", escape: false)
        ->assertSee('Your Sports Cashback History');

    // Promotions card & sportsbook top banner bar
    $this->get(route('promotions'))
        ->assertOk()
        ->assertSee('Sport CashBack 10% Daily');

    $this->get(route('sportsbook'))
        ->assertOk()
        ->assertSee('10% DAILY CASHBACK');

    // Admin settlement desk RBAC
    $this->actingAs($superAdmin)
        ->get(route('admin.sports-cashback.index'))
        ->assertOk()
        ->assertSee('Daily Sports Cashback');

    $this->actingAs($supportAdmin)
        ->get(route('admin.sports-cashback.index'))
        ->assertForbidden();

    // Update rules from Admin settlement desk
    $this->actingAs($superAdmin)
        ->put(route('admin.sports-cashback.update'), [
            'sport_cashback_enabled' => '1',
            'sport_cashback_real_balance' => '0',
            'sport_cashback_rate_pct' => '12.5',
            'sport_cashback_min_loss' => '250',
            'sport_cashback_max_payout' => '3000',
            'sport_cashback_claim_days' => '10',
        ])
        ->assertRedirect();

    $cfg = app(SportsCashbackService::class)->config();
    expect($cfg['enabled'])->toBeTrue();
    expect($cfg['credit_as_real'])->toBeFalse();
    expect($cfg['rate_pct'])->toBe(12.5);
    expect($cfg['min_net_loss'])->toBe(250.0);
    expect($cfg['max_payout'])->toBe(3000.0);
    expect($cfg['claim_window_days'])->toBe(10);

    // Unified Configuration → Sports Cashback tab works too
    $this->actingAs($superAdmin)
        ->get(route('admin.settings.index', ['tab' => 'cashback']))
        ->assertOk()
        ->assertSee('Daily Sports Cashback');
});

it('survives a missing sport_cashback_claims table gracefully', function () {
    Schema::dropIfExists('sport_cashback_claims');
    SportsCashbackService::resetTableCheck();

    $user = player(credits: 100, withdrawable: 100);
    $service = app(SportsCashbackService::class);

    expect($service->hasSchema())->toBeFalse();
    $summary = $service->summaryFor($user);
    expect($summary['has_schema'])->toBeFalse();
    expect($summary['claimable_days'])->toBe([]);
});
