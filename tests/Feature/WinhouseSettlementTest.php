<?php

use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WinhouseSession;
use App\Models\WinhouseTransaction;
use App\Services\WinhouseSettlement;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * A sportsbook win has to reach the wallet even when the player is not on the
 * site. A bet needs the player's open book session; a win or a refund is the
 * book settling a stake we already hold, and it arrives when the match ends.
 * An administrator can put right the rare ticket whose win never arrived, once.
 */

const ST_TOKEN = 'callback-token-for-settlement-tests-0123456789';
const ST_KEY = 'api-key-for-settlement-tests-0123456789';

beforeEach(function () {
    config([
        'services.winhouse.callback_token' => ST_TOKEN,
        'services.winhouse.api_key' => ST_KEY,
        'services.winhouse.iframe_key' => 'iframe-key-for-tests',
        'services.winhouse.mode' => 'live',
        'services.winhouse.currency' => 'ETB',
    ]);
    Sleep::fake();
});

function stSession(User $user, bool $open = true): WinhouseSession
{
    return WinhouseSession::query()->updateOrCreate(['external_session_id' => 'st-sess-'.$user->id], [
        'user_id' => $user->id, 'mode' => 'live', 'status' => 'active',
        'expires_at' => $open ? now()->addHours(2) : now()->subHour(),
    ]);
}

function stSigned(User $user, int|float $amount, string $action, string $ticket, string $transactionId): array
{
    $wire = is_float($amount) && floor($amount) !== $amount ? (string) $amount : (string) (int) $amount;
    $payload = [
        'username' => 'player_'.$user->id, 'amount' => $amount, 'action' => $action,
        'ticket_id' => $ticket, 'transaction_id' => $transactionId, 'session' => 'st-sess-'.$user->id,
    ];
    $payload['signature'] = hash_hmac('sha256', $payload['username'].$wire.$action.$ticket.$transactionId, ST_KEY);

    return $payload;
}

function stPost(array $payload)
{
    return test()->postJson('/api/integrations/winhouse/balance-change?token='.ST_TOKEN, $payload);
}

/** A player who has staked on a ticket, with the book session now closed: the win comes later. */
function stStaked(string $ticket = 'T-1', float $stake = 50, float $wallet = 100): User
{
    $user = player($wallet);
    stSession($user);
    stPost(stSigned($user, -$stake, 'bet', $ticket, 'bet-'.$ticket))->assertOk();
    stSession($user, open: false);

    return $user;
}

/** WinHouse's tickets API over one ticket, the way the tenant API answers it. */
function stFakeTicket(array $ticket): void
{
    Http::fake(function (HttpRequest $request) use ($ticket) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (preg_match('#/tenant/api/tickets/([^/]+)$#', $path, $m)) {
            return rawurldecode($m[1]) === $ticket['ticket_id'] ? Http::response(['ticket' => $ticket]) : Http::response(['error' => 'Ticket not found'], 404);
        }

        return Http::response(['total' => 1, 'tickets' => [$ticket]]);
    });
}

function stTicket(User $user, string $id, array $extra = []): array
{
    return array_merge([
        'ticket_id' => $id, 'player_id' => 'player_'.$user->id, 'username' => 'vamos_player_'.$user->id,
        'status' => 'won', 'type' => 'single', 'placed_at' => '2026-11-04T08:08:00Z', 'settled_at' => '2026-11-04T19:09:00Z',
        'currency' => 'ETB', 'stake' => 50, 'total_odds' => 3, 'bonus' => 0, 'potential_win' => 150, 'payout' => 150, 'selections' => [],
    ], $extra);
}

/* ---------------- The callback ---------------- */

it('still needs an open session for a bet', function () {
    $user = player(100);

    stPost(stSigned($user, -10, 'bet', 'T-9', 'bet-9'))->assertStatus(403);

    stSession($user, open: false);
    stPost(stSigned($user, -10, 'bet', 'T-9', 'bet-9b'))->assertStatus(403);

    expect((float) $user->fresh()->credits)->toBe(100.0);
});

it('credits a win that arrives after the book session has closed', function () {
    $user = stStaked('T-1', 50, 100);       // 100 - 50 stake = 50

    stPost(stSigned($user, 150, 'win', 'T-1', 'win-1'))->assertOk()->assertJson(['status' => 'ok', 'balance' => '200.00']);

    $user->refresh();
    expect((float) $user->credits)->toBe(200.0)
        ->and((float) $user->withdrawable_balance)->toBe(200.0);

    $row = WinhouseTransaction::query()->where('action', 'win')->firstOrFail();
    expect($row->metadata['without_session'])->toBeTrue()
        ->and(WalletTransaction::query()->where('user_id', $user->id)->where('method', 'winhouse')->where('amount', 150)->exists())->toBeTrue();
});

it('credits a refund that arrives after the session closed', function () {
    $user = stStaked('T-2', 50, 100);

    stPost(stSigned($user, 50, 'void', 'T-2', 'void-2'))->assertOk();

    expect((float) $user->fresh()->credits)->toBe(100.0);
});

it('pays a replayed win once', function () {
    $user = stStaked('T-3', 50, 100);
    $payload = stSigned($user, 150, 'win', 'T-3', 'win-3');

    stPost($payload)->assertOk();
    stPost($payload)->assertOk()->assertJson(['duplicate' => true]);

    expect((float) $user->fresh()->credits)->toBe(200.0)
        ->and(WinhouseTransaction::query()->where('action', 'win')->count())->toBe(1);
});

it('refuses a win on a ticket this wallet never took a stake for', function () {
    $user = player(100);
    stSession($user, open: false);

    stPost(stSigned($user, 500, 'win', 'T-NEVER', 'win-never'))->assertStatus(403);

    expect((float) $user->fresh()->credits)->toBe(100.0);
});

it('refuses a win for a ticket that belongs to another player', function () {
    stStaked('T-4', 50, 100);                         // the stake is player A's
    $other = player(100);
    stSession($other, open: false);

    stPost(stSigned($other, 500, 'win', 'T-4', 'win-4-other'))->assertStatus(403);

    expect((float) $other->fresh()->credits)->toBe(100.0);
});

/* ---------------- The standing of a ticket ---------------- */

it('compares what WinHouse paid with what the wallet credited', function () {
    expect(WinhouseSettlement::standing(0, 0))->toBe('none')
        ->and(WinhouseSettlement::standing(150, 150))->toBe('credited')
        ->and(WinhouseSettlement::standing(150, 100))->toBe('partial')
        ->and(WinhouseSettlement::standing(150, 0))->toBe('missing');

    $user = stStaked('T-5', 50, 100);
    stPost(stSigned($user, 150, 'win', 'T-5', 'win-5'))->assertOk();

    expect(app(WinhouseSettlement::class)->creditedFor(['T-5', 'T-OTHER']))->toBe(['T-5' => 150.0]);
});

/* ---------------- The administrator's credit ---------------- */

it('lets an administrator credit a win that never arrived, once', function () {
    $user = stStaked('T-6', 50, 100);
    $admin = User::factory()->admin()->create();
    stFakeTicket(stTicket($user, 'T-6', ['payout' => 150]));

    test()->actingAs($admin)->post('/admin/sports/tickets/T-6/credit-win')->assertSessionHasNoErrors()->assertSessionHas('admin_status');

    $user->refresh();
    expect((float) $user->credits)->toBe(200.0)
        ->and((float) $user->withdrawable_balance)->toBe(200.0);
    $row = WinhouseTransaction::query()->where('ticket_id', 'T-6')->where('action', 'win')->firstOrFail();
    expect($row->provider_transaction_id)->toBe('manual:T-6')
        ->and($row->metadata['credited_by_user_id'])->toBe($admin->id)
        ->and(WalletTransaction::query()->where('user_id', $user->id)->where('reason', 'Sportsbook win credited by administrator')->count())->toBe(1);

    // A second press, from anyone, pays nothing.
    test()->actingAs($admin)->post('/admin/sports/tickets/T-6/credit-win')->assertSessionHasErrors('credit');
    expect((float) $user->fresh()->credits)->toBe(200.0);
});

it('does not pay again when WinHouse send the win later', function () {
    $user = stStaked('T-7', 50, 100);
    stFakeTicket(stTicket($user, 'T-7', ['payout' => 150]));
    test()->actingAs(User::factory()->admin()->create())->post('/admin/sports/tickets/T-7/credit-win')->assertSessionHasNoErrors();

    stPost(stSigned($user, 150, 'win', 'T-7', 'late-win-7'))->assertOk()->assertJson(['duplicate' => true]);

    expect((float) $user->fresh()->credits)->toBe(200.0)
        ->and(WinhouseTransaction::query()->where('ticket_id', 'T-7')->where('action', 'win')->count())->toBe(1);
});

it('credits only what WinHouse report as paid, never an amount from the form', function () {
    $user = stStaked('T-8', 50, 100);
    stFakeTicket(stTicket($user, 'T-8', ['payout' => 120.5]));

    test()->actingAs(User::factory()->admin()->create())->post('/admin/sports/tickets/T-8/credit-win', ['amount' => 999999])->assertSessionHasNoErrors();

    expect((float) $user->fresh()->credits)->toBe(170.5);
});

it('refuses to credit a ticket that is not a win, has no stake here, or is unknown to WinHouse', function () {
    $admin = User::factory()->admin()->create();

    // Lost.
    $user = stStaked('T-L', 50, 100);
    stFakeTicket(stTicket($user, 'T-L', ['status' => 'lost', 'payout' => 0]));
    test()->actingAs($admin)->post('/admin/sports/tickets/T-L/credit-win')->assertSessionHasErrors('credit');

    // Won at WinHouse, but this wallet never took the stake.
    $other = player(100);
    stFakeTicket(stTicket($other, 'T-NOSTAKE', ['payout' => 500]));
    test()->actingAs($admin)->post('/admin/sports/tickets/T-NOSTAKE/credit-win')->assertSessionHasErrors('credit');

    // WinHouse does not know it.
    stFakeTicket(stTicket($user, 'T-OTHER'));
    test()->actingAs($admin)->post('/admin/sports/tickets/T-GONE/credit-win')->assertSessionHasErrors('credit');

    expect((float) $user->fresh()->credits)->toBe(50.0)
        ->and((float) $other->fresh()->credits)->toBe(100.0)
        ->and(WinhouseTransaction::query()->where('action', 'win')->count())->toBe(0);
});

it('keeps the credit to administrators who may deposit', function () {
    $user = stStaked('T-P', 50, 100);
    stFakeTicket(stTicket($user, 'T-P', ['payout' => 150]));

    test()->actingAs(User::factory()->admin(User::ADMIN_ROLE_MARKETING)->create())->post('/admin/sports/tickets/T-P/credit-win')->assertForbidden();
    test()->actingAs(User::factory()->admin(User::ADMIN_ROLE_SUPPORT)->create())->post('/admin/sports/tickets/T-P/credit-win')->assertForbidden();
    test()->actingAs(player(0))->post('/admin/sports/tickets/T-P/credit-win')->assertForbidden();

    expect((float) $user->fresh()->credits)->toBe(50.0);
});

/* ---------------- The ticket list ---------------- */

it('marks a ticket WinHouse paid but the wallet did not credit, and offers the credit once', function () {
    $user = stStaked('T-LIST', 50, 100);
    stFakeTicket(stTicket($user, 'T-LIST', ['payout' => 150]));
    $admin = User::factory()->admin()->create();

    $page = test()->actingAs($admin)->get('/admin/sports/tickets')->assertOk();
    $page->assertSee('Not credited to the wallet')
        ->assertSee('paid by WinHouse but not credited')
        ->assertSee('/admin/sports/tickets/T-LIST/credit-win', false);

    test()->actingAs($admin)->post('/admin/sports/tickets/T-LIST/credit-win')->assertSessionHasNoErrors();

    $page = test()->actingAs($admin)->get('/admin/sports/tickets')->assertOk();
    $page->assertSee('Credited to wallet')
        ->assertDontSee('Not credited to the wallet')
        ->assertDontSee('/admin/sports/tickets/T-LIST/credit-win', false);
});

it('shows the mark but not the button to an administrator who cannot deposit', function () {
    $user = stStaked('T-VIEW', 50, 100);
    stFakeTicket(stTicket($user, 'T-VIEW', ['payout' => 150]));

    test()->actingAs(User::factory()->admin(User::ADMIN_ROLE_SUPPORT)->create())->get('/admin/sports/tickets')->assertOk()
        ->assertSee('Not credited to the wallet')
        ->assertDontSee('/admin/sports/tickets/T-VIEW/credit-win', false);
});
