<?php

namespace App\Http\Controllers;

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
        return view('pages.sports-cashback', [
            'summary' => $cashback->summaryFor($request->user()),
        ]);
    }

    public function claim(Request $request, SportsCashbackService $cashback): RedirectResponse
    {
        $data = $request->validate([
            'period_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $date = Carbon::createFromFormat('Y-m-d', $data['period_date'])->startOfDay();

        $claim = $cashback->claimForDate(
            $request->user(),
            $date,
            SportCashbackClaim::SOURCE_PLAYER_CLAIM,
            null
        );

        $balanceKind = $claim->isRealBalance() ? 'Real Withdrawable Balance' : 'Bonus Balance';

        return back()->with(
            'status',
            'Credited '.Money::format($claim->cashback_amount, 2).' Sports Cashback for '.$claim->period_date.' directly to your '.$balanceKind.'!'
        );
    }
}
