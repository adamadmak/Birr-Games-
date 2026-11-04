<?php

namespace App\Http\Controllers;

use App\Models\AgentBankAccount;
use App\Models\AgentOrder;
use App\Models\AgentOrderEvent;
use App\Models\DepositProof;
use App\Models\User;
use App\Services\DepositProofStore;
use App\Services\FinancialRuleService;
use App\Services\TelegramBotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlayerDepositController
{
    public function store(Request $request, ?FinancialRuleService $rules = null, ?TelegramBotService $telegram = null, ?DepositProofStore $proofs = null): RedirectResponse
    {
        $rules ??= app(FinancialRuleService::class);
        $telegram ??= app(TelegramBotService::class);
        $proofs ??= app(DepositProofStore::class);
        if (\App\Services\AgentShop::isCounter($request->user())) {
            throw ValidationException::withMessages(['amount' => 'The counter account moves money only through the agent portal.']);
        }
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:1000000000'],
            'agent_bank_account_id' => ['required', 'integer', Rule::exists('agent_bank_accounts', 'id')],
            'idempotency_key' => ['nullable', 'uuid'],
            // The payment slip is how the agent checks the transfer, so a deposit
            // cannot be submitted without one. There is no typed bank reference.
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'proof.required' => __('Upload a screenshot of your payment slip to submit the deposit.'),
            'proof.uploaded' => __('That picture could not be uploaded. Try again with a smaller screenshot.'),
            'proof.mimes' => __('Upload the screenshot as a JPG, PNG or WEBP picture.'),
            'proof.max' => __('That picture is larger than 10 MB. Take a screenshot instead of a photo.'),
        ]);
        $validated['idempotency_key'] ??= (string) Str::uuid();

        // Prove the file is a picture, and that it is not a slip already used,
        // BEFORE an order exists: a deposit is never created without its slip.
        $raw = (string) file_get_contents($request->file('proof')->getRealPath());
        try {
            $encoded = $proofs->encode($raw);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['proof' => $exception->getMessage()]);
        }
        $fingerprint = DepositProofStore::fingerprint($raw);
        // Outside the transaction on purpose: creating a table inside one would commit it.
        DepositProof::ensureTable();

        $order = DB::transaction(function () use ($request, $validated, $rules, $proofs, $encoded, $fingerprint): ?AgentOrder {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (AgentOrder::query()->where('user_id', $user->id)->where('type', 'deposit')->where('idempotency_key', $validated['idempotency_key'])->exists()) {
                return null;
            }
            if (DepositProof::fingerprintInUse($fingerprint)) {
                throw ValidationException::withMessages(['proof' => __('That payment slip was already used for another deposit. Upload the slip for this payment.')]);
            }
            $account = AgentBankAccount::query()
                ->whereKey($validated['agent_bank_account_id'])
                ->where('active', true)
                ->whereHas('agent', fn ($query) => $query->where('active', true))
                ->whereHas('gateway', fn ($query) => $query->where('active', true)->where('supports_deposit', true))
                ->with(['agent', 'gateway'])
                ->lockForUpdate()
                ->first();

            if (! $account) {
                throw ValidationException::withMessages(['agent_bank_account_id' => 'The selected agent payment account is no longer available.']);
            }
            if (! $user->active) {
                throw ValidationException::withMessages(['amount' => 'Your wallet is inactive. Contact support before depositing.']);
            }
            $rules->assertDepositAllowed($user, (float) $validated['amount']);

            $order = AgentOrder::create([
                'user_id' => $user->id,
                'agent_id' => $account->agent_id,
                'payment_gateway_id' => $account->payment_gateway_id,
                'type' => 'deposit',
                'amount' => number_format((float) $validated['amount'], 2, '.', ''),
                'commission' => 0,
                'reference' => null,
                'idempotency_key' => $validated['idempotency_key'],
                'account_name' => $account->account_name,
                'account_number' => $account->account_number,
                'status' => 'pending',
                'notes' => 'Player submitted a payment slip through the web wallet; awaiting agent approval.',
            ]);
            // In the same transaction as the order: if the slip cannot be saved,
            // there is no deposit, rather than a deposit nobody can approve.
            $proofs->persist($order, $encoded, $fingerprint);
            AgentOrderEvent::record($order, 'submitted', $user, null, 'pending', $order->notes);

            return $order;
        });

        if ($order) {
            app(\App\Services\AgentNotifier::class)->depositSubmitted($order->load(['agent', 'user', 'gateway']), true);
        }

        return redirect()->route('player.wallet', ['tab' => 'deposit'])
            ->with('deposit_submitted', true)
            ->with('status', __('Deposit submitted. Your agent will confirm the transfer, usually within :minutes minutes, and your wallet is credited then.', ['minutes' => $rules->depositReviewMinutes()]));
    }

    public function cancel(Request $request, AgentOrder $order): RedirectResponse
    {
        abort_unless($order->user_id === $request->user()->id && $order->type === 'deposit', 404);

        DB::transaction(function () use ($order, $request): void {
            $lockedOrder = AgentOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->status !== 'pending') {
                throw ValidationException::withMessages(['deposit' => 'Only pending deposits can be cancelled.']);
            }

            $lockedOrder->update([
                'status' => 'cancelled',
                'processed_at' => now(),
                'notes' => 'Cancelled by the player before agent approval.',
            ]);
            AgentOrderEvent::record($lockedOrder, 'cancelled', $request->user(), 'pending', 'cancelled', $lockedOrder->notes);
        });

        return redirect()->route('player.wallet', ['tab' => 'deposit'])->with('status', 'Pending deposit cancelled.');
    }
}
