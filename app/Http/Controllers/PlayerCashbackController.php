<?php

namespace App\Http\Controllers;

use App\Models\SportCashbackClaim;
use App\Services\SportsCashbackService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class PlayerCashbackController
{
    public function claim(Request $request, SportsCashbackService $cashback): RedirectResponse
    {
        $periodDate = trim((string) $request->input('period_date', ''));

        try {
            $date = $periodDate !== ''
                ? Carbon::createFromFormat('Y-m-d', $periodDate)->startOfDay()
                : now()->subDay()->startOfDay();
        } catch (\Throwable) {
            return back()->with('error', __('Invalid cashback date selected.'));
        }

        try {
            $claim = $cashback->claimForDate(
                $request->user(),
                $date,
                SportCashbackClaim::SOURCE_PLAYER_CLAIM,
                null
            );
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first() ?: __('No sportsbook cashback is available to claim right now.');

            return back()->with('error', $message);
        }

        $balanceKind = $claim->isRealBalance() ? __('Real Withdrawable Balance') : __('Bonus Balance');

        return back()->with('status', __('Sportsbook cashback of :amount has been credited to your :balance.', [
            'amount' => Money::exact($claim->cashback_amount),
            'balance' => $balanceKind,
        ]));
    }
}
