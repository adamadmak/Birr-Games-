<?php

namespace App\Http\Controllers\Admin;

use App\Models\PlatformSetting;
use App\Models\SportCashbackClaim;
use App\Services\SportsCashbackService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class SportsCashbackController
{
    public function index(Request $request, SportsCashbackService $cashback): View
    {
        $selectedDateStr = trim((string) $request->query('date', now()->subDay()->toDateString()));
        try {
            $selectedDate = Carbon::createFromFormat('Y-m-d', $selectedDateStr)->startOfDay();
            if (! $selectedDate->lt(now()->startOfDay())) {
                $selectedDate = now()->subDay()->startOfDay();
            }
        } catch (\Throwable) {
            $selectedDate = now()->subDay()->startOfDay();
        }

        $hasTable = $cashback->hasSchema();
        $config = $cashback->config();
        $preview = $cashback->eligibleSummaryForDate($selectedDate);

        $totalPaidAllTime = 0.0;
        $totalClaimsCount = 0;
        $claims = collect();

        if ($hasTable) {
            $totalPaidAllTime = round((float) SportCashbackClaim::query()->sum('cashback_amount'), 2);
            $totalClaimsCount = SportCashbackClaim::query()->count();
            $claims = SportCashbackClaim::query()
                ->with(['user:id,name,phone,username', 'issuedBy:id,name'])
                ->latest('period_date')
                ->latest('id')
                ->limit(40)
                ->get();
        }

        return view('admin.sports-cashback.index', [
            'hasTable' => $hasTable,
            'config' => $config,
            'selectedDate' => $selectedDate->toDateString(),
            'preview' => $preview,
            'totalPaidAllTime' => $totalPaidAllTime,
            'totalClaimsCount' => $totalClaimsCount,
            'claims' => $claims,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sport_cashback_enabled' => ['nullable', 'boolean'],
            'sport_cashback_rate_pct' => ['required', 'numeric', 'min:1', 'max:50'],
            'sport_cashback_min_loss' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'sport_cashback_max_payout' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'sport_cashback_real_balance' => ['nullable', 'boolean'],
            'sport_cashback_claim_days' => ['required', 'integer', 'min:1', 'max:30'],
        ]);

        $pairs = [
            'sport_cashback_enabled' => $request->boolean('sport_cashback_enabled') ? '1' : '0',
            'sport_cashback_rate_pct' => (string) round((float) $data['sport_cashback_rate_pct'], 2),
            'sport_cashback_min_loss' => (string) round((float) $data['sport_cashback_min_loss'], 2),
            'sport_cashback_max_payout' => (string) round((float) $data['sport_cashback_max_payout'], 2),
            'sport_cashback_real_balance' => $request->boolean('sport_cashback_real_balance') ? '1' : '0',
            'sport_cashback_claim_days' => (string) ((int) $data['sport_cashback_claim_days']),
        ];

        foreach ($pairs as $key => $value) {
            PlatformSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        }
        PlatformSetting::flushValueCache();

        return back()->with('admin_status', 'Daily Sports Cashback settings saved.');
    }

    public function issueBatch(Request $request, SportsCashbackService $cashback): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        $targetDate = Carbon::createFromFormat('Y-m-d', $data['date'])->startOfDay();
        $result = $cashback->issueBatchForDate(
            $targetDate,
            SportCashbackClaim::SOURCE_ADMIN_BATCH,
            $request->user()
        );

        if ($result['issued_count'] === 0) {
            return back()->with(
                'admin_status',
                'No unclaimed eligible players found for '.$result['period_date'].'.'
            );
        }

        return back()->with(
            'admin_status',
            sprintf(
                'Issued Daily Sports Cashback for %s to %d player(s) totaling %s.',
                $result['period_date'],
                $result['issued_count'],
                Money::format($result['total_paid'], 2)
            )
        );
    }
}
