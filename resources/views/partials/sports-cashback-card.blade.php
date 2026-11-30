@if (! empty($cashbackSummary))
    @php
        $cb = $cashbackSummary;
        $pct = rtrim(rtrim(number_format((float) $cb['settings']['percent'], 2), '0'), '.');
        $periodWord = $cb['period']['period'] === 'daily' ? __('Daily') : __('Weekly');
    @endphp
    <section class="sports-cashback-card is-{{ $cb['status'] }}" aria-label="{{ __('Sportsbook Cashback') }}">
        <div class="sports-cashback-copy">
            <span class="sports-cashback-badge">{{ $periodWord }} {{ $pct }}% {{ __('Cashback') }}</span>
            @if ($cb['status'] === 'claimable')
                <strong>{{ __('Claim :amount play-only cashback', ['amount' => \App\Support\Money::exact($cb['cashback'])]) }}</strong>
                <p>{{ __('Based on :loss settled real-cash sportsbook loss (:period).', ['loss' => \App\Support\Money::exact($cb['net_loss']), 'period' => $cb['period']['label']]) }}</p>
            @elseif ($cb['status'] === 'claimed')
                <strong>{{ __(':amount cashback credited', ['amount' => \App\Support\Money::exact($cb['cashback'])]) }}</strong>
                <p>{{ __('Credited to your play balance for :period.', ['period' => $cb['period']['label']]) }}</p>
            @elseif ($cb['status'] === 'pending_settlement')
                <strong>{{ __('Tickets awaiting settlement') }}</strong>
                <p>{{ __('You have :count open ticket(s) from :period. Cashback unlocks once matches finish.', ['count' => $cb['open_tickets'], 'period' => $cb['period']['label']]) }}</p>
            @elseif ($cb['status'] === 'unavailable')
                <strong>{{ __('Sportsbook cashback active') }}</strong>
                <p>{{ __('Ticket verification is briefly unavailable. Refresh in a minute to check :period.', ['period' => $cb['period']['label']]) }}</p>
            @else
                <strong>{{ __('Up to :pct% back on settled sportsbook losses', ['pct' => $pct]) }}</strong>
                <p>{{ __('Min :min settled real-cash loss for :period.', ['min' => \App\Support\Money::exact($cb['settings']['min_loss']), 'period' => $cb['period']['label']]) }}</p>
            @endif
        </div>
        <div class="sports-cashback-action">
            @if ($cb['claimable'])
                <form method="POST" action="{{ route('player.sports-cashback.claim') }}">
                    @csrf
                    <button type="submit" class="button button-primary cashback-claim-btn">{{ __('Claim :amount', ['amount' => \App\Support\Money::exact($cb['cashback'])]) }}</button>
                </form>
            @elseif ($cb['status'] === 'claimed')
                <span class="sports-cashback-pill is-done">&#10003; {{ __('Claimed') }}</span>
            @elseif (! request()->routeIs('player.bets'))
                <a class="button button-soft" href="{{ route('player.bets') }}">{{ __('My Bets') }}</a>
            @endif
        </div>
    </section>
@endif
