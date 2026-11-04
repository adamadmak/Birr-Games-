<?php

use App\Models\Agent;
use App\Models\AgentOrder;
use App\Models\DepositBonusGrant;
use App\Models\PaymentGateway;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\DepositBonusService;

/*
 * A deposit is cash the player can take back out; the deposit bonus is extra
 * play credit on top of it. That has to hold on every way money is deposited,
 * not only when a player submits a bank reference. The agent's direct deposit
 * used to credit the cash but skip the bonus, and its "locked" choice could turn
 * a real first deposit into play-only credit that could never be withdrawn.
 */

beforeEach(function () {
    $this->setting('deposit_bonus_enabled', 1);
    $this->setting('deposit_bonus_percent', 100);
    $this->setting('deposit_bonus_max_amount', 5000);
    $this->setting('deposit_bonus_min_deposit', 100);
    $this->setting('deposit_bonus_scope', 'first');
    $this->setting('deposit_bonus_valid_days', 30);
    $this->setting('deposit_bonus_forfeit_on_withdrawal', 1);
    $this->setting('registration_email_mode', 'off');
    $this->setting('agent_min_float', 0);
});

function ddAgent(float $balance = 100000): Agent
{
    return Agent::query()->create([
        'first_name' => 'Dawit', 'last_name' => 'Agent', 'nickname' => 'Dawit',
        'phone' => '0922'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
        'password' => 'agent-pass-1', 'active' => true, 'balance' => $balance,
    ]);
}

function ddDeposit(Agent $agent, User $user, int $amount, string $status = 'withdrawable', ?string $ref = null)
{
    return test()->actingAs($agent, 'agent')->post('/agent/direct-deposit', [
        'phone' => $user->phone,
        'amount' => $amount,
        'reference' => $ref ?? 'FT'.random_int(10000000, 99999999),
        'withdrawable_status' => $status,
        'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
    ]);
}

it('pays the deposit as cash and the bonus as play-only credit on a first direct deposit', function () {
    // A new player: the welcome balance is play-only and nothing is withdrawable yet.
    $user = player(5, 0);
    $agent = ddAgent();

    ddDeposit($agent, $user, 200)->assertSessionHasNoErrors();

    $user->refresh();
    expect((float) $user->credits)->toBe(405.0)             // 5 welcome + 200 deposit + 200 bonus
        ->and((float) $user->withdrawable_balance)->toBe(200.0)   // only the deposit is cash
        ->and(DepositBonusGrant::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and((float) DepositBonusGrant::query()->first()->amount)->toBe(200.0);

    expect(WalletTransaction::query()->where('user_id', $user->id)->where('type', 'deposit')->count())->toBe(1)
        ->and(WalletTransaction::query()->where('user_id', $user->id)->where('type', 'bonus')->count())->toBe(1);
});

it('lets the player withdraw the deposit, and cancels only the bonus', function () {
    $user = player(5, 0);
    ddDeposit(ddAgent(), $user, 200)->assertSessionHasNoErrors();

    $gateway = PaymentGateway::query()->create(['name' => 'DD Bank', 'code' => 'dd-bank', 'type' => 'bank', 'supports_withdrawal' => true, 'supports_deposit' => true, 'active' => true]);

    test()->actingAs($user->fresh())->post('/player/wallet/withdrawals', [
        'amount' => 200,
        'payment_gateway_id' => $gateway->id,
        'account_name' => 'Player One',
        'account_number' => '0911000001',
        'acknowledge_bonus_forfeit' => 1,
    ])->assertSessionHasNoErrors();

    $user->refresh();
    expect((float) $user->withdrawable_balance)->toBe(0.0)    // the whole deposit left
        ->and((float) $user->credits)->toBe(5.0);              // the welcome balance remains; the bonus was cancelled

    expect(AgentOrder::query()->where('type', 'withdrawal')->where('user_id', $user->id)->value('amount'))->toEqual(200);
});

it('pays the bonus once: a second direct deposit is not a first deposit', function () {
    $user = player(0, 0);
    $agent = ddAgent();

    ddDeposit($agent, $user, 200)->assertSessionHasNoErrors();
    ddDeposit($agent, $user->fresh(), 300)->assertSessionHasNoErrors();

    $user->refresh();
    expect((float) $user->withdrawable_balance)->toBe(500.0)
        ->and((float) $user->credits)->toBe(700.0)             // 500 cash + one 200 bonus
        ->and(DepositBonusGrant::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('does not pay a second first-deposit bonus after a direct deposit', function () {
    // A direct deposit counts as the first deposit: a bank-approved one after it earns nothing.
    $user = player(0, 0);
    ddDeposit(ddAgent(), $user, 200)->assertSessionHasNoErrors();

    $order = AgentOrder::query()->create(['user_id' => $user->id, 'type' => 'deposit', 'amount' => 400, 'status' => 'success', 'reference' => 'DEP-LATER']);

    expect(app(DepositBonusService::class)->quote($user->fresh(), 400, $order->id))->toBe(0.0);
});

it('keeps a play-only top-up out of the deposit bonus and out of "first deposit"', function () {
    // "Locked" is how an agent hands out free play credit. It is not a deposit:
    // it earns no bonus, and it must not use up the player's first-deposit offer.
    $user = player(0, 0);
    $agent = ddAgent();

    ddDeposit($agent, $user, 100, 'locked')->assertSessionHasNoErrors();

    $user->refresh();
    expect((float) $user->credits)->toBe(100.0)
        ->and((float) $user->withdrawable_balance)->toBe(0.0)
        ->and(DepositBonusGrant::query()->count())->toBe(0);

    expect(app(DepositBonusService::class)->quote($user, 200))->toBe(200.0);   // still entitled to the first-deposit bonus
});

it('does nothing extra when the deposit bonus is off', function () {
    $this->setting('deposit_bonus_enabled', 0);
    $user = player(0, 0);

    ddDeposit(ddAgent(), $user, 200)->assertSessionHasNoErrors();

    $user->refresh();
    expect((float) $user->credits)->toBe(200.0)
        ->and((float) $user->withdrawable_balance)->toBe(200.0)
        ->and(DepositBonusGrant::query()->count())->toBe(0);
});

it('tells the agent when a bonus was added', function () {
    $user = player(0, 0);

    ddDeposit(ddAgent(), $user, 200)->assertSessionHas('agent_status', fn ($status) => str_contains($status, 'bonus'));
});
