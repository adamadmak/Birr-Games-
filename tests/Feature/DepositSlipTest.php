<?php

use App\Models\Agent;
use App\Models\AgentBankAccount;
use App\Models\AgentOrder;
use App\Models\DepositProof;
use App\Models\PaymentGateway;
use App\Models\TelegramSubscriber;
use App\Services\TelegramBotService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/*
 * A deposit is submitted with a screenshot of the payment slip, and with
 * nothing else to type: there is no bank-reference box. Without the slip there
 * is no deposit, one slip backs one deposit, and an agent can only approve an
 * order whose slip is attached.
 */

function dsAccount(): AgentBankAccount
{
    $gateway = PaymentGateway::query()->firstOrCreate(['code' => 'ds-bank'], [
        'name' => 'DS Bank', 'type' => 'bank', 'supports_deposit' => true, 'supports_withdrawal' => true, 'active' => true,
    ]);
    $agent = Agent::query()->create([
        'first_name' => 'Dawit', 'last_name' => 'Agent', 'nickname' => 'Dawit',
        'phone' => '0922'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
        'password' => 'agent-pass-1', 'active' => true, 'balance' => 100000,
    ]);

    return AgentBankAccount::query()->create(['agent_id' => $agent->id, 'payment_gateway_id' => $gateway->id, 'account_name' => 'Dawit Agent', 'account_number' => '1000555000111', 'active' => true]);
}

/** PNG bytes of a phone-sized screenshot that is different every call, so each is its own slip. */
function dsSlipBytes(): string
{
    $image = imagecreatetruecolor(600, 1200);
    imagefill($image, 0, 0, imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
    for ($i = 0; $i < 40; $i++) {
        imagefilledrectangle($image, random_int(0, 500), random_int(0, 1100), random_int(500, 600), random_int(1100, 1200), imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
    }
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();
    imagedestroy($image);

    return $png;
}

function dsSlip(?string $bytes = null): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'slip').'.png';
    file_put_contents($path, $bytes ?? dsSlipBytes());

    return new UploadedFile($path, 'slip.png', 'image/png', null, true);
}

function dsDeposit($user, AgentBankAccount $account, array $extra = [])
{
    return test()->actingAs($user)->post('/player/wallet/deposits', ['amount' => 500, 'agent_bank_account_id' => $account->id] + $extra);
}

it('takes a deposit with the slip and nothing to type, and keeps the slip with the order', function () {
    $user = player(0);
    $account = dsAccount();

    dsDeposit($user, $account, ['proof' => dsSlip()])->assertRedirect('/player/wallet?tab=deposit')->assertSessionHasNoErrors();

    $order = AgentOrder::query()->firstOrFail();
    expect($order->status)->toBe('pending')
        ->and($order->reference)->toBeNull()
        ->and($order->hasPaymentEvidence())->toBeTrue()
        ->and(DepositProof::query()->where('agent_order_id', $order->id)->exists())->toBeTrue();
});

it('refuses a deposit with no slip and creates nothing', function () {
    $user = player(0);
    $account = dsAccount();

    dsDeposit($user, $account)->assertSessionHasErrors('proof');
    expect(AgentOrder::query()->count())->toBe(0);
});

it('does not take a typed reference in place of the slip', function () {
    $user = player(0);
    $account = dsAccount();

    dsDeposit($user, $account, ['reference' => 'FT24123456'])->assertSessionHasErrors('proof');
    expect(AgentOrder::query()->count())->toBe(0);

    // And a reference sent alongside a slip is not stored: the slip is the evidence.
    dsDeposit($user, $account, ['reference' => 'FT24123456', 'proof' => dsSlip()])->assertSessionHasNoErrors();
    expect(AgentOrder::query()->firstOrFail()->reference)->toBeNull();
});

it('refuses a file that is not a picture, and creates no deposit without its slip', function () {
    $user = player(0);
    $account = dsAccount();

    dsDeposit($user, $account, ['proof' => UploadedFile::fake()->create('statement.pdf', 20, 'application/pdf')])->assertSessionHasErrors('proof');

    // Named like a picture, but not one.
    dsDeposit($user, $account, ['proof' => UploadedFile::fake()->create('fake.jpg', 10, 'image/jpeg')])->assertSessionHasErrors('proof');

    expect(AgentOrder::query()->count())->toBe(0)
        ->and(DepositProof::available() ? DepositProof::query()->count() : 0)->toBe(0);
});

it('refuses a slip that already backs another deposit, and hands the dialog what it needs to reopen', function () {
    $account = dsAccount();
    $bytes = dsSlipBytes();

    dsDeposit(player(0), $account, ['proof' => dsSlip($bytes)])->assertSessionHasNoErrors();

    $second = player(0);
    test()->actingAs($second)->from('/player/wallet?tab=deposit')
        ->post('/player/wallet/deposits', ['amount' => 700, 'agent_bank_account_id' => $account->id, 'proof' => dsSlip($bytes), 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()])
        ->assertRedirect('/player/wallet?tab=deposit')
        ->assertSessionHasErrors('proof');

    expect(AgentOrder::query()->count())->toBe(1);

    $page = test()->actingAs($second)->get('/player/wallet?tab=deposit')->assertOk();
    $page->assertSee('data-deposit-error=', false)->assertSee('data-old-account="'.$account->id.'"', false);
});

it('frees a slip once its deposit is cancelled', function () {
    $account = dsAccount();
    $bytes = dsSlipBytes();
    $user = player(0);

    dsDeposit($user, $account, ['proof' => dsSlip($bytes)])->assertSessionHasNoErrors();
    $order = AgentOrder::query()->firstOrFail();
    test()->actingAs($user)->patch('/player/wallet/deposits/'.$order->id.'/cancel')->assertRedirect();

    dsDeposit($user, $account, ['proof' => dsSlip($bytes), 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()])->assertSessionHasNoErrors();
    expect(AgentOrder::query()->count())->toBe(2);
});

it('shows a slip upload and no reference box in the deposit dialog', function () {
    $user = player(0);
    dsAccount();

    $page = test()->actingAs($user)->get('/player/wallet?tab=deposit')->assertOk();
    $page->assertSee('name="proof"', false)
        ->assertSee('data-deposit-submit', false)
        ->assertDontSee('name="reference"', false)
        ->assertDontSee('Enter payment reference');
});

it('lets an agent approve only once the slip is attached', function () {
    $user = player(0);
    $account = dsAccount();
    $agent = $account->agent;

    // An order from before slips were required: a reference and no slip.
    $order = AgentOrder::query()->create([
        'user_id' => $user->id, 'agent_id' => $agent->id, 'payment_gateway_id' => $account->payment_gateway_id,
        'type' => 'deposit', 'amount' => 300, 'reference' => 'OLD-REF-1', 'status' => 'pending',
    ]);

    expect($order->hasPaymentEvidence())->toBeFalse();
    test()->actingAs($agent, 'agent')->patch(route('agent.deposit-orders.process', $order), ['status' => 'success'])->assertSessionHasErrors('status');
    expect($order->fresh()->status)->toBe('pending')->and((float) $user->fresh()->credits)->toBe(0.0);

    // The player adds the slip from their wallet; now it can be approved.
    test()->actingAs($user)->post('/player/wallet/deposits/'.$order->id.'/proof', ['proof' => dsSlip()])->assertSessionHas('status');
    test()->actingAs($agent->fresh(), 'agent')->patch(route('agent.deposit-orders.process', $order), ['status' => 'success'])->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe('success')->and((float) $user->fresh()->credits)->toBe(300.0);
});

it('refuses to attach a slip that already backs a different deposit', function () {
    $account = dsAccount();
    $bytes = dsSlipBytes();

    dsDeposit(player(0), $account, ['proof' => dsSlip($bytes)])->assertSessionHasNoErrors();

    $user = player(0);
    $order = AgentOrder::query()->create([
        'user_id' => $user->id, 'agent_id' => $account->agent_id, 'payment_gateway_id' => $account->payment_gateway_id,
        'type' => 'deposit', 'amount' => 300, 'reference' => 'OLD-REF-2', 'status' => 'pending',
    ]);

    test()->actingAs($user)->post('/player/wallet/deposits/'.$order->id.'/proof', ['proof' => dsSlip($bytes)])->assertSessionHas('error');
    expect($order->fresh()->hasPaymentEvidence())->toBeFalse();
});

/* ---------------- The Telegram bot ---------------- */

function dsBotReady(string $png): array
{
    test()->setting('telegram_bot_token_encrypted', Crypt::encryptString('123456789:AAHtestTokenForDepositSlips_abcdef'));
    test()->setting('telegram_bot_username', 'vamoseone_bot');

    Http::fake([
        'api.telegram.org/file/*' => Http::response($png, 200),
        'api.telegram.org/*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/slip.png', 'file_size' => strlen($png)]]),
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
    ]);

    $account = dsAccount();
    $user = player(0);
    $order = AgentOrder::query()->create([
        'user_id' => $user->id, 'agent_id' => $account->agent_id, 'payment_gateway_id' => $account->payment_gateway_id,
        'type' => 'deposit', 'amount' => 500, 'status' => 'pending', 'account_name' => 'Dawit Agent', 'account_number' => '1000555000111',
    ]);
    TelegramSubscriber::query()->create([
        'user_id' => $user->id, 'telegram_user_id' => 9101, 'chat_id' => 9101, 'first_name' => 'Tg', 'phone' => $user->phone, 'active' => true,
        'pending_action' => 'deposit_reference', 'pending_payload' => ['order_id' => $order->id],
    ]);

    return [$order, $user];
}

function dsBotUpdate(array $message, int $updateId = 1)
{
    return test()->postJson('/api/integrations/telegram/webhook', [
        'update_id' => $updateId,
        'message' => ['from' => ['id' => 9101], 'chat' => ['id' => 9101, 'type' => 'private']] + $message,
    ], ['X-Telegram-Bot-Api-Secret-Token' => app(TelegramBotService::class)->webhookSecret()]);
}

it('takes the deposit from a photo of the slip sent to the bot', function () {
    [$order] = dsBotReady(dsSlipBytes());

    dsBotUpdate(['photo' => [['file_id' => 'small'], ['file_id' => 'large']]])->assertOk();

    expect($order->fresh()->hasPaymentEvidence())->toBeTrue()
        ->and(TelegramSubscriber::query()->first()->pending_action)->toBeNull();
    Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage') && str_contains((string) ($request['text'] ?? ''), 'Deposit submitted for approval'));
});

it('does not accept a typed reference from the bot, and keeps waiting for the slip', function () {
    [$order] = dsBotReady(dsSlipBytes());

    dsBotUpdate(['text' => 'FT24123456'])->assertOk();

    expect($order->fresh()->reference)->toBeNull()
        ->and($order->fresh()->hasPaymentEvidence())->toBeFalse()
        ->and(TelegramSubscriber::query()->first()->pending_action)->toBe('deposit_reference');
    Http::assertSent(fn ($request) => str_contains((string) ($request['text'] ?? ''), 'photo (screenshot) of your payment slip'));
});

it('refuses a bot photo that is not a readable picture', function () {
    [$order] = dsBotReady('this is not an image');

    dsBotUpdate(['photo' => [['file_id' => 'large']]])->assertOk();

    expect($order->fresh()->hasPaymentEvidence())->toBeFalse()
        ->and(TelegramSubscriber::query()->first()->pending_action)->toBe('deposit_reference');
});
