<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Models\SportCashbackClaim;
use App\Models\SportsCashbackGrant;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WinhouseTransaction;
use App\Support\Money;
use App\Support\TableGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daily Sports Betting Cashback Engine (10% Daily Net-Loss Cashback).
 *
 * - Accounts over `winhouse_transactions` (bets, wins, and voids) for each calendar day.
 * - Excludes agent walk-in counter accounts (`member_type === 'shop'`) and inactive accounts.
 * - Atomic row-locked payouts with idempotent `WalletTransaction::ledger_key` and
 *   unique `(user_id, period_date)` claim protection.
 * - Real Withdrawable Balance credit (0x wagering) by default, configurable by Admin
 *   to Bonus Balance (`credits` only).
 * - Both 1-click Player Self-Claim (for closed days within the claim window) and
 *   1-click Admin Daily Batch / Scheduled Artisan Command payout.
 * - Survives missing tables cleanly before migrations are applied.
 */
class SportsCashbackService
{
    public const DEFAULT_RATE_PCT = 10.0;
    public const DEFAULT_MIN_NET_LOSS = 200.0;
    public const DEFAULT_MAX_PAYOUT = 2000.0;
    public const DEFAULT_CLAIM_WINDOW_DAYS = 7;

    private static ?bool $schemaReady = null;

    /**
     * Live administrator-configurable rules.
     *
     * @return array{
     *   enabled: bool,
     *   rate_pct: float,
     *   min_net_loss: float,
     *   max_payout: float,
     *   credit_as_real: bool,
     *   claim_window_days: int
     * }
     */
    public function config(): array
    {
        return [
            'enabled' => PlatformSetting::valueFor('sport_cashback_enabled', '1') === '1',
            'rate_pct' => max(0.0, min(50.0, (float) PlatformSetting::valueFor('sport_cashback_rate_pct', self::DEFAULT_RATE_PCT))),
            'min_net_loss' => max(0.0, (float) PlatformSetting::valueFor('sport_cashback_min_loss', self::DEFAULT_MIN_NET_LOSS)),
            'max_payout' => max(0.0, (float) PlatformSetting::valueFor('sport_cashback_max_payout', self::DEFAULT_MAX_PAYOUT)),
            'credit_as_real' => PlatformSetting::valueFor('sport_cashback_real_balance', '1') === '1',
            'claim_window_days' => max(1, min(30, (int) PlatformSetting::valueFor('sport_cashback_claim_days', self::DEFAULT_CLAIM_WINDOW_DAYS))),
        ];
    }

    public function hasSchema(): bool
    {
        return self::tablesReady();
    }

    public static function tablesReady(): bool
    {
        if (self::$schemaReady === null) {
            self::$schemaReady = TableGuard::has('sport_cashback_claims');
        }

        return self::$schemaReady;
    }

    public static function resetTableCheck(): void
    {
        self::$schemaReady = null;
        TableGuard::flush('sport_cashback_claims');
        TableGuard::flush('sports_cashback_grants');
        TableGuard::flush('winhouse_transactions');
    }

    public function isEligibleUser(User $user): bool
    {
        return $user->role === User::ROLE_PLAYER
            && (bool) $user->active
            && (string) ($user->member_type ?? '') !== 'shop';
    }

    /**
     * Calculate settled sports betting totals, net loss, and cashback amount for a player on one calendar day.
     *
     * @return array{
     *   period_date: string,
     *   tickets_count: int,
     *   total_staked: float,
     *   total_won: float,
     *   total_void: float,
     *   net_loss: float,
     *   rate_pct: float,
     *   raw_cashback: float,
     *   cashback_amount: float,
     *   eligible: bool,
     *   remaining_to_qualify: float,
     *   progress_pct: int,
     *   capped: bool
     * }
     */
    public function dailyMetricsForUser(User $user, Carbon $date, ?array $config = null): array
    {
        $cfg = $config ?? $this->config();
        $periodDate = $date->toDateString();

        $totalStaked = 0.0;
        $totalWon = 0.0;
        $totalVoid = 0.0;
        $ticketsCount = 0;

        if ($this->isEligibleUser($user) && TableGuard::has('winhouse_transactions')) {
            $start = $date->copy()->startOfDay();
            $end = $date->copy()->endOfDay();

            $bets = WinhouseTransaction::query()
                ->where('user_id', $user->id)
                ->where('action', 'bet')
                ->whereBetween('created_at', [$start, $end])
                ->get(['id', 'ticket_id', 'amount', 'metadata']);

            // Exclude bets explicitly marked open in callback metadata
            $settledBets = $bets->filter(function (WinhouseTransaction $bet): bool {
                $cbStatus = strtolower((string) ($bet->metadata['callback']['status'] ?? ''));

                return $cbStatus !== 'open';
            });

            $ticketsCount = $settledBets->count();
            $totalStaked = round((float) $settledBets->sum('amount'), 2);

            $ticketIds = $settledBets->pluck('ticket_id')->filter()->unique()->values();

            if ($ticketIds->isNotEmpty()) {
                $totalWon = round((float) WinhouseTransaction::query()
                    ->where('user_id', $user->id)
                    ->where('action', 'win')
                    ->whereIn('ticket_id', $ticketIds)
                    ->sum('amount'), 2);

                $totalVoid = round((float) WinhouseTransaction::query()
                    ->where('user_id', $user->id)
                    ->where('action', 'void')
                    ->whereIn('ticket_id', $ticketIds)
                    ->sum('amount'), 2);
            }

            // Include any win/void rows on the same day that have no ticket_id
            $unlinkedWon = (float) WinhouseTransaction::query()
                ->where('user_id', $user->id)
                ->where('action', 'win')
                ->whereNull('ticket_id')
                ->whereBetween('created_at', [$start, $end])
                ->sum('amount');

            $unlinkedVoid = (float) WinhouseTransaction::query()
                ->where('user_id', $user->id)
                ->where('action', 'void')
                ->whereNull('ticket_id')
                ->whereBetween('created_at', [$start, $end])
                ->sum('amount');

            $totalWon = round($totalWon + $unlinkedWon, 2);
            $totalVoid = round($totalVoid + $unlinkedVoid, 2);
        }

        $netLoss = max(0.0, round($totalStaked - $totalWon - $totalVoid, 2));
        $minLoss = $cfg['min_net_loss'];
        $ratePct = $cfg['rate_pct'];
        $maxPayout = $cfg['max_payout'];

        $rawCashback = round($netLoss * ($ratePct / 100), 2);
        $eligible = $cfg['enabled'] && $ratePct > 0 && $netLoss >= $minLoss && $rawCashback > 0;
        $capped = $eligible && $maxPayout > 0 && $rawCashback > $maxPayout;
        $cashbackAmount = $eligible
            ? ($maxPayout > 0 ? min($maxPayout, $rawCashback) : $rawCashback)
            : 0.0;

        $remaining = max(0.0, round($minLoss - $netLoss, 2));
        $progressPct = $minLoss > 0
            ? (int) min(100, max(0, round(($netLoss / $minLoss) * 100)))
            : ($netLoss > 0 ? 100 : 0);

        return [
            'period_date' => $periodDate,
            'tickets_count' => $ticketsCount,
            'total_staked' => $totalStaked,
            'total_won' => $totalWon,
            'total_void' => $totalVoid,
            'net_loss' => $netLoss,
            'rate_pct' => $ratePct,
            'raw_cashback' => $rawCashback,
            'cashback_amount' => round($cashbackAmount, 2),
            'eligible' => $eligible,
            'remaining_to_qualify' => $remaining,
            'progress_pct' => $progressPct,
            'capped' => $capped,
        ];
    }

    /**
     * Full Sports Cashback dashboard payload for a player (or guest if $user is null).
     *
     * @return array<string, mixed>
     */
    public function summaryFor(?User $user): array
    {
        $cfg = $this->config();
        $hasSchema = $this->hasSchema();

        if (! $user) {
            return [
                'config' => $cfg,
                'has_schema' => $hasSchema,
                'eligible_user' => false,
                'today' => null,
                'yesterday' => null,
                'claimable_days' => [],
                'total_claimable' => 0.0,
                'lifetime_claimed' => 0.0,
                'history' => collect(),
            ];
        }

        $eligibleUser = $this->isEligibleUser($user);
        $today = $this->dailyMetricsForUser($user, now(), $cfg);
        $yesterdayDate = now()->subDay();
        $yesterday = $this->dailyMetricsForUser($user, $yesterdayDate, $cfg);

        $windowStart = now()->subDays($cfg['claim_window_days'])->toDateString();
        $claimedDates = [];
        $lifetimeClaimed = 0.0;
        $history = collect();

        if ($hasSchema) {
            $claimedDates = SportCashbackClaim::query()
                ->where('user_id', $user->id)
                ->where('period_date', '>=', $windowStart)
                ->pluck('period_date')
                ->flip()
                ->all();

            $lifetimeClaimed = round((float) SportCashbackClaim::query()
                ->where('user_id', $user->id)
                ->sum('cashback_amount'), 2);

            $history = SportCashbackClaim::query()
                ->where('user_id', $user->id)
                ->latest('period_date')
                ->latest('id')
                ->limit(14)
                ->get();
        }

        $claimableDays = [];
        $totalClaimable = 0.0;

        if ($eligibleUser) {
            for ($daysAgo = 1; $daysAgo <= $cfg['claim_window_days']; $daysAgo++) {
                $d = now()->subDays($daysAgo);
                $dKey = $d->toDateString();
                if (isset($claimedDates[$dKey])) {
                    continue;
                }
                $metrics = $daysAgo === 1 ? $yesterday : $this->dailyMetricsForUser($user, $d, $cfg);
                if ($metrics['eligible'] && $metrics['cashback_amount'] > 0) {
                    $claimableDays[] = $metrics;
                    $totalClaimable = round($totalClaimable + $metrics['cashback_amount'], 2);
                }
            }
        }

        $yesterday['already_claimed'] = isset($claimedDates[$yesterdayDate->toDateString()]);

        return [
            'config' => $cfg,
            'has_schema' => $hasSchema,
            'eligible_user' => $eligibleUser,
            'today' => $today,
            'yesterday' => $yesterday,
            'claimable_days' => $claimableDays,
            'total_claimable' => $totalClaimable,
            'lifetime_claimed' => $lifetimeClaimed,
            'history' => $history,
        ];
    }

    /**
     * Atomically verify eligibility and credit daily sports cashback for a closed day.
     */
    public function claimForDate(
        User $user,
        Carbon $date,
        string $source = SportCashbackClaim::SOURCE_PLAYER_CLAIM,
        ?User $issuedBy = null,
    ): SportCashbackClaim {
        if (! $this->hasSchema()) {
            throw ValidationException::withMessages([
                'cashback' => 'Sports Cashback table is not migrated yet. Please ask an administrator to run pending migrations.',
            ]);
        }

        $cfg = $this->config();
        if (! $cfg['enabled']) {
            throw ValidationException::withMessages([
                'cashback' => 'Daily Sports Cashback is currently paused by the operator.',
            ]);
        }

        if (! $this->isEligibleUser($user)) {
            throw ValidationException::withMessages([
                'cashback' => 'This account is not eligible for Daily Sports Cashback.',
            ]);
        }

        $targetDay = $date->copy()->startOfDay();
        $todayStart = now()->startOfDay();

        if (! $targetDay->lt($todayStart)) {
            throw ValidationException::withMessages([
                'period_date' => 'Today\'s sports bets are still settling. Cashback unlocks once the day closes (at midnight).',
            ]);
        }

        if ($source === SportCashbackClaim::SOURCE_PLAYER_CLAIM) {
            $earliestAllowed = $todayStart->copy()->subDays($cfg['claim_window_days']);
            if ($targetDay->lt($earliestAllowed)) {
                throw ValidationException::withMessages([
                    'period_date' => 'Claims are available for the last '.$cfg['claim_window_days'].' closed days.',
                ]);
            }
        }

        $periodDate = $targetDay->toDateString();

        return DB::transaction(function () use ($user, $targetDay, $periodDate, $cfg, $source, $issuedBy): SportCashbackClaim {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);

            if (! $this->isEligibleUser($lockedUser)) {
                throw ValidationException::withMessages([
                    'cashback' => 'This account is not eligible for Daily Sports Cashback.',
                ]);
            }

            $exists = SportCashbackClaim::query()
                ->where('user_id', $lockedUser->id)
                ->where('period_date', $periodDate)
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'cashback' => 'Sports Cashback for '.$periodDate.' has already been credited.',
                ]);
            }

            $metrics = $this->dailyMetricsForUser($lockedUser, $targetDay, $cfg);

            if (! $metrics['eligible'] || $metrics['cashback_amount'] <= 0) {
                throw ValidationException::withMessages([
                    'cashback' => 'Not eligible for '.$periodDate.' — minimum net loss is '.Money::format($cfg['min_net_loss'], 2).' (your settled net loss was '.Money::format($metrics['net_loss'], 2).').',
                ]);
            }

            $amountStr = number_format($metrics['cashback_amount'], 2, '.', '');
            $creditType = $cfg['credit_as_real']
                ? SportCashbackClaim::CREDIT_REAL
                : SportCashbackClaim::CREDIT_BONUS;

            $claim = SportCashbackClaim::create([
                'user_id' => $lockedUser->id,
                'period_date' => $periodDate,
                'total_staked' => number_format($metrics['total_staked'], 2, '.', ''),
                'total_won' => number_format($metrics['total_won'], 2, '.', ''),
                'total_void' => number_format($metrics['total_void'], 2, '.', ''),
                'net_loss' => number_format($metrics['net_loss'], 2, '.', ''),
                'rate_pct' => number_format($metrics['rate_pct'], 2, '.', ''),
                'cashback_amount' => $amountStr,
                'credit_type' => $creditType,
                'source' => $source,
                'issued_by_user_id' => $issuedBy?->id,
                'claimed_at' => now(),
            ]);

            $lockedUser->increment('credits', $amountStr);
            if ($cfg['credit_as_real']) {
                $lockedUser->increment('withdrawable_balance', $amountStr);
            }

            $tx = WalletTransaction::create([
                'ledger_key' => 'sport-cashback-'.$lockedUser->id.'-'.$periodDate,
                'user_id' => $lockedUser->id,
                'type' => 'bonus',
                'amount' => $amountStr,
                'status' => 'success',
                'method' => 'sports_cashback',
                'reason' => 'Daily Sports Cashback ('.$periodDate.' · '.rtrim(rtrim(number_format($cfg['rate_pct'], 2, '.', ''), '0'), '.').'% · '.($cfg['credit_as_real'] ? 'Real Balance' : 'Bonus').')',
                'currency' => Money::code(),
                'source_type' => 'sport_cashback',
                'source_id' => $claim->id,
                'metadata' => [
                    'period_date' => $periodDate,
                    'net_loss' => $metrics['net_loss'],
                    'rate_pct' => $cfg['rate_pct'],
                    'source' => $source,
                    'withdrawable' => $cfg['credit_as_real'],
                ],
            ]);

            $claim->update(['wallet_transaction_id' => $tx->id]);
            WalletReconciliationService::forgetCachedAnomalyCount();

            return $claim->fresh(['walletTransaction']);
        });
    }

    /**
     * Preview all unclaimed eligible players and liability for a given closed date (used by Admin panel & Batch Issuer).
     *
     * @return array{
     *   period_date: string,
     *   eligible_count: int,
     *   total_liability: float,
     *   already_claimed_count: int,
     *   already_paid_amount: float,
     *   candidates: list<array{user: User, metrics: array<string, mixed>}>
     * }
     */
    public function eligibleSummaryForDate(Carbon $date): array
    {
        $cfg = $this->config();
        $periodDate = $date->toDateString();
        $start = $date->copy()->startOfDay();
        $end = $date->copy()->endOfDay();

        $alreadyClaimedIds = [];
        $alreadyClaimedCount = 0;
        $alreadyPaidAmount = 0.0;

        if ($this->hasSchema()) {
            $claimedRows = SportCashbackClaim::query()
                ->where('period_date', $periodDate)
                ->get(['user_id', 'cashback_amount']);
            $alreadyClaimedIds = $claimedRows->pluck('user_id')->flip()->all();
            $alreadyClaimedCount = $claimedRows->count();
            $alreadyPaidAmount = round((float) $claimedRows->sum('cashback_amount'), 2);
        }

        if (! TableGuard::has('winhouse_transactions')) {
            return [
                'period_date' => $periodDate,
                'eligible_count' => 0,
                'total_liability' => 0.0,
                'already_claimed_count' => $alreadyClaimedCount,
                'already_paid_amount' => $alreadyPaidAmount,
                'candidates' => [],
            ];
        }

        $userIds = WinhouseTransaction::query()
            ->whereNotNull('user_id')
            ->where('action', 'bet')
            ->whereBetween('created_at', [$start, $end])
            ->distinct()
            ->pluck('user_id')
            ->filter(fn ($id) => ! isset($alreadyClaimedIds[$id]))
            ->values();

        $users = $userIds->isNotEmpty()
            ? User::query()
                ->whereIn('id', $userIds)
                ->where('role', User::ROLE_PLAYER)
                ->where('active', true)
                ->where(fn ($q) => $q->whereNull('member_type')->orWhere('member_type', '!=', 'shop'))
                ->get()
            : collect();

        $candidates = [];
        $totalLiability = 0.0;

        foreach ($users as $user) {
            $metrics = $this->dailyMetricsForUser($user, $date, $cfg);
            if (! $metrics['eligible'] || $metrics['cashback_amount'] <= 0) {
                continue;
            }

            $candidates[] = [
                'user' => $user,
                'metrics' => $metrics,
            ];
            $totalLiability = round($totalLiability + $metrics['cashback_amount'], 2);
        }

        usort($candidates, fn (array $a, array $b) => $b['metrics']['cashback_amount'] <=> $a['metrics']['cashback_amount']);

        return [
            'period_date' => $periodDate,
            'eligible_count' => count($candidates),
            'total_liability' => $totalLiability,
            'already_claimed_count' => $alreadyClaimedCount,
            'already_paid_amount' => $alreadyPaidAmount,
            'candidates' => $candidates,
        ];
    }

    /**
     * Issue daily sports cashback to every eligible unclaimed player for a closed date.
     *
     * @return array{period_date: string, issued_count: int, total_paid: float, skipped_count: int}
     */
    public function issueBatchForDate(
        Carbon $date,
        string $source = SportCashbackClaim::SOURCE_ADMIN_BATCH,
        ?User $admin = null,
    ): array {
        if (! $this->hasSchema()) {
            throw ValidationException::withMessages([
                'cashback' => 'Sports Cashback table is not migrated yet. Please run migrations in Configuration.',
            ]);
        }

        $targetDay = $date->copy()->startOfDay();
        if (! $targetDay->lt(now()->startOfDay())) {
            throw ValidationException::withMessages([
                'date' => 'Select a closed date before today so all matches have settled.',
            ]);
        }

        $preview = $this->eligibleSummaryForDate($targetDay);
        $issuedCount = 0;
        $skippedCount = 0;
        $totalPaid = 0.0;

        foreach ($preview['candidates'] as $entry) {
            try {
                $claim = $this->claimForDate($entry['user'], $targetDay, $source, $admin);
                $issuedCount++;
                $totalPaid = round($totalPaid + (float) $claim->cashback_amount, 2);
            } catch (ValidationException) {
                $skippedCount++;
            }
        }

        return [
            'period_date' => $targetDay->toDateString(),
            'issued_count' => $issuedCount,
            'total_paid' => $totalPaid,
            'skipped_count' => $skippedCount,
        ];
    }

    /**
     * Expire any legacy time-limited play-only grants in `sports_cashback_grants`
     * if that table exists, removing only unused play-only credit and never
     * touching withdrawable cash.
     */
    public function expireDue(): int
    {
        if (! TableGuard::has('sports_cashback_grants')) {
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
}
