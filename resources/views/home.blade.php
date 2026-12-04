@extends('layouts.app')

@section('title', 'Vamoseone — Sportsbook')

@push('head')
    {{-- Start DNS + TLS handshake with the odds provider before the parser reaches the iframe. --}}
    <link rel="preconnect" href="https://iframe.winhouse.bet" crossorigin>
    <link rel="dns-prefetch" href="https://iframe.winhouse.bet">
@endpush

@section('content')
@php
    $cbCfg = app(\App\Services\SportsCashbackService::class)->config();
    $cbRate = rtrim(rtrim(number_format((float) $cbCfg['rate_pct'], 2, '.', ''), '0'), '.');
@endphp
{{-- Mobile-first Sportsbook front page. Compact matchday header + 1-tap sports
     actions keep the live odds board immediately reachable above the fold on
     phones while scaling into a full floodlit stadium band on desktop. --}}
<div class="sports-home">
    {{-- The backdrop is whatever an operator uploaded as the sports banner (Configuration → Frontend), else the drawn stadium. --}}
    <section class="sports-hero" aria-labelledby="sports-hero-title" style="--sports-src: url('{{ \App\Support\HeroBanner::sportsUrl() }}')">
        <div class="sports-hero-copy">
            <span class="sports-eyebrow"><i></i>{{ __('Live Sportsbook') }}</span>
            <h1 id="sports-hero-title">{{ __('Back your team.') }} <em>{{ __('Win in Birr.') }}</em></h1>
            <p>{{ __('Pre-match and live odds on football, basketball and more, settled straight to your wallet.') }}</p>
            <div class="sports-hero-actions">
                <a class="button button-primary" href="#sportsbook">{{ __('Bet now') }}</a>
                @auth
                    <a class="button button-soft" href="{{ route('player.wallet', ['tab' => 'deposit']) }}">{{ __('Deposit') }}</a>
                @else
                    <a class="button button-soft" href="{{ route('register') }}">{{ __('Create account') }}</a>
                @endauth
            </div>
        </div>
        <ul class="sports-hero-perks" aria-label="{{ __('Why bet here') }}">
            <li><strong>{{ __('Live') }}</strong><span>{{ __('In-play odds on every match') }}</span></li>
            <li><strong>{{ \App\Support\Money::code() }}</strong><span>{{ __('Deposit and withdraw in Birr') }}</span></li>
            <li><strong>24/7</strong><span>{{ __('Support on Telegram') }}</span></li>
        </ul>
    </section>

    {{-- Mobile-first 1-tap sports quick strip: thumb-friendly pills for core actions. --}}
    <nav class="sports-quick-bar" aria-label="{{ __('Quick actions') }}">
        <a class="sports-quick-pill is-primary" href="#sportsbook">
            <span class="sports-live-dot" aria-hidden="true"></span>
            <span>{{ __('Live Odds') }}</span>
        </a>
        @if ($cbCfg['enabled'])
            <a class="sports-quick-pill is-gold" href="{{ route('sports-cashback.index') }}">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg>
                <span>{{ $cbRate }}% {{ __('Cashback') }}</span>
            </a>
        @endif
        @auth
            <a class="sports-quick-pill" href="{{ route('player.bets') }}">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2z"/><path d="M9 8h6M9 12h6"/></svg>
                <span>{{ __('My Bets') }}</span>
            </a>
            <a class="sports-quick-pill" href="{{ route('player.wallet', ['tab' => 'deposit']) }}">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                <span>{{ __('Deposit') }}</span>
            </a>
        @else
            <a class="sports-quick-pill" href="{{ route('promotions') }}">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12v10H4V12M2 7h20v5H2zM12 22V7"/></svg>
                <span>{{ __('Promotions') }}</span>
            </a>
        @endauth
        <button type="button" class="sports-quick-pill" data-open-booking-hint>
            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 9h4M7 13h10"/></svg>
            <span>{{ __('Booking Code') }}</span>
        </button>
    </nav>

    @if ($cbCfg['enabled'])
        <a class="sportsbook-cashback-bar" href="{{ route('sports-cashback.index') }}" data-testid="sportsbook-cashback-bar">
            <span class="sportsbook-cashback-pill">{{ $cbRate }}% DAILY CASHBACK</span>
            <span class="sportsbook-cashback-copy">Lose on sports? Get {{ $cbRate }}% back daily (min {{ \App\Support\Money::format($cbCfg['min_net_loss'], 0) }} · up to {{ $cbCfg['max_payout'] > 0 ? \App\Support\Money::format($cbCfg['max_payout'], 0) : 'Unlimited' }}) in {{ $cbCfg['credit_as_real'] ? 'Real Balance' : 'Bonus' }}.</span>
            <span class="sportsbook-cashback-cta">{{ __('Claim & Rules') }} &rarr;</span>
        </a>
    @endif

    @include('partials.sports-cashback-card')

    <details class="sports-booking-hint" id="bookingCodeHint">
        <summary>
            <svg class="sports-booking-ico" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2M13 17v2M13 11v2"/></svg>
            <span>{{ __('Betting at an agent shop?') }}</span>
            <strong>{{ __('Get a booking code') }}</strong>
        </summary>
        <ol>
            <li>{{ __('Add your picks to the bet slip and set the stake. Do not press Place Bet.') }}</li>
            <li>{{ __('Under Place Bet, open Save or Load Bet Slip and tap Get booking code.') }}</li>
            <li>{{ __('Show the 7-character code to the agent and pay them. They place the bet and print your ticket.') }}</li>
        </ol>
    </details>

    <section class="sports-book is-loading" id="sportsbook" aria-label="{{ __('Sportsbook') }}">
        <div class="sports-book-bar">
            <div class="sports-book-status">
                <span class="sports-live-dot" aria-hidden="true"></span>
                <strong>{{ __('Live & Pre-Match Odds') }}</strong>
            </div>
            <button type="button" class="sports-book-focus" data-focus-book>{{ __('Focus odds') }}</button>
        </div>
        <div class="sports-book-stage">
            <div class="sports-book-loader" aria-hidden="true">
                <div class="sports-book-spinner"></div>
                <span>{{ __('Loading live odds…') }}</span>
            </div>
            <iframe
                src="{{ $bookSrc }}"
                title="{{ __('Sportsbook') }}"
                allow="fullscreen"
                fetchpriority="high"
                referrerpolicy="strict-origin-when-cross-origin"></iframe>
        </div>
    </section>

    <section class="sports-trust-grid" aria-label="{{ __('Sportsbook highlights') }}">
        <article class="sports-trust-card">
            <span class="sports-trust-ico" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"/></svg>
            </span>
            <div>
                <strong>{{ __('Fast Birr Payouts') }}</strong>
                <p>{{ __('Deposit and withdraw in ETB via Telebirr, CBE Birr, bank or your local agent.') }}</p>
            </div>
        </article>
        <a class="sports-trust-card" href="{{ route('sports-cashback.index') }}">
            <span class="sports-trust-ico is-gold" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
            </span>
            <div>
                <strong>{{ __('Daily Sports Cashback') }}</strong>
                <p>{{ __('Get up to :rate% back every day on settled sports net losses.', ['rate' => $cbRate]) }}</p>
            </div>
        </a>
        <article class="sports-trust-card">
            <span class="sports-trust-ico" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 9h4M7 13h10"/></svg>
            </span>
            <div>
                <strong>{{ __('Shop Booking Codes') }}</strong>
                <p>{{ __('Build your bet slip on your phone and pay in cash at any agent shop.') }}</p>
            </div>
        </article>
    </section>
</div>
<script>
(function () {
    var root = document.querySelector('.sports-home');
    if (!root) return;
    // The book posts this when a signed-out player taps Log in inside it
    // (WinHouse docs §3); the site's own login is the only sign-in.
    window.addEventListener('message', function (event) {
        if (event.origin === 'https://iframe.winhouse.bet' && event.data && event.data.type === 'winhouse:login-required') {
            window.location.href = @json(route('login'));
        }
    });
    /*
     * Keep the book's bet slip in view on phones. WinHouse pins its bet-slip
     * button and sheet to the bottom of its own frame (docs §2.1), and our frame
     * starts below the hero and quick bar, so its bottom edge can sit under the
     * fold. Bring the whole book cleanly into view when the player taps inside
     * the frame or presses Focus odds.
     */
    var book = root.querySelector('.sports-book');
    var frame = book && book.querySelector('iframe');
    var phone = window.matchMedia('(max-width: 980px)');
    var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

    function clearLoader() {
        if (book) book.classList.remove('is-loading');
    }
    if (frame) {
        frame.addEventListener('load', clearLoader, { once: true });
        // Safety fallback on flaky mobile networks so the overlay never blocks the frame.
        window.setTimeout(clearLoader, 5500);
    }

    function revealBook(force) {
        if (!book) return;
        if (!force && !phone.matches) return;
        var rect = book.getBoundingClientRect();
        var bottomBar = document.querySelector('.player-mobile-nav');
        var visibleBottom = window.innerHeight - (bottomBar ? bottomBar.getBoundingClientRect().height : 0);
        if (force || rect.top > 80 || rect.bottom > visibleBottom + 2) {
            book.scrollIntoView({ behavior: reduceMotion.matches ? 'auto' : 'smooth', block: 'start' });
        }
    }
    window.addEventListener('blur', function () {
        // Focus moving into the book's frame is the only sign this page gets of a tap inside it.
        setTimeout(function () { if (document.activeElement === frame) revealBook(false); }, 0);
    });

    var focusBtn = root.querySelector('[data-focus-book]');
    if (focusBtn) {
        focusBtn.addEventListener('click', function () { revealBook(true); });
    }

    var bookingBtn = root.querySelector('[data-open-booking-hint]');
    var bookingHint = document.getElementById('bookingCodeHint');
    if (bookingBtn && bookingHint) {
        bookingBtn.addEventListener('click', function () {
            bookingHint.open = !bookingHint.open;
            if (bookingHint.open) {
                bookingHint.scrollIntoView({ behavior: reduceMotion.matches ? 'auto' : 'smooth', block: 'nearest' });
            }
        });
    }
})();
</script>
@endsection
