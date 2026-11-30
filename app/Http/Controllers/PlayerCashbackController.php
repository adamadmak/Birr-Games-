<?php

namespace App\Http\Controllers;

use App\Services\SportsCashbackService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PlayerCashbackController
{
    public function claim(Request $request, SportsCashbackService $cashback): RedirectResponse
    {
        try {
            $grant = $cashback->claim($request->user(), 'player');
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        if (! $grant) {
            return back()->with('error', __('No sportsbook cashback is available to claim right now.'));
        }

        return back()->with('status', __('Sportsbook cashback of :amount has been credited to your play balance.', [
            'amount' => Money::exact($grant->amount),
        ]));
    }
}
