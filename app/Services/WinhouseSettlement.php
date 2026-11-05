<?php

namespace App\Services;

use App\Models\User;
use App\Models\WinhouseTransaction;
use App\Services\Wallet\LedgerEntry;
use App\Services\Wallet\PlayerWallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * What our wallet has actually done for a sportsbook ticket, and the one way to
 * put right a win that never arrived.
 *
 * WinHouse settles a ticket by calling the wallet (action `win`, or `void`).
 * Their own ticket list shows what THEY say they paid, which is not the same
 * thing as what reached the player's wallet here. This class reads our side:
 * the rows in winhouse_transactions that the wallet wrote when it applied a
 * callback.
 *
 * WHY A WIN DOES NOT NEED A SESSION
 *
 * A bet is the player acting, so it needs the player's open book session. A win
 * or a void is the book settling money we already hold a stake for. It happens
 * when the match ends, which can be tomorrow, with nobody on the site. What
 * authorises it is WinHouse's signature (checked by the controller) together
 * with a stake recorded on the same ticket for the same player: betRecorded().
 */
final class WinhouseSettlement
{
    /** The provider id of a credit an administrator made by hand: one per ticket. */
    public const MANUAL_PREFIX = 'manual:';

    public static function available(): bool
    {
        try {
            return Schema::hasTable('winhouse_transactions');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The wallet row for this ticket's stake, or null when the stake never reached us. */
    public function betFor(int $userId, string $ticketId): ?WinhouseTransaction
    {
        if ($ticketId === '' || ! self::available()) {
            return null;
        }

        return WinhouseTransaction::query()
            ->where('user_id', $userId)
            ->where('ticket_id', $ticketId)
            ->where('action', 'bet')
            ->oldest('id')
            ->first();
    }

    public function betRecorded(int $userId, string $ticketId): bool
    {
        return $this->betFor($userId, $ticketId) !== null;
    }

    /** Whether an administrator already credited this ticket's win by hand. */
    public function manualCreditExists(string $ticketId): bool
    {
        if ($ticketId === '' || ! self::available()) {
            return false;
        }

        return WinhouseTransaction::query()
            ->where('ticket_id', $ticketId)
            ->where('action', 'win')
            ->where('provider_transaction_id', 'like', self::MANUAL_PREFIX.'%')
            ->exists();
    }

    /**
     * What the wallet has credited as a win, per ticket.
     *
     * @param  list<string>  $ticketIds
     * @return array<string, float>
     */
    public function creditedFor(array $ticketIds): array
    {
        $ticketIds = array_values(array_filter(array_unique(array_map('strval', $ticketIds))));
        if ($ticketIds === [] || ! self::available()) {
            return [];
        }

        return WinhouseTransaction::query()
            ->whereIn('ticket_id', $ticketIds)
            ->where('action', 'win')
            ->selectRaw('ticket_id, SUM(amount) AS credited')
            ->groupBy('ticket_id')
            ->pluck('credited', 'ticket_id')
            ->map(fn ($value) => round((float) $value, 2))
            ->all();
    }

    /**
     * Where a ticket stands between what WinHouse says it paid and what we credited.
     *
     * @return 'credited'|'partial'|'missing'|'none'  none: WinHouse reports no payout
     */
    public static function standing(float $providerPaid, float $credited): string
    {
        if ($providerPaid < 0.005) {
            return 'none';
        }
        if ($credited >= $providerPaid - 0.005) {
            return 'credited';
        }

        return $credited > 0.005 ? 'partial' : 'missing';
    }

    /**
     * Credit a ticket's win by hand, once.
     *
     * For the rare ticket WinHouse settled but whose callback this wallet never
     * applied. The amount is what WinHouse report as paid, never something typed
     * in; the stake must be on record for the same player; and the credit goes
     * through PlayerWallet exactly like a callback would, so the bonus split and
     * the ledger are identical. It is recorded as a `win` row, so the ticket list
     * shows it as credited and a late callback for the same ticket is recognised
     * and not paid a second time (WinhouseWalletController).
     *
     * @param  array<string, mixed>  $ticket  a ticket as WinhouseTicketsClient::ticket() returns it
     *
     * @throws RuntimeException with a message fit to show the administrator
     */
    public function creditWin(User $admin, array $ticket): WinhouseTransaction
    {
        $ticketId = (string) ($ticket['id'] ?? '');
        $playerId = (int) ($ticket['player_id'] ?? 0);
        $amount = round((float) ($ticket['paid'] ?? 0), 2);

        if ($ticketId === '' || $playerId <= 0) {
            throw new RuntimeException('WinHouse did not say which player this ticket belongs to.');
        }
        if (strtolower((string) ($ticket['status'] ?? '')) !== 'won') {
            throw new RuntimeException('Only a ticket WinHouse has settled as won can be credited.');
        }
        if ($amount <= 0) {
            throw new RuntimeException('WinHouse report no paid amount for this ticket, so there is nothing to credit.');
        }
        if (! self::available()) {
            throw new RuntimeException('The sportsbook wallet tables are not set up on this database.');
        }

        return DB::transaction(function () use ($admin, $ticketId, $playerId, $amount, $ticket): WinhouseTransaction {
            $wallet = app(PlayerWallet::class);
            $user = User::query()->find($playerId);
            if (! $user) {
                throw new RuntimeException('That player no longer exists, so the win cannot be credited.');
            }
            $user = $wallet->lock($user);

            // Checked again under the lock: two administrators pressing together pay once.
            if (WinhouseTransaction::query()->where('ticket_id', $ticketId)->where('action', 'win')->exists()) {
                throw new RuntimeException('A win has already been credited for this ticket.');
            }
            $bet = $this->betFor($user->id, $ticketId);
            if (! $bet) {
                throw new RuntimeException('This wallet has no stake on record for that ticket and player, so it will not pay a win on it.');
            }

            $wallet->payout($user, $amount, 'winhouse', 'ticket:'.$ticketId, new LedgerEntry(
                method: 'winhouse',
                reason: 'Sportsbook win credited by administrator',
                key: 'winhouse-manual-win-'.$ticketId,
                sourceType: 'winhouse_transaction',
                sourceId: $bet->id,
                metadata: ['ticket_id' => $ticketId, 'credited_by_user_id' => $admin->id, 'manual' => true],
            ));

            return WinhouseTransaction::create([
                'provider_transaction_id' => self::MANUAL_PREFIX.$ticketId,
                'action' => 'win',
                'user_id' => $user->id,
                'ticket_id' => $ticketId,
                'provider_session_id' => null,
                'amount' => $amount,
                'currency' => (string) ($ticket['currency'] ?? 'ETB'),
                'response_balance' => $user->credits,
                'payload_hash' => hash('sha256', 'manual|'.$ticketId.'|'.number_format($amount, 2, '.', '')),
                'metadata' => [
                    'manual' => true,
                    'credited_by_user_id' => $admin->id,
                    'provider_paid' => $amount,
                    'credited_at' => now()->toIso8601String(),
                ],
            ]);
        });
    }
}
