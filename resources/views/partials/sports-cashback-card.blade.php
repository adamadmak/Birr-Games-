@if (! empty($cashbackSummary) && ! empty($cashbackSummary['config']['enabled']))
    @php
        $cb = $cashbackSummary;
        $cfg = $cb['config'];
        $pct = rtrim(rtrim(number_format((float) $cfg['rate_pct'], 2, '.', ''), '0'), '.');
        $claimableDays = $cb['claimable_days'] ?? [];
        $totalClaimable = (float) ($cb['total_claimable'] ?? 0);
        $firstDay = $claimableDays[0] ?? null;
        $yesterday = $cb['yesterday'] ?? null;
        $hasClaimable = $totalClaimable >= 0.01 && $firstDay !== null;
        $alreadyClaimedYesterday = ! empty($yesterday['already_claimed']);
        $showOnBets = request()->routeIs('player.bets');
    @endphp
    @if ($hasClaimable || $showOnBets)
        <section class="sports-cashback-card {{ $hasClaimable ? 'is-claimable' : ($alreadyClaimedYesterday ? 'is-claimed' : '') }}" aria-label="{{ __('Sports Cashback') }}">
            <div class="sports-cashback-copy">
                <span class="sports-cashback-badge">{{ __('Daily') }} {{ $pct }}% {{ __('Cashback') }}</span>
                @if ($hasClaimable)
                    <strong>{{ __('Claim :amount cashback', ['amount' => \App\Support\Money::exact($totalClaimable)]) }}</strong>
                    <p>
                        {{ count($claimableDays) === 1
                            ? __('Based on :loss settled sports net loss (:date). Credited to your :mode.', [
                                'loss' => \App\Support\Money::exact($firstDay['net_loss']),
                                'date' => $firstDay['period_date'],
                                'mode' => $cfg['credit_as_real'] ? __('Real Balance') : __('Bonus Balance'),
                            ])
                            : __('You have :count unclaimed eligible days ready in your Sports Cashback hub.', ['count' => count($claimableDays)]) }}
                    </p>
                @elseif ($alreadyClaimedYesterday)
                    <strong>{{ __('Yesterday\'s cashback credited') }}</strong>
                    <p>{{ __('Track today\'s live progress and view your payout history on the Sports Cashback hub.') }}</p>
                @else
                    <strong>{{ __('Up to :pct% back daily on settled sports losses', ['pct' => $pct]) }}</strong>
                    <p>{{ __('Min :min daily net loss · up to :max/day in :mode.', [
                        'min' => \App\Support\Money::format($cfg['min_net_loss'], 0),
                        'max' => $cfg['max_payout'] > 0 ? \App\Support\Money::format($cfg['max_payout'], 0) : __('Unlimited'),
                        'mode' => $cfg['credit_as_real'] ? __('Real Balance') : __('Bonus Balance'),
                    ]) }}</p>
                @endif
            </div>
            <div class="sports-cashback-action">
                @if ($hasClaimable && count($claimableDays) === 1)
                    <form method="POST" action="{{ route('sports-cashback.claim') }}">
                        @csrf
                        <input type="hidden" name="period_date" value="{{ $firstDay['period_date'] }}">
                        <button type="submit" class="button button-primary cashback-claim-btn">{{ __('Claim :amount', ['amount' => \App\Support\Money::exact($firstDay['cashback_amount'])]) }}</button>
                    </form>
                @elseif ($hasClaimable)
                    <a class="button button-primary" href="{{ route('sports-cashback.index') }}">{{ __('Claim :amount', ['amount' => \App\Support\Money::exact($totalClaimable)]) }}</a>
                @elseif ($alreadyClaimedYesterday)
                    <a class="button button-soft" href="{{ route('sports-cashback.index') }}">{{ __('View History') }}</a>
                @else
                    <a class="button button-soft" href="{{ route('sports-cashback.index') }}">{{ __('Track & Rules') }}</a>
                @endif
            </div>
        </section>
    @endif
@endif
