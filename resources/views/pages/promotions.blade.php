@extends('layouts.app')
@section('title', __('Promotions') . ' — Vamoseone')
@section('content')
<div class="content-page">
    <div class="page-intro"><p class="eyebrow">{{ __('Player rewards') }}</p><h1>{{ __('Bonuses and rewards.') }}</h1><p>{{ __('Deposit bonuses, daily tournaments and free prediction pools for Vamoseone players.') }}</p></div>
    <div class="promo-grid">
        @php($cbCfg = app(\App\Services\SportsCashbackService::class)->config())
        @if($cbCfg['enabled'])
            @php($cbRate = rtrim(rtrim(number_format((float) $cbCfg['rate_pct'], 2, '.', ''), '0'), '.'))
            <article class="promo-card promo-cashback" data-testid="promo-card-sports-cashback">
                <span>DAILY · {{ $cbRate }}%</span>
                <h2>Sport CashBack {{ $cbRate }}% Daily</h2>
                <p>Get {{ $cbRate }}% back every day on settled sports net losses from {{ \App\Support\Money::format($cbCfg['min_net_loss'], 0) }} up to {{ $cbCfg['max_payout'] > 0 ? \App\Support\Money::format($cbCfg['max_payout'], 0) : 'Unlimited' }}/day — credited as {{ $cbCfg['credit_as_real'] ? 'Real Withdrawable Balance (0× wagering)' : 'Bonus Balance' }}.</p>
                <a href="{{ route('sports-cashback.index') }}">Track &amp; Claim Cashback →</a>
            </article>
        @endif
        @forelse($promotions as $promotion)
            <article class="promo-card promo-{{ $promotion->accent }}"><span>{{ $promotion->code }}</span><h2>{{ $promotion->title }}</h2><p>{{ $promotion->description }}</p><a href="{{ route('home') }}">Explore offer →</a></article>
        @empty
            <p>{{ __('No active promotions right now.') }}</p>
        @endforelse
    </div>
</div>
@endsection
