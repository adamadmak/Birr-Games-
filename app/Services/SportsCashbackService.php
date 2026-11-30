<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Models\SportsCashbackGrant;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WinhouseTransaction;
use App\Support\Money;
use App\Support\TableGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Periodic Sportsbook (WinHouse) Cashback.
 *
 * Pays a configured percentage of a player's real-cash settled net sportsbook
 * losses for the most recently completed period (yesterday for `daily`, or the
 * previous Mon–Sun week for `weekly`).
 *
 * Financial invariants:
 *   - Real-cash stakes only: reads `metadata.withdrawable_debit` on WinHouse
 *     `bet` rows so play-only bonus or previous cashback can never farm more cashback.
 *   - Settled tickets only: WinHouse sends no `lose` callback, so bets without
 *     a local `win` or `void` row are verified as `lost` via WinhouseTicketsClient
 *     before counting toward net loss — open/pending bets are excluded.
 *   - Excludes agent walk-in counter accounts (`member_type === 'shop'`) and
 *     inactive accounts.
 *   - Credited as play-only bonus credit (`users.credits` only, never
 *     `withdrawable_balance`), protected by `BonusPlay` on subsequent bets, with
 *     a matching `wallet_transactions` row (`method = 'sports_cashback'`) to keep
 *     `WalletReconciliationService` parity.
 *   - One grant per `(user_id, period_key)` enforced by DB unique constraint and
 *     `lockForUpdate()` on the player row.
 *   - Survives missing tables cleanly before migrations are applied.
 */
class SportsCashbackService
{
    public const LEDGER_PREFIX = 'sports-cashback-';

    private static ?bool $ready = null;

    public function __construct(
        private readonly WinhouseTicketsClient $ticketsClient,
    ) {}

    public static function tablesReady(): bool
    {
        if (self::$ready === null) {
            self::$ready = TableGuard::has('sports_cashback_grants')
                && TableGuard::has('winhouse_transactions');
        }

        return self::$ready;
    }

    public static function resetTableCheck(): void
    {
        self::$ready = null;
        TableGuard::flush('sports_cashback_grants');
    }

    /* ------------------------------------------------------------------ */
    /* Settings                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * @return array{
     *   enabled: bool,
     *   period: 'daily'|'weekly',
     *   percent: float,
     *   min_loss: float,
     *   max_amount: float,
     *   daily_budget: float,
     *   valid_days: int,
     *   auto_payout: bool
     * }
     */
    public function settings(): array
    {
        $period = (string) PlatformSetting::valueFor('sports_cashback_period', 'weekly');

        return [
            'enabled' => (bool) (int) PlatformSetting::valueFor('sports_cashback_enabled', 0),
            'period' => $period === 'daily' ? 'daily' : 'weekly',
            'percent' => max(0.0, min(50.0, (float) PlatformSetting::valueFor('sports_cashback_percent', 10))),
            'min_loss' => max(0.0, (float) PlatformSetting::valueFor('sports_cashback_min_loss', 100)),
            'max_amount' => max(0.0, (float) PlatformSetting::valueFor('sports_cashback_max_amount', 5000)),
            'daily_budget' => max(0.0, (float) PlatformSetting::valueFor('sports_cashback_daily_budget', 0)),
            'valid_days' => max(0, (int) PlatformSetting::valueFor('sports_cashback_valid_days', 7)),
            'auto_payout' => (bool) (int) PlatformSetting::valueFor('sports_cashback_auto_payout', 0),
        ];
    }

    public function enabled(): bool
    {
        $settings = $this->settings();

        return self::tablesReady() && $settings['enabled'] && $settings['percent'] > 0;
    }

    /* ------------------------------------------------------------------ */
    /* Period window                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * The most recently completed period ready for cashback.
     *
     * @return array{key: string, label: string, start: Carbon, end: Carbon, period: 'daily'|'weekly'}
     */
    public function lastCompletedPeriod(?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $period = $this->settings()['period'];

        if ($period === 'daily') {
            $day = $now->copy()->subDay();

            return [
                'key' => 'daily:'.$day->format('Y-m-d'),
                'label' => $day->format('M j, Y'),
                'start' => $day->copy()->startOfDay(),
                'end' => $day->copy()->endOfDay(),
                'period' => 'daily',
            ];
        }

        $start = $now->copy()->subWeek()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $end = $start->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();

        return [
            'key' => 'weekly:'.$start->format('o-\WW'),
            'label' => $start->format('M j').' – '.$end->format('M j'),
            'start' => $start,
            'end' => $end,
            'period' => 'weekly',
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Calculation & Summary                                               */
    /* ------------------------------------------------------------------ */

    public function isEligibleUser(User $user): bool
    {
        return $user->role === User::ROLE_PLAYER
            && (bool) $user->active
            && (string) ($user->member_type ?? '') !== 'shop';
    }

    /**
     * Summary for the player UI (Sportsbook / My Bets). Safe to call on every
     * page load: returns null when cashback is disabled or tables are missing.
     *
     * @return array<string, mixed>|null
     */
    public function summaryFor(User $user, ?Carbon $now = null, bool $verifyWithProvider = true): ?array
    {
        if (! $this->enabled() || ! $this->isEligibleUser($user)) {
            return null;
        }

        $settings = $this->settings();
        $window = $this->lastCompletedPeriod($now);

        $existing = SportsCashbackGrant::query()
            ->where('user_id', $user->id)
            ->where('period_key', $window['key'])
            ->first();

        if ($existing) {
            return [
                'status' => 'claimed',
                'period' => $window,
                'settings' => $settings,
                'grant' => $existing,
                'real_staked' => (float) $existing->real_staked,
                'real_returned' => (float) $existing->real_returned,
                'net_loss' => (float) $existing->net_loss,
                'cashback' => (float) $existing->amount,
                'claimable' => false,
                'unavailable' => false,
                'settled_tickets' => (int) ($existing->metadata['settled_tickets'] ?? 0),
                'open_tickets' => 0,
            ];
        }

        $calc = $this->calculateForPeriod($user, $window['start'], $window['end'], $verifyWithProvider);
        $cashback = $this->cashbackAmount($calc['net_loss'], $settings);

        $budgetLeft = $this->remainingDailyBudget($settings);
        if ($budgetLeft !== null && $cashback > $budgetLeft) {
            $cashback = 0.0;
        }

        $status = match (true) {
            $calc['unavailable'] => 'unavailable',
            $cashback >= 0.01 => 'claimable',
            $calc['open_tickets'] > 0 && $calc['net_loss'] < $settings['min_loss'] => 'pending_settlement',
            default => 'none',
        };

        return [
            'status' => $status,
            'period' => $window,
            'settings' => $settings,
            'grant' => null,
            'real_staked' => $calc['real_staked'],
            'real_returned' => $calc['real_returned'],
            'net_loss' => $calc['net_loss'],
            'cashback' => $cashback,
            'claimable' => $status === 'claimable',
            'unavailable' => $calc['unavailable'],
            'settled_tickets' => $calc['settled_tickets'],
            'open_tickets' => $calc['open_tickets'],
        ];
    }

    /**
     * Compute real-cash settled net loss for `$user` over `[$start, $end]`.
     *
     * @return array{real_staked: float, real_returned: float, net_loss: float, settled_tickets: int, open_tickets: int, unavailable: bool}
     */
    public function calculateForPeriod(User $user, Carbon $start, Carbon $end, bool $verifyWithProvider = true): array
    {
        $empty = [
            'real_staked' => 0.0,
            'real_returned' => 0.0,
            'net_loss' => 0.0,
            'settled_tickets' => 0,
            'open_tickets' => 0,
            'unavailable' => false,
        ];

        if (! self::tablesReady() || ! $this->isEligibleUser($user)) {
            return $empty;
        }

        $bets = WinhouseTransaction::query()
            ->where('user_id', $user->id)
            ->where('action', 'bet')
            ->whereBetween('created_at', [$start, $end])
            ->get(['id', 'ticket_id', 'amount', 'metadata']);

        if ($bets->isEmpty()) {
            return $empty;
        }

        // Aggregate real-cash stake per ticket.
        $realStakeByTicket = [];
        foreach ($bets as $bet) {
            $ticketId = (string) ($bet->ticket_id ?? '');
            if ($ticketId === '') {
                continue;
            }
            $meta = is_array($bet->metadata) ? $bet->metadata : [];
            $realStake = array_key_exists('withdrawable_debit', $meta)
                ? max(0.0, round((float) $meta['withdrawable_debit'], 2))
                : max(0.0, round((float) $bet->amount, 2));

            $realStakeByTicket[$ticketId] = round(($realStakeByTicket[$ticketId] ?? 0.0) + $realStake, 2);
        }

        // Drop tickets with zero real-cash stake (100% bonus bets never earn cashback).
        $realStakeByTicket = array_filter($realStakeByTicket, fn (float $v): bool => $v >= 0.01);
        if ($realStakeByTicket === []) {
            return $empty;
        }

        $ticketIds = array_keys($realStakeByTicket);

        // Load all win/void settlements for these tickets (settlements may arrive after period_end).
        $settlements = WinhouseTransaction::query()
            ->where('user_id', $user->id)
            ->whereIn('ticket_id', $ticketIds)
            ->whereIn('action', ['win', 'void'])
            ->get(['ticket_id', 'action', 'amount', 'metadata']);

        $realReturnedByTicket = [];
        $hasLocalSettlement = [];
        foreach ($settlements as $tx) {
            $ticketId = (string) $tx->ticket_id;
            $hasLocalSettlement[$ticketId] = true;
            $meta = is_array($tx->metadata) ? $tx->metadata : [];
            $bonusKept = max(0.0, round((float) ($meta['bonus_kept'] ?? 0), 2));
            $realReturn = max(0.0, round((float) $tx->amount - $bonusKept, 2));
            $realReturnedByTicket[$ticketId] = round(($realReturnedByTicket[$ticketId] ?? 0.0) + $realReturn, 2);
        }

        // Tickets without a local win/void row may be either LOST or still OPEN.
        // Verify their status with WinHouse before counting them as losses.
        $unsettledLocally = array_values(array_diff($ticketIds, array_keys($hasLocalSettlement)));
        $providerStatuses = [];
        $unavailable = false;

        if ($unsettledLocally !== [] && $verifyWithProvider) {
            if (! $this->ticketsClient->configured()) {
                $unavailable = true;
            } else {
                $providerResult = $this->fetchPlayerTicketStatuses($user->id, $start, $end);
                if (! $providerResult['ok']) {
                    $unavailable = true;
                } else {
                    $providerStatuses = $providerResult['statuses'];
                }
            }
        }

        $realStaked = 0.0;
        $realReturned = 0.0;
        $settledCount = 0;
        $openCount = 0;

        foreach ($realStakeByTicket as $ticketId => $stake) {
            if (isset($hasLocalSettlement[$ticketId])) {
                $realStaked = round($realStaked + $stake, 2);
                $realReturned = round($realReturned + ($realReturnedByTicket[$ticketId] ?? 0.0), 2);
                $settledCount++;
                continue;
            }

            if ($unavailable) {
                $openCount++;
                continue;
            }

            $status = $providerStatuses[$ticketId] ?? null;
            if ($status === 'lost') {
                $realStaked = round($realStaked + $stake, 2);
                $settledCount++;
            } elseif (in_array($status, ['void', 'cancelled', 'rejected', 'refunded'], true)) {
                // Voided/cancelled ticket without local void row yet: treat as neutral (0 loss).
                continue;
            } else {
                // Open, pending, won (awaiting callback), or unknown: never count as loss.
                $openCount++;
            }
        }

        $netLoss = max(0.0, round($realStaked - $realReturned, 2));

        return [
            'real_staked' => $realStaked,
            'real_returned' => $realReturned,
            'net_loss' => $netLoss,
            'settled_tickets' => $settledCount,
            'open_tickets' => $openCount,
            'unavailable' => $unavailable,
        ];
    }

    /**
     * Claim / grant cashback for `$user` for the most recently completed period.
     * Credits `users.credits` ONLY (play-only bonus credit) and writes a matching
     * `wallet_transactions` row inside a locked transaction.
     *
     * @throws RuntimeException when called interactively and the claim cannot proceed
     */
    public function claim(User $user, string $source = 'player', ?Carbon $now = null): ?SportsCashbackGrant
    {
        if (! $this->enabled()) {
            if ($source === 'player') {
                throw new RuntimeException('Sportsbook cashback is currently turned off.');
            }

            return null;
        }

        if (! $this->isEligibleUser($user)) {
            if ($source === 'player') {
                throw new RuntimeException('This account is not eligible for sportsbook cashback.');
            }

            return null;
        }

        $settings = $this->settings();
        $window = $this->lastCompletedPeriod($now);

        // Quick pre-check before calling WinHouse API.
        if (SportsCashbackGrant::query()->where('user_id', $user->id)->where('period_key', $window['key'])->exists()) {
            if ($source === 'player') {
                throw new RuntimeException('You have already claimed your cashback for '.$window['label'].'.');
            }

            return null;
        }

        // Compute settled real-cash loss outside the DB lock (may call WinHouse HTTP API).
        $calc = $this->calculateForPeriod($user, $window['start'], $window['end'], true);
        if ($calc['unavailable']) {
            if ($source === 'player') {
                throw new RuntimeException('Sportsbook ticket verification is temporarily unavailable. Please try again in a minute.');
            }

            return null;
        }

        $cashback = $this->cashbackAmount($calc['net_loss'], $settings);
        if ($cashback < 0.01) {
            if ($source === 'player') {
                throw new RuntimeException(
                    $calc['open_tickets'] > 0
                        ? 'Your qualifying tickets are still open. Cashback unlocks once they settle.'
                        : 'You need at least '.Money::exact($settings['min_loss']).' in settled real-cash sportsbook losses for '.$window['label'].' to claim cashback.'
                );
            }

            return null;
        }

        return DB::transaction(function () use ($user, $source, $settings, $window, $calc, $cashback): ?SportsCashbackGrant {
            $locked = User::query()->lockForUpdate()->find($user->id);
            if (! $locked || ! $this->isEligibleUser($locked)) {
                return null;
            }

            // Re-check idempotency under row lock.
            if (SportsCashbackGrant::query()->where('user_id', $locked->id)->where('period_key', $window['key'])->exists()) {
                if ($source === 'player') {
                    throw new RuntimeException('You have already claimed your cashback for '.$window['label'].'.');
                }

                return null;
            }

            $budgetLeft = $this->remainingDailyBudget($settings);
            if ($budgetLeft !== null && $cashback > $budgetLeft) {
                if ($source === 'player') {
                    throw new RuntimeException('Today\'s sportsbook cashback budget has been reached. Please check back tomorrow.');
                }

                return null;
            }

            $grant = SportsCashbackGrant::create([
                'user_id' => $locked->id,
                'period_key' => $window['key'],
                'period_start' => $window['start'],
                'period_end' => $window['end'],
                'real_staked' => $calc['real_staked'],
                'real_returned' => $calc['real_returned'],
                'net_loss' => $calc['net_loss'],
                'percent' => $settings['percent'],
                'amount' => $cashback,
                'status' => SportsCashbackGrant::STATUS_ACTIVE,
                'source' => $source,
                'expires_at' => $settings['valid_days'] > 0 ? now()->addDays($settings['valid_days']) : null,
                'metadata' => [
                    'settled_tickets' => $calc['settled_tickets'],
                    'open_tickets_excluded' => $calc['open_tickets'],
                ],
            ]);

            // Play-only credit: increment `credits` only, leaving `withdrawable_balance` untouched.
            // BonusPlay automatically keeps this stake play-only when played on sportsbook/casino.
            $locked->increment('credits', $cashback);

            $pctLabel = rtrim(rtrim(number_format($settings['percent'], 2), '0'), '.');
            WalletTransaction::create([
                'ledger_key' => self::LEDGER_PREFIX.$window['key'].'-u'.$locked->id,
                'user_id' => $locked->id,
                'type' => 'bonus',
                'amount' => $cashback,
                'status' => 'success',
                'method' => 'sports_cashback',
                'reason' => $pctLabel.'% sportsbook cashback ('.$window['label'].', play-only)',
                'currency' => Money::code(),
                'source_type' => 'sports_cashback_grant',
                'source_id' => $grant->id,
                'metadata' => [
                    'period_key' => $window['key'],
                    'net_loss' => $calc['net_loss'],
                    'percent' => $settings['percent'],
                    'source' => $source,
                    'withdrawable' => false,
                    'expires_at' => $grant->expires_at?->toIso8601String(),
                ],
            ]);

            return $grant;
        });
    }

    /* ------------------------------------------------------------------ */
    /* Scheduler jobs: auto-payout & expiry                                */
    /* ------------------------------------------------------------------ */

    /**
     * Auto-credit eligible players for the last completed period when
     * `sports_cashback_auto_payout` is enabled (or triggered by an admin).
     * Bounded by both player count and wall-clock time so it stays safe inside
     * the 90-second `/api/system/tick` web-worker budget.
     *
     * @return array{paid: int, total: float, checked: int}
     */
    public function runAutoPayout(int $limit = 30, float $budgetSeconds = 25.0, bool $force = false, ?Carbon $now = null): array
    {
        $summary = ['paid' => 0, 'total' => 0.0, 'checked' => 0];
        if (! $this->enabled()) {
            return $summary;
        }

        $settings = $this->settings();
        if (! $force && ! $settings['auto_payout']) {
            return $summary;
        }

        $window = $this->lastCompletedPeriod($now);
        $deadline = microtime(true) + $budgetSeconds;

        $alreadyPaidIds = SportsCashbackGrant::query()
            ->where('period_key', $window['key'])
            ->pluck('user_id');

        $candidateIds = WinhouseTransaction::query()
            ->where('action', 'bet')
            ->whereBetween('created_at', [$window['start'], $window['end']])
            ->when($alreadyPaidIds->isNotEmpty(), fn ($q) => $q->whereNotIn('user_id', $alreadyPaidIds))
            ->select('user_id')
            ->distinct()
            ->limit($limit)
            ->pluck('user_id');

        if ($candidateIds->isEmpty()) {
            return $summary;
        }

        $users = User::query()
            ->whereIn('id', $candidateIds)
            ->where('role', User::ROLE_PLAYER)
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('member_type')->orWhere('member_type', '!=', 'shop'))
            ->get();

        $source = $force ? 'admin' : 'auto';
        foreach ($users as $user) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $summary['checked']++;
            try {
                $grant = $this->claim($user, $source, $now);
                if ($grant) {
                    $summary['paid']++;
                    $summary['total'] = round($summary['total'] + (float) $grant->amount, 2);
                }
            } catch (\Throwable $e) {
                Log::warning('Sportsbook cashback auto-payout skipped a player.', [
                    'user_id' => $user->id,
                    'period' => $window['key'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $summary;
    }

    /**
     * Expire overdue cashback grants, removing only unused play-only credit
     * (never withdrawable cash) and recording a `bonus_forfeit` ledger row.
     */
    public function expireDue(): int
    {
        if (! self::tablesReady()) {
            return 0;
        }

        $closed = 0;
        SportsCashbackGrant::query()
            ->active()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->select('user_id')
            ->distinct()
            ->pluck('user_id')
            ->each(function (int $userId) use (&$closed): void {
                try {
                    DB::transaction(function () use ($userId, &$closed): void {
                        $user = User::query()->lockForUpdate()->find($userId);
                        if (! $user) {
                            return;
                        }
                        $due = SportsCashbackGrant::query()
                            ->active()
                            ->where('user_id', $userId)
                            ->whereNotNull('expires_at')
                            ->where('expires_at', '<=', now())
                            ->lockForUpdate()
                            ->get();

                        foreach ($due as $grant) {
                            $locked = max(0.0, round((float) $user->credits - (float) $user->withdrawable_balance, 2));
                            $take = min($grant->remaining(), $locked);
                            if ($take > 0) {
                                $grant->forceFill(['forfeited' => round((float) $grant->forfeited + $take, 2)]);
                                $user->decrement('credits', $take);
                                $user->refresh();

                                WalletTransaction::create([
                                    'ledger_key' => 'sports-cashback-expire-'.$grant->id,
                                    'user_id' => $user->id,
                                    'type' => 'bonus_forfeit',
                                    'amount' => -$take,
                                    'status' => 'success',
                                    'method' => 'sports_cashback',
                                    'reason' => 'Sportsbook cashback expired',
                                    'currency' => Money::code(),
                                    'source_type' => 'sports_cashback_grant',
                                    'source_id' => $grant->id,
                                    'metadata' => ['reason' => 'expired', 'withdrawable' => false],
                                ]);
                            }

                            $grant->forceFill([
                                'status' => SportsCashbackGrant::STATUS_EXPIRED,
                                'forfeit_reason' => 'expired',
                                'closed_at' => now(),
                            ])->save();
                            $closed++;
                        }
                    });
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return $closed;
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    private function cashbackAmount(float $netLoss, array $settings): float
    {
        if ($netLoss <= 0 || $netLoss < $settings['min_loss'] || $settings['percent'] <= 0) {
            return 0.0;
        }

        $amount = round($netLoss * $settings['percent'] / 100, 2);
        if ($settings['max_amount'] > 0) {
            $amount = min($amount, $settings['max_amount']);
        }

        return $amount >= 0.01 ? round($amount, 2) : 0.0;
    }

    private function remainingDailyBudget(array $settings): ?float
    {
        if ($settings['daily_budget'] <= 0) {
            return null;
        }

        $today = (float) SportsCashbackGrant::query()
            ->where('created_at', '>=', now()->startOfDay())
            ->sum('amount');

        return max(0.0, round($settings['daily_budget'] - $today, 2));
    }

    /**
     * Fetch ticket statuses for one player in `[$start, $end]` from WinHouse.
     *
     * @return array{ok: bool, statuses: array<string, string>}
     */
    private function fetchPlayerTicketStatuses(int $userId, Carbon $start, Carbon $end): array
    {
        $statuses = [];
        $fromIso = $start->copy()->utc()->toIso8601String();
        // WinHouse `to` filter is exclusive; add 1 second to include bets at 23:59:59.
        $toIso = $end->copy()->addSecond()->utc()->toIso8601String();

        for ($page = 0; $page < 3; $page++) {
            $result = $this->ticketsClient->tickets([
                'player_id' => 'player_'.$userId,
                'from' => $fromIso,
                'to' => $toIso,
                'limit' => WinhouseTicketsClient::SCAN_LIMIT,
                'offset' => $page * WinhouseTicketsClient::SCAN_LIMIT,
            ], cacheSeconds: 30);

            if (! $result['ok']) {
                return ['ok' => false, 'statuses' => []];
            }

            foreach ($result['tickets'] as $ticket) {
                $id = (string) ($ticket['id'] ?? '');
                if ($id !== '' && (int) ($ticket['player_id'] ?? 0) === $userId) {
                    $statuses[$id] = strtolower((string) ($ticket['status'] ?? 'open'));
                }
            }

            if (count($result['tickets']) < WinhouseTicketsClient::SCAN_LIMIT) {
                break;
            }
        }

        return ['ok' => true, 'statuses' => $statuses];
    }
}
