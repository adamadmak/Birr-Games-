<?php

namespace App\Http\Controllers\Admin;

use App\Models\Game;
use App\Models\GameRound;
use App\Models\User;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CasinoReportController
{
    public function index(Request $request): View
    {
        $tab = in_array($request->string('tab')->toString(), ['summary', 'game', 'user', 'user-game'], true)
            ? $request->string('tab')->toString()
            : 'summary';
        [$from, $to, $period] = $this->dateRange($request);
        $search = trim($request->string('search')->toString());

        $gameNames = Game::query()->pluck('title', 'slug');
        $roundSummary = GameRound::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('COUNT(*) AS bet_count, COALESCE(SUM(stake), 0) AS bet_amount, COALESCE(SUM(payout), 0) AS payout_amount')
            ->first();
        $rollbackSummary = WalletTransaction::query()
            ->where('type', 'rollback')
            ->where('status', 'success')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('COALESCE(SUM(ABS(amount)), 0) AS total')
            ->first();

        $summary = [
            'bet_count' => (int) $roundSummary->bet_count,
            'bet_amount' => (float) $roundSummary->bet_amount,
            'payout_amount' => (float) $roundSummary->payout_amount,
            'rollback_amount' => (float) $rollbackSummary->total,
        ];
        $summary['ggr'] = $summary['bet_amount'] - $summary['payout_amount'];

        $rows = collect();
        if ($tab !== 'summary') {
            $rows = $this->aggregateSql($from, $to, $gameNames, $tab);
            $rows = $this->filterRows($rows, $request, $search, $tab);
            $rows = $this->sortRows($rows, $request);
        }

        return view('admin.casino.report', [
            'tab' => $tab,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'search' => $search,
            'summary' => $summary,
            'rows' => $this->paginate($rows, $request),
            'games' => $gameNames->sort()->values(),
        ]);
    }

    private function dateRange(Request $request): array
    {
        $period = $request->string('period')->toString();
        $today = Carbon::today();

        if ($request->filled('date_from') || $request->filled('date_to')) {
            try {
                $from = Carbon::parse($request->input('date_from', $request->input('date_to')))->startOfDay();
                $to = Carbon::parse($request->input('date_to', $request->input('date_from')))->endOfDay();
            } catch (\Throwable) {
                $from = $today->copy()->startOfDay();
                $to = $today->copy()->endOfDay();
            }
            return [$from, $to, 'custom'];
        }

        return match ($period) {
            'week' => [$today->copy()->startOfWeek(), $today->copy()->endOfDay(), 'week'],
            'month' => [$today->copy()->startOfMonth(), $today->copy()->endOfDay(), 'month'],
            default => [$today->copy()->startOfDay(), $today->copy()->endOfDay(), 'today'],
        };
    }

    /**
     * Aggregate game_rounds in SQL instead of hydrating every round row (and its
     * JSON result column) into PHP memory. Keeps peak worker memory bounded on
     * 512 MiB containers even across month-long date ranges.
     */
    private function aggregateSql(Carbon $from, Carbon $to, Collection $games, string $tab): Collection
    {
        $select = match ($tab) {
            'game' => 'game, DATE(created_at) AS report_date',
            'user' => 'user_id, DATE(created_at) AS report_date',
            default => 'user_id, game, DATE(created_at) AS report_date',
        };
        $groupBy = match ($tab) {
            'game' => ['game', DB::raw('DATE(created_at)')],
            'user' => ['user_id', DB::raw('DATE(created_at)')],
            default => ['user_id', 'game', DB::raw('DATE(created_at)')],
        };

        $grouped = DB::table('game_rounds')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw($select.', COUNT(*) AS bet_count, COALESCE(SUM(stake), 0) AS bet_amount, COALESCE(SUM(payout), 0) AS payout_amount, SUM(CASE WHEN payout > 0 THEN 1 ELSE 0 END) AS payout_count')
            ->groupBy($groupBy)
            ->get();

        if ($grouped->isEmpty()) {
            return collect();
        }

        // Rollbacks grouped by the same bucket key.
        $rbSelect = match ($tab) {
            'game' => 'game_rounds.game AS rb_game, DATE(game_rounds.created_at) AS report_date',
            'user' => 'game_rounds.user_id AS rb_user_id, DATE(game_rounds.created_at) AS report_date',
            default => 'game_rounds.user_id AS rb_user_id, game_rounds.game AS rb_game, DATE(game_rounds.created_at) AS report_date',
        };
        $rbGroupBy = match ($tab) {
            'game' => ['game_rounds.game', DB::raw('DATE(game_rounds.created_at)')],
            'user' => ['game_rounds.user_id', DB::raw('DATE(game_rounds.created_at)')],
            default => ['game_rounds.user_id', 'game_rounds.game', DB::raw('DATE(game_rounds.created_at)')],
        };

        $rollbacks = DB::table('wallet_transactions')
            ->join('game_rounds', 'game_rounds.id', '=', 'wallet_transactions.source_id')
            ->where('wallet_transactions.type', 'rollback')
            ->where('wallet_transactions.status', 'success')
            ->where('wallet_transactions.source_type', 'game_round')
            ->whereBetween('wallet_transactions.created_at', [$from, $to])
            ->selectRaw($rbSelect.', COALESCE(SUM(ABS(wallet_transactions.amount)), 0) AS rollback_amount, COUNT(DISTINCT wallet_transactions.source_id) AS rollback_count')
            ->groupBy($rbGroupBy)
            ->get()
            ->keyBy(fn (object $r): string => match ($tab) {
                'game' => $r->rb_game.'|'.$r->report_date,
                'user' => $r->rb_user_id.'|'.$r->report_date,
                default => $r->rb_user_id.'|'.$r->rb_game.'|'.$r->report_date,
            });

        $users = $tab === 'game'
            ? collect()
            : User::query()
                ->whereIn('id', $grouped->pluck('user_id')->filter()->unique()->all())
                ->get(['id', 'name', 'first_name', 'last_name', 'phone', 'username'])
                ->keyBy('id');

        return $grouped->map(function (object $row) use ($rollbacks, $games, $users, $tab): array {
            $userId = isset($row->user_id) ? (int) $row->user_id : null;
            $gameSlug = isset($row->game) ? (string) $row->game : '';
            $date = (string) $row->report_date;
            $key = match ($tab) {
                'game' => $gameSlug.'|'.$date,
                'user' => $userId.'|'.$date,
                default => $userId.'|'.$gameSlug.'|'.$date,
            };

            $rb = $rollbacks->get($key);
            $user = $userId ? $users->get($userId) : null;
            $betAmount = (float) $row->bet_amount;
            $payoutAmount = (float) $row->payout_amount;
            $ggr = $betAmount - $payoutAmount;

            return [
                'user_id' => $userId,
                'name' => $user?->name ?? 'Deleted member',
                'phone' => $user?->phone ?: '-',
                'game' => $gameSlug !== '' ? $games->get($gameSlug, str($gameSlug)->replace('-', ' ')->title()->toString()) : '-',
                'game_slug' => $gameSlug,
                'bet_amount' => $betAmount,
                'payout_amount' => $payoutAmount,
                'rollback_amount' => $rb ? (float) $rb->rollback_amount : 0.0,
                'rollback_count' => $rb ? (int) $rb->rollback_count : 0,
                'bet_count' => (int) $row->bet_count,
                'payout_count' => (int) $row->payout_count,
                'ggr' => $ggr,
                'ggr_percentage' => $betAmount > 0 ? $ggr / $betAmount : 0,
                'date' => $date,
            ];
        })->values();
    }

    private function filterRows(Collection $rows, Request $request, string $search, string $tab): Collection
    {
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(function (array $row) use ($needle, $tab): bool {
                $haystack = $tab === 'game'
                    ? $row['game']
                    : implode(' ', [$row['name'], $row['phone'], $tab === 'user-game' ? $row['game'] : '']);
                return str_contains(mb_strtolower($haystack), $needle);
            });
        }

        if ($request->filled('game')) {
            $game = mb_strtolower($request->string('game')->toString());
            $rows = $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['game']), $game));
        }

        foreach (['bet_amount', 'bet_count', 'ggr', 'ggr_percentage', 'payout_amount', 'payout_count', 'rollback_amount', 'rollback_count'] as $field) {
            if ($request->filled($field.'_min')) {
                $minimum = (float) $request->input($field.'_min');
                $rows = $rows->where($field, '>=', $minimum);
            }
            if ($request->filled($field.'_max')) {
                $maximum = (float) $request->input($field.'_max');
                $rows = $rows->where($field, '<=', $maximum);
            }
        }

        return $rows->values();
    }

    private function sortRows(Collection $rows, Request $request): Collection
    {
        $sort = $request->string('sort')->toString();
        $allowed = ['name', 'game', 'phone', 'bet_amount', 'payout_amount', 'rollback_amount', 'bet_count', 'payout_count', 'ggr', 'ggr_percentage', 'date'];
        $sort = in_array($sort, $allowed, true) ? $sort : 'date';
        $descending = $request->string('direction')->toString() !== 'asc';

        return $rows->sortBy($sort, SORT_REGULAR, $descending)->values();
    }

    private function paginate(Collection $rows, Request $request): LengthAwarePaginator
    {
        $perPage = in_array((int) $request->input('per_page', 10), [10, 25, 50], true)
            ? (int) $request->input('per_page', 10)
            : 10;
        $page = max(1, (int) $request->input('page', 1));

        return (new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        ))->withQueryString();
    }
}
