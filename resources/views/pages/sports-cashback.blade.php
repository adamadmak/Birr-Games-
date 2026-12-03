@extends('layouts.app')

@section('title', '10% Daily Sports Cashback — ' . config('app.name', 'Vamoseone'))

@section('content')
@php
    $brandName = config('app.name', 'Vamoseone');
    $cfg = $summary['config'];
    $currencyCode = \App\Support\Money::code();
    $rateLabel = rtrim(rtrim(number_format((float) $cfg['rate_pct'], 2, '.', ''), '0'), '.');
    $minLossFormatted = \App\Support\Money::format($cfg['min_net_loss'], 0);
    $maxPayoutFormatted = $cfg['max_payout'] > 0 ? \App\Support\Money::format($cfg['max_payout'], 0) : 'Unlimited';
    $balanceModeEn = $cfg['credit_as_real'] ? 'Real Balance (0× Wagering)' : 'Bonus Balance';
    $balanceModeAm = $cfg['credit_as_real'] ? 'እውነተኛ ቀሪ ሂሳብ (ወዲያውኑ ወጪ የሚደረግ)' : 'የቦነስ ቀሪ ሂሳብ';
    $defaultLang = app()->getLocale() === 'am' ? 'am' : 'en';
    $today = $summary['today'];
    $claimableDays = $summary['claimable_days'];
    $history = $summary['history'];
    $calcConfig = [
        'rate' => (float) $cfg['rate_pct'],
        'minLoss' => (float) $cfg['min_net_loss'],
        'maxPayout' => (float) $cfg['max_payout'],
        'currency' => $currencyCode,
        'realBalance' => (bool) $cfg['credit_as_real'],
    ];
@endphp

<style>
.sc-wrap {
    max-width: 1140px;
    margin: 0 auto;
    padding: 18px 16px 88px;
    display: grid;
    gap: 18px;
}
.sc-card {
    border-radius: 22px;
    border: 1px solid rgba(47, 123, 255, 0.26);
    background: linear-gradient(155deg, rgba(255, 255, 255, 0.06), rgba(255, 255, 255, 0.02));
    backdrop-filter: blur(22px) saturate(160%);
    -webkit-backdrop-filter: blur(22px) saturate(160%);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.12), 0 18px 44px rgba(0, 0, 0, 0.34);
    padding: 22px 24px;
    min-width: 0;
}
.sc-card-claimable {
    border-color: rgba(255, 199, 44, 0.48);
}
.sc-hero {
    position: relative;
    overflow: hidden;
    background:
        radial-gradient(560px 260px at 92% 0%, rgba(255, 199, 44, 0.18), transparent 72%),
        radial-gradient(420px 240px at 8% 100%, rgba(15, 63, 166, 0.45), transparent 72%),
        linear-gradient(155deg, rgba(11, 26, 69, 0.94), rgba(7, 13, 28, 0.96));
    border-color: rgba(47, 123, 255, 0.42);
    display: grid;
    gap: 18px;
}
.sc-hero-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 14px;
    flex-wrap: wrap;
}
.sc-badge {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 5px 12px;
    border-radius: 999px;
    background: rgba(255, 199, 44, 0.14);
    border: 1px solid rgba(255, 199, 44, 0.42);
    color: #ffe28a;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.06em;
    text-transform: uppercase;
}
.sc-badge-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #ffc72c;
    box-shadow: 0 0 10px rgba(255, 199, 44, 0.85);
}
.sc-lang-toggle {
    display: inline-flex;
    padding: 4px;
    border-radius: 999px;
    background: rgba(0, 0, 0, 0.35);
    border: 1px solid rgba(255, 255, 255, 0.14);
    gap: 4px;
}
.sc-lang-btn {
    border: 0;
    background: transparent;
    color: rgba(235, 242, 255, 0.72);
    font: inherit;
    font-size: 12px;
    font-weight: 700;
    padding: 6px 13px;
    border-radius: 999px;
    cursor: pointer;
    transition: background .16s ease, color .16s ease;
}
.sc-lang-btn.is-active {
    background: linear-gradient(135deg, #ffc72c, #f5b301);
    color: #161000;
    box-shadow: 0 4px 14px rgba(255, 199, 44, 0.3);
}
.sc-hero h1 {
    margin: 0;
    font-size: clamp(24px, 4vw, 36px);
    line-height: 1.12;
    letter-spacing: -0.025em;
    color: #f4f7ff;
}
[data-sc-lang-panel="am"] h1,
[data-sc-lang-panel="am"] h2,
[data-sc-lang-panel="am"] h3,
[data-sc-lang-panel="am"] p,
[data-sc-lang-panel="am"] li {
    letter-spacing: normal;
    line-height: 1.45;
}
.sc-hero-lead {
    margin: 8px 0 0;
    font-size: 14.5px;
    line-height: 1.55;
    color: rgba(226, 236, 255, 0.82);
    max-width: 66ch;
}
.sc-hero-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
}
.sc-btn-primary {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 44px;
    padding: 0 20px;
    border-radius: 999px;
    border: 1px solid rgba(255, 224, 130, 0.55);
    background: linear-gradient(180deg, #ffd44d 0%, #ffc72c 100%);
    color: #161000;
    font: inherit;
    font-size: 13.5px;
    font-weight: 800;
    text-decoration: none;
    cursor: pointer;
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.45), 0 10px 24px rgba(255, 199, 44, 0.24);
    transition: box-shadow .15s ease, filter .15s ease;
}
.sc-btn-primary:hover { filter: brightness(1.04); box-shadow: 0 14px 28px rgba(255, 199, 44, 0.34); }
.sc-btn-ghost {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 44px;
    padding: 0 18px;
    border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.18);
    background: rgba(255, 255, 255, 0.06);
    color: #f0f4ff;
    font: inherit;
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
    transition: background .15s ease, border-color .15s ease;
}
.sc-btn-ghost:hover { background: rgba(47, 123, 255, 0.18); border-color: rgba(47, 123, 255, 0.48); }

.sc-rule-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
}
.sc-rule-tile {
    padding: 15px 16px;
    border-radius: 17px;
    border: 1px solid rgba(255, 255, 255, 0.1);
    background: rgba(255, 255, 255, 0.04);
    display: grid;
    gap: 4px;
    min-width: 0;
}
.sc-rule-tile span { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: rgba(226, 236, 255, 0.62); }
.sc-rule-tile strong { font-size: 20px; font-weight: 800; color: #ffd44d; font-variant-numeric: tabular-nums; }
.sc-rule-tile small { font-size: 11.5px; color: rgba(226, 236, 255, 0.72); line-height: 1.35; }

.sc-main-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.2fr) minmax(0, 0.8fr);
    gap: 16px;
    align-items: start;
}
.sc-main-col {
    display: grid;
    gap: 16px;
    min-width: 0;
}

.sc-section-head {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}
.sc-section-head h2 { margin: 0; font-size: 17.5px; color: #f4f7ff; letter-spacing: -0.015em; }
.sc-section-head span { font-size: 12px; color: rgba(226, 236, 255, 0.68); }
.sc-accent-val { color: #ffd44d; }

.sc-claim-list { display: grid; gap: 10px; }
.sc-claim-item {
    padding: 14px 16px;
    border-radius: 16px;
    border: 1px solid rgba(255, 199, 44, 0.36);
    background: linear-gradient(135deg, rgba(47, 123, 255, 0.18), rgba(15, 63, 166, 0.24));
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
}
.sc-claim-meta { display: grid; gap: 3px; }
.sc-claim-meta strong { font-size: 15px; color: #f4f7ff; }
.sc-claim-meta small { font-size: 12px; color: rgba(226, 236, 255, 0.76); }
.sc-claim-cta {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.sc-claim-amt {
    font-size: 22px;
    font-weight: 800;
    color: #ffd44d;
    font-variant-numeric: tabular-nums;
}

.sc-metrics-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    margin-bottom: 14px;
}
.sc-metric-box {
    padding: 12px 14px;
    border-radius: 14px;
    border: 1px solid rgba(255, 255, 255, 0.08);
    background: rgba(255, 255, 255, 0.035);
    display: grid;
    gap: 3px;
}
.sc-metric-box span { font-size: 11px; color: rgba(226, 236, 255, 0.62); font-weight: 600; }
.sc-metric-box strong { font-size: 16px; color: #f4f7ff; font-variant-numeric: tabular-nums; }
.sc-metric-box strong.is-accent { color: #ffd44d; }

.sc-progress-box {
    padding: 14px 15px;
    border-radius: 15px;
    background: rgba(7, 13, 28, 0.45);
    border: 1px solid rgba(47, 123, 255, 0.26);
    display: grid;
    gap: 9px;
}
.sc-progress-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    font-size: 12.5px;
    color: #dce9ff;
    font-weight: 600;
}
.sc-progress-note {
    color: rgba(226, 236, 255, 0.74);
    font-size: 12px;
    line-height: 1.45;
}
.sc-bar-track {
    height: 9px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.1);
    overflow: hidden;
}
.sc-bar-fill {
    height: 100%;
    border-radius: 999px;
    background: linear-gradient(90deg, #2f7bff, #ffc72c);
    box-shadow: 0 0 14px rgba(47, 123, 255, 0.45);
    transition: width .3s ease;
}

.sc-guest-copy {
    margin: 0 0 16px;
    font-size: 13.5px;
    color: rgba(226, 236, 255, 0.78);
    line-height: 1.55;
}
.sc-empty-copy {
    margin: 0;
    font-size: 13px;
    color: rgba(226, 236, 255, 0.68);
}

.sc-calc-input-row {
    display: grid;
    gap: 8px;
    margin-bottom: 12px;
}
.sc-calc-input-row label {
    font-size: 12px;
    font-weight: 700;
    color: rgba(226, 236, 255, 0.76);
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.sc-calc-input {
    width: 100%;
    box-sizing: border-box;
    padding: 12px 14px;
    border-radius: 13px;
    border: 1px solid rgba(47, 123, 255, 0.36);
    background: rgba(7, 13, 28, 0.55);
    color: #fff;
    font: inherit;
    font-size: 18px;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    outline: none;
}
.sc-calc-input:focus { border-color: #ffc72c; box-shadow: 0 0 0 3px rgba(255, 199, 44, 0.18); }
.sc-calc-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 14px;
}
.sc-calc-chip {
    padding: 6px 11px;
    border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.14);
    background: rgba(255, 255, 255, 0.05);
    color: #eef3ff;
    font: inherit;
    font-size: 11.5px;
    font-weight: 700;
    cursor: pointer;
    transition: background .14s ease, border-color .14s ease, color .14s ease;
}
.sc-calc-chip:hover, .sc-calc-chip.is-active {
    border-color: rgba(255, 199, 44, 0.58);
    background: rgba(255, 199, 44, 0.16);
    color: #ffe28a;
}
.sc-calc-result {
    padding: 16px;
    border-radius: 16px;
    background: linear-gradient(145deg, rgba(47, 123, 255, 0.18), rgba(11, 26, 69, 0.65));
    border: 1px solid rgba(47, 123, 255, 0.36);
    display: grid;
    gap: 6px;
    text-align: center;
}
.sc-calc-result small { font-size: 11.5px; color: rgba(226, 236, 255, 0.74); font-weight: 600; }
.sc-calc-result strong { font-size: 28px; color: #ffd44d; font-weight: 800; font-variant-numeric: tabular-nums; }
.sc-calc-note {
    font-size: 12px;
    color: #d7e6ff;
    line-height: 1.45;
}
.sc-calc-note.is-warn { color: #fde68a; }

.sc-steps-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 16px;
}
.sc-step-card {
    padding: 15px 16px;
    border-radius: 16px;
    border: 1px solid rgba(255, 255, 255, 0.09);
    background: rgba(255, 255, 255, 0.03);
    display: grid;
    gap: 6px;
    align-content: start;
}
.sc-step-num {
    width: 28px;
    height: 28px;
    border-radius: 999px;
    display: inline-grid;
    place-items: center;
    background: rgba(47, 123, 255, 0.18);
    border: 1px solid rgba(47, 123, 255, 0.45);
    color: #9cc0ff;
    font-size: 12.5px;
    font-weight: 800;
}
.sc-step-card h3 { margin: 2px 0 0; font-size: 14.5px; color: #f4f7ff; }
.sc-step-card p { margin: 0; font-size: 12.5px; color: rgba(226, 236, 255, 0.74); line-height: 1.5; }

.sc-terms-list {
    margin: 0;
    padding-left: 18px;
    display: grid;
    gap: 8px;
    font-size: 13px;
    color: rgba(226, 236, 255, 0.8);
    line-height: 1.55;
}
.sc-terms-list li strong { color: #f4f7ff; }

.sc-table-wrap { overflow-x: auto; }
.sc-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
}
.sc-table th {
    text-align: left;
    padding: 10px 12px;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: rgba(226, 236, 255, 0.6);
    border-bottom: 1px solid rgba(255, 255, 255, 0.1);
}
.sc-table td {
    padding: 11px 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    color: #eef3ff;
    font-variant-numeric: tabular-nums;
}
.sc-table td.is-paid { color: #ffd44d; font-weight: 800; }
.sc-table td.is-muted { color: rgba(226, 236, 255, 0.7); }
.sc-pill-real {
    display: inline-flex;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 700;
    background: rgba(59, 233, 164, 0.16);
    border: 1px solid rgba(59, 233, 164, 0.36);
    color: #b9f6d2;
}
.sc-mobile-history { display: none; gap: 10px; }
.sc-history-card {
    padding: 13px 14px;
    border-radius: 14px;
    border: 1px solid rgba(255, 255, 255, 0.1);
    background: rgba(255, 255, 255, 0.035);
    display: grid;
    gap: 6px;
}
.sc-history-card-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
}
.sc-history-card-sub {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    color: rgba(226, 236, 255, 0.72);
}

[data-sc-lang-panel][hidden] { display: none !important; }

:where(.sc-btn-primary, .sc-btn-ghost, .sc-lang-btn, .sc-calc-chip):active { scale: .97; }

@media (max-width: 900px) {
    .sc-rule-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .sc-main-grid { grid-template-columns: 1fr; }
    .sc-steps-grid { grid-template-columns: 1fr; }
}
@media (max-width: 640px) {
    .sc-card { padding: 17px 16px; border-radius: 18px; }
    .sc-rule-tile { padding: 12px 13px; }
    .sc-rule-tile strong { font-size: 17px; }
    .sc-hero-actions a, .sc-hero-actions button { width: 100%; }
    .sc-claim-item { flex-direction: column; align-items: stretch; }
    .sc-claim-item button { width: 100%; }
    .sc-table-wrap { display: none; }
    .sc-mobile-history { display: grid; }
}
@media (prefers-reduced-motion: reduce) {
    .sc-bar-fill, .sc-btn-primary, .sc-btn-ghost, .sc-lang-btn, .sc-calc-chip { transition: none; }
}
@media (prefers-reduced-transparency: reduce) {
    .sc-card { background: #10182b; -webkit-backdrop-filter: none; backdrop-filter: none; }
    .sc-hero { background: #0c1f52; }
}
@media (prefers-contrast: more) {
    .sc-card, .sc-hero { border-color: #ffc72c; }
    .sc-hero-lead, .sc-rule-tile small, .sc-step-card p, .sc-terms-list { color: #ffffff; }
}
</style>

<div class="sc-wrap" data-testid="sports-cashback-page">
    {{-- Hero Section --}}
    <section class="sc-card sc-hero">
        <div class="sc-hero-top">
            <span class="sc-badge">
                <span class="sc-badge-dot" aria-hidden="true"></span>
                <span>{{ $cfg['enabled'] ? 'Active Daily Offer' : 'Temporarily Paused' }} · {{ $rateLabel }}% Sports Cashback</span>
            </span>

            <div class="sc-lang-toggle" role="tablist" aria-label="Cashback rules language" data-testid="cashback-lang-toggle">
                <button type="button" class="sc-lang-btn {{ $defaultLang === 'en' ? 'is-active' : '' }}" data-sc-lang-btn="en" aria-selected="{{ $defaultLang === 'en' ? 'true' : 'false' }}">English</button>
                <button type="button" class="sc-lang-btn {{ $defaultLang === 'am' ? 'is-active' : '' }}" data-sc-lang-btn="am" aria-selected="{{ $defaultLang === 'am' ? 'true' : 'false' }}">አማርኛ</button>
            </div>
        </div>

        <div data-sc-lang-panel="en" @if($defaultLang !== 'en') hidden @endif>
            <h1>Lose on Sports? Get {{ $rateLabel }}% Back Every Day.</h1>
            <p class="sc-hero-lead">
                Every closed day your settled sports bets finish with a net loss of {{ $minLossFormatted }} or more, {{ $brandName }} refunds <strong>{{ $rateLabel }}%</strong> — up to <strong>{{ $maxPayoutFormatted }}</strong> per day — straight into your <strong>{{ $balanceModeEn }}</strong>.
            </p>
        </div>

        <div data-sc-lang-panel="am" lang="am" @if($defaultLang !== 'am') hidden @endif>
            <h1>በስፖርት ውርርድ ተሸነፉ? በየቀኑ {{ $rateLabel }}% ገንዘብዎን ይመልሱ።</h1>
            <p class="sc-hero-lead">
                በቀን ውስጥ በስፖርት ውርርድ ቢያንስ {{ $minLossFormatted }} የተጣራ ኪሳራ ካጋጠመዎት፣ {{ $brandName }} <strong>{{ $rateLabel }}%</strong> (በቀን እስከ <strong>{{ $maxPayoutFormatted }}</strong>) በቀጥታ ወደ <strong>{{ $balanceModeAm }}</strong> ይመልስልዎታል።
            </p>
        </div>

        <div class="sc-rule-grid">
            <article class="sc-rule-tile">
                <span data-sc-i18n-en="Cashback Rate" data-sc-i18n-am="የካሽባክ መጠን">Cashback Rate</span>
                <strong>{{ $rateLabel }}%</strong>
                <small data-sc-i18n-en="Of daily settled net loss" data-sc-i18n-am="ከዕለታዊ የተጣራ ኪሳራ">Of daily settled net loss</small>
            </article>
            <article class="sc-rule-tile">
                <span data-sc-i18n-en="Min Net Loss" data-sc-i18n-am="ዝቅተኛ ኪሳራ">Min Net Loss</span>
                <strong>{{ $minLossFormatted }}</strong>
                <small data-sc-i18n-en="Per settled calendar day" data-sc-i18n-am="በእያንዳንዱ የተጠናቀቀ ቀን">Per settled calendar day</small>
            </article>
            <article class="sc-rule-tile">
                <span data-sc-i18n-en="Daily Max Cap" data-sc-i18n-am="የዕለት ከፍተኛ ገደብ">Daily Max Cap</span>
                <strong>{{ $maxPayoutFormatted }}</strong>
                <small data-sc-i18n-en="Credited every single day" data-sc-i18n-am="በየቀኑ ወደ ሂሳብዎ ይገባል">Credited every single day</small>
            </article>
            <article class="sc-rule-tile">
                <span data-sc-i18n-en="Balance Credit" data-sc-i18n-am="የክፍያ አይነት">Balance Credit</span>
                <strong>{{ $cfg['credit_as_real'] ? 'Real Cash' : 'Bonus' }}</strong>
                <small data-sc-i18n-en="{{ $cfg['credit_as_real'] ? '0× wagering · withdrawable' : 'Play across sports & casino' }}" data-sc-i18n-am="{{ $cfg['credit_as_real'] ? '0× ዙር · ወዲያውኑ ወጪ የሚደረግ' : 'በስፖርት እና ካሲኖ ይጫወቱ' }}">{{ $cfg['credit_as_real'] ? '0× wagering · withdrawable' : 'Play across sports & casino' }}</small>
            </article>
        </div>

        <div class="sc-hero-actions">
            <a class="sc-btn-primary" href="{{ route('sportsbook') }}">Open Live Sportsbook</a>
            <a class="sc-btn-ghost" href="{{ route('promotions') }}">All Promotions</a>
            @guest
                <a class="sc-btn-ghost" href="{{ route('login') }}">Sign In to Claim</a>
            @endguest
        </div>
    </section>

    {{-- Live Tracker + Interactive Estimator --}}
    <div class="sc-main-grid">
        <div class="sc-main-col">
            @auth
                {{-- Ready to Claim Panel --}}
                @if(count($claimableDays) > 0)
                    <section class="sc-card sc-card-claimable" data-testid="cashback-claimable-card">
                        <div class="sc-section-head">
                            <h2 data-sc-i18n-en="Ready to Claim Now" data-sc-i18n-am="አሁን ለመውሰድ ዝግጁ">Ready to Claim Now</h2>
                            <span>Total available: <strong class="sc-accent-val">{{ \App\Support\Money::format($summary['total_claimable'], 2) }}</strong></span>
                        </div>
                        <div class="sc-claim-list">
                            @foreach($claimableDays as $day)
                                <div class="sc-claim-item">
                                    <div class="sc-claim-meta">
                                        <strong>{{ \Illuminate\Support\Carbon::parse($day['period_date'])->format('D, M j, Y') }}</strong>
                                        <small>
                                            Staked {{ \App\Support\Money::format($day['total_staked'], 2) }}
                                            · Won {{ \App\Support\Money::format($day['total_won'], 2) }}
                                            · Net Loss {{ \App\Support\Money::format($day['net_loss'], 2) }}
                                            @if($day['capped']) · <em>Daily cap applied</em>@endif
                                        </small>
                                    </div>
                                    <div class="sc-claim-cta">
                                        <span class="sc-claim-amt">+{{ \App\Support\Money::format($day['cashback_amount'], 2) }}</span>
                                        <form method="POST" action="{{ route('sports-cashback.claim') }}">
                                            @csrf
                                            <input type="hidden" name="period_date" value="{{ $day['period_date'] }}">
                                            <button type="submit" class="sc-btn-primary" data-testid="claim-cashback-btn-{{ $day['period_date'] }}">
                                                Claim {{ $cfg['credit_as_real'] ? 'Real Balance' : 'Cashback' }}
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif

                {{-- Today's Live Progress Tracker --}}
                <section class="sc-card" data-testid="cashback-today-card">
                    <div class="sc-section-head">
                        <h2 data-sc-i18n-en="Today's Live Sports Progress" data-sc-i18n-am="የዛሬ የስፖርት ካሽባክ ሂደት">Today's Live Sports Progress</h2>
                        <span>{{ now()->format('M j, Y') }} · Lifetime earned: <strong class="sc-accent-val">{{ \App\Support\Money::format($summary['lifetime_claimed'], 2) }}</strong></span>
                    </div>

                    <div class="sc-metrics-grid">
                        <div class="sc-metric-box">
                            <span>Settled Stake Today</span>
                            <strong>{{ \App\Support\Money::format($today['total_staked'], 2) }}</strong>
                        </div>
                        <div class="sc-metric-box">
                            <span>Settled Wins Today</span>
                            <strong>{{ \App\Support\Money::format($today['total_won'], 2) }}</strong>
                        </div>
                        <div class="sc-metric-box">
                            <span>Today's Net Loss</span>
                            <strong>{{ \App\Support\Money::format($today['net_loss'], 2) }}</strong>
                        </div>
                        <div class="sc-metric-box">
                            <span>Est. Tomorrow's Cashback</span>
                            <strong class="is-accent">{{ \App\Support\Money::format($today['cashback_amount'], 2) }}</strong>
                        </div>
                    </div>

                    <div class="sc-progress-box">
                        <div class="sc-progress-head">
                            <span>
                                @if($today['eligible'])
                                    Qualified for tomorrow's {{ $rateLabel }}% cashback!
                                @else
                                    Threshold progress ({{ $minLossFormatted }} min net loss)
                                @endif
                            </span>
                            <strong>{{ $today['progress_pct'] }}%</strong>
                        </div>
                        <div class="sc-bar-track" role="progressbar" aria-valuenow="{{ $today['progress_pct'] }}" aria-valuemin="0" aria-valuemax="100">
                            <div class="sc-bar-fill" style="width: {{ $today['progress_pct'] }}%;"></div>
                        </div>
                        <small class="sc-progress-note">
                            @if($today['eligible'])
                                Unlocks automatically after midnight (00:00) once today's settled tickets close. Estimated credit: <strong>{{ \App\Support\Money::format($today['cashback_amount'], 2) }}</strong>.
                            @elseif($today['tickets_count'] === 0)
                                No settled sports tickets yet today. Place pre-match or live bets on Sportsbook — if luck turns against you, {{ $rateLabel }}% comes back automatically.
                            @else
                                {{ \App\Support\Money::format($today['remaining_to_qualify'], 2) }} more in settled net loss today would qualify you for {{ $rateLabel }}% cashback tomorrow.
                            @endif
                        </small>
                    </div>
                </section>
            @else
                <section class="sc-card" data-testid="cashback-guest-card">
                    <div class="sc-section-head">
                        <h2>Your Daily Cashback Tracker</h2>
                        <span>Sign in to see live stats</span>
                    </div>
                    <p class="sc-guest-copy">
                        Log in to view today's settled sports net loss in real time, claim any eligible cashback from the last {{ $cfg['claim_window_days'] }} days in 1 tap, and track every Birr refunded to your account.
                    </p>
                    <div class="sc-hero-actions">
                        <a class="sc-btn-primary" href="{{ route('login') }}">Sign In to Track &amp; Claim</a>
                        <a class="sc-btn-ghost" href="{{ route('register') }}">Create Free Account</a>
                    </div>
                </section>
            @endauth
        </div>

        {{-- Interactive Cashback Estimator --}}
        <section class="sc-card" data-testid="cashback-estimator">
            <div class="sc-section-head">
                <h2 data-sc-i18n-en="Cashback Calculator" data-sc-i18n-am="የካሽባክ ማስሊያ">Cashback Calculator</h2>
                <span>Instant {{ $rateLabel }}% preview</span>
            </div>

            <div class="sc-calc-input-row">
                <label for="sc-loss-input">
                    <span>Daily Settled Net Loss ({{ $currencyCode }})</span>
                    <span class="sc-accent-val">Rate: {{ $rateLabel }}%</span>
                </label>
                <input
                    id="sc-loss-input"
                    type="number"
                    min="0"
                    max="1000000"
                    step="50"
                    value="1000"
                    class="sc-calc-input"
                    data-sc-calc-input
                >
            </div>

            <div class="sc-calc-chips">
                @foreach([150, 200, 500, 1000, 5000, 20000, 25000] as $preset)
                    <button type="button" class="sc-calc-chip {{ $preset === 1000 ? 'is-active' : '' }}" data-sc-preset="{{ $preset }}">{{ number_format($preset) }}</button>
                @endforeach
            </div>

            <div class="sc-calc-result">
                <small>Your Daily Sports Cashback</small>
                <strong data-sc-calc-output>{{ \App\Support\Money::format(min($cfg['max_payout'] > 0 ? $cfg['max_payout'] : 9999999, 1000 * ($cfg['rate_pct'] / 100)), 2) }}</strong>
                <span class="sc-calc-note" data-sc-calc-note>
                    Credited as {{ $balanceModeEn }} — ready to bet or withdraw.
                </span>
            </div>
        </section>
    </div>

    {{-- How It Works & Official Bilingual Rules --}}
    <section class="sc-card" data-testid="cashback-rules-card">
        <div data-sc-lang-panel="en" @if($defaultLang !== 'en') hidden @endif>
            <div class="sc-section-head">
                <h2>How Daily Sports Cashback Works</h2>
                <span>English Terms &amp; Conditions</span>
            </div>

            <div class="sc-steps-grid">
                <article class="sc-step-card">
                    <span class="sc-step-num">1</span>
                    <h3>Bet on Any Sport</h3>
                    <p>Place single or multi-leg pre-match and live sports bets on our Live Sportsbook. No minimum odds or leg count required.</p>
                </article>
                <article class="sc-step-card">
                    <span class="sc-step-num">2</span>
                    <h3>Daily Net-Loss Calculation</h3>
                    <p>At the end of each day, we calculate your settled net loss: <strong>Settled Stakes − Total Wins − Void Refunds</strong>.</p>
                </article>
                <article class="sc-step-card">
                    <span class="sc-step-num">3</span>
                    <h3>Get {{ $rateLabel }}% Back Daily</h3>
                    <p>If your daily net loss is at least {{ $minLossFormatted }}, receive {{ $rateLabel }}% back (up to {{ $maxPayoutFormatted }}/day) directly as {{ $balanceModeEn }}.</p>
                </article>
            </div>

            <ul class="sc-terms-list">
                <li><strong>Eligible Games:</strong> All Sportsbook online bets (Pre-Match and Live, Singles and Accumulators) settled under your player account.</li>
                <li><strong>Formula:</strong> Net Loss = Total Settled Stakes − Total Winnings − Void/Cancelled Ticket Refunds for that calendar day.</li>
                <li><strong>Minimum &amp; Maximum:</strong> Minimum daily net loss to qualify is <strong>{{ $minLossFormatted }}</strong>. Maximum daily cashback payout is <strong>{{ $maxPayoutFormatted }}</strong> per player per day.</li>
                <li><strong>Payout Credit:</strong> Credited daily as <strong>{{ $balanceModeEn }}</strong>. Players can claim any unclaimed eligible day from the past <strong>{{ $cfg['claim_window_days'] }} days</strong> with one tap, and automated daily settlement also credits eligible accounts after midnight.</li>
                <li><strong>Fair Play:</strong> Void or refunded bets are excluded from net loss. One cashback payout is awarded per player per calendar day.</li>
            </ul>
        </div>

        <div data-sc-lang-panel="am" lang="am" @if($defaultLang !== 'am') hidden @endif>
            <div class="sc-section-head">
                <h2>የዕለት ስፖርት ካሽባክ እንዴት ይሰራል?</h2>
                <span>የአማርኛ ደንቦች እና ሁኔታዎች</span>
            </div>

            <div class="sc-steps-grid">
                <article class="sc-step-card">
                    <span class="sc-step-num">1</span>
                    <h3>በማንኛውም ስፖርት ይወራረዱ</h3>
                    <p>በቀጥታ ስፖርት ቡክ ላይ በቅድመ-ጨዋታ እና በቀጥታ ጨዋታዎች ይወራረዱ። ዝቅተኛ ኦድስ ወይም የጨዋታ ብዛት ገደብ የለውም።</p>
                </article>
                <article class="sc-step-card">
                    <span class="sc-step-num">2</span>
                    <h3>የዕለት የተጣራ ኪሳራ ስሌት</h3>
                    <p>በእያንዳንዱ ቀን መጨረሻ የተጠናቀቁ ቲኬቶችዎ ይሰላሉ፦ <strong>ጠቅላላ ውርርድ − ጠቅላላ አሸናፊነት − የተሰረዙ ተመላሾች</strong>።</p>
                </article>
                <article class="sc-step-card">
                    <span class="sc-step-num">3</span>
                    <h3>በየቀኑ {{ $rateLabel }}% ተመላሽ ያግኙ</h3>
                    <p>የቀኑ የተጣራ ኪሳራዎ ቢያንስ {{ $minLossFormatted }} ከሆነ፣ {{ $rateLabel }}% (እስከ {{ $maxPayoutFormatted }} በቀን) በቀጥታ ወደ <strong>{{ $balanceModeAm }}</strong> ይገባልዎታል።</p>
                </article>
            </div>

            <ul class="sc-terms-list">
                <li><strong>ብቁ ጨዋታዎች፦</strong> በመለያዎ የተደረጉ ሁሉም የስፖርት ውርርዶች (ቅድመ-ጨዋታ እና ቀጥታ፣ ነጠላ እና ብዙ ጨዋታዎች) ይካተታሉ።</li>
                <li><strong>ስሌት፦</strong> የተጣራ ኪሳራ = በቀኑ የተጠናቀቁ ውርርዶች ድምር − ያሸነፉት ገንዘብ − የተሰረዙ/ተመላሽ ቲኬቶች።</li>
                <li><strong>ዝቅተኛ እና ከፍተኛ ገደብ፦</strong> ካሽባክ ለማግኘት ዝቅተኛው የዕለት የተጣራ ኪሳራ <strong>{{ $minLossFormatted }}</strong> ሲሆን ከፍተኛው የዕለት ተመላሽ <strong>{{ $maxPayoutFormatted }}</strong> ነው።</li>
                <li><strong>የክፍያ ሁኔታ፦</strong> በየቀኑ እንደ <strong>{{ $balanceModeAm }}</strong> ይከፈላል። ያለፉትን <strong>{{ $cfg['claim_window_days'] }} ቀናት</strong> ያልወሰዷቸውን ብቁ ካሽባኮች በአንድ ጠቅታ መውሰድ ይችላሉ።</li>
                <li><strong>ፍትሃዊ አጠቃቀም፦</strong> የተሰረዙ ቲኬቶች ከኪሳራ ስሌት ይቀነሳሉ። ለእያንዳንዱ ቀን በአንድ ተጫዋች አንድ ጊዜ ብቻ ይከፈላል።</li>
            </ul>
        </div>
    </section>

    {{-- Claim History (Authenticated Players) --}}
    @auth
        <section class="sc-card" data-testid="cashback-history-card">
            <div class="sc-section-head">
                <h2 data-sc-i18n-en="Your Sports Cashback History" data-sc-i18n-am="የስፖርት ካሽባክ ታሪክዎ">Your Sports Cashback History</h2>
                <span>{{ $history->count() }} recent payout{{ $history->count() === 1 ? '' : 's' }}</span>
            </div>

            @if($history->isEmpty())
                <p class="sc-empty-copy">
                    No sports cashback payouts credited yet. Once you have a closed day with at least {{ $minLossFormatted }} net loss, your {{ $rateLabel }}% cashback will appear right here.
                </p>
            @else
                <div class="sc-table-wrap">
                    <table class="sc-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Staked</th>
                                <th>Won</th>
                                <th>Net Loss</th>
                                <th>Rate</th>
                                <th>Cashback Paid</th>
                                <th>Credit Type</th>
                                <th>Source</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($history as $row)
                                <tr>
                                    <td><strong>{{ $row->period_date }}</strong></td>
                                    <td>{{ \App\Support\Money::format($row->total_staked, 2) }}</td>
                                    <td>{{ \App\Support\Money::format($row->total_won, 2) }}</td>
                                    <td>{{ \App\Support\Money::format($row->net_loss, 2) }}</td>
                                    <td>{{ rtrim(rtrim(number_format((float) $row->rate_pct, 2, '.', ''), '0'), '.') }}%</td>
                                    <td class="is-paid">+{{ \App\Support\Money::format($row->cashback_amount, 2) }}</td>
                                    <td><span class="sc-pill-real">{{ $row->isRealBalance() ? 'Real Balance' : 'Bonus' }}</span></td>
                                    <td class="is-muted">{{ $row->sourceLabel() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="sc-mobile-history">
                    @foreach($history as $row)
                        <article class="sc-history-card">
                            <div class="sc-history-card-top">
                                <strong>{{ $row->period_date }}</strong>
                                <strong class="sc-accent-val">+{{ \App\Support\Money::format($row->cashback_amount, 2) }}</strong>
                            </div>
                            <div class="sc-history-card-sub">
                                <span>Net loss {{ \App\Support\Money::format($row->net_loss, 2) }} ({{ rtrim(rtrim(number_format((float) $row->rate_pct, 2, '.', ''), '0'), '.') }}%)</span>
                                <span class="sc-pill-real">{{ $row->isRealBalance() ? 'Real Balance' : 'Bonus' }}</span>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    @endauth
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const langBtns = document.querySelectorAll('[data-sc-lang-btn]');
    const langPanels = document.querySelectorAll('[data-sc-lang-panel]');
    const i18nNodes = document.querySelectorAll('[data-sc-i18n-en]');
    const applyLang = (target) => {
        langBtns.forEach((b) => {
            const active = b.getAttribute('data-sc-lang-btn') === target;
            b.classList.toggle('is-active', active);
            b.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        langPanels.forEach((panel) => {
            panel.hidden = panel.getAttribute('data-sc-lang-panel') !== target;
        });
        i18nNodes.forEach((el) => {
            const text = el.getAttribute(target === 'am' ? 'data-sc-i18n-am' : 'data-sc-i18n-en');
            if (text) el.textContent = text;
        });
    };
    langBtns.forEach((btn) => {
        btn.addEventListener('click', () => applyLang(btn.getAttribute('data-sc-lang-btn')));
    });
    const initialLangBtn = document.querySelector('[data-sc-lang-btn].is-active');
    if (initialLangBtn) applyLang(initialLangBtn.getAttribute('data-sc-lang-btn'));

    const cfg = @json($calcConfig);
    const input = document.querySelector('[data-sc-calc-input]');
    const output = document.querySelector('[data-sc-calc-output]');
    const note = document.querySelector('[data-sc-calc-note]');
    const chips = document.querySelectorAll('[data-sc-preset]');

    const fmt = (n) => `${cfg.currency} ${Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

    const recalc = () => {
        if (!input || !output || !note) return;
        const loss = Math.max(0, parseFloat(input.value) || 0);
        chips.forEach((c) => c.classList.toggle('is-active', Number(c.getAttribute('data-sc-preset')) === loss));

        if (loss < cfg.minLoss) {
            output.textContent = fmt(0);
            note.textContent = `Minimum daily net loss is ${fmt(cfg.minLoss)} to qualify for ${cfg.rate}% cashback.`;
            note.classList.add('is-warn');
            return;
        }

        const raw = Math.round(loss * (cfg.rate / 100) * 100) / 100;
        const capped = cfg.maxPayout > 0 && raw > cfg.maxPayout;
        const payout = capped ? cfg.maxPayout : raw;

        output.textContent = fmt(payout);
        note.classList.remove('is-warn');
        const mode = cfg.realBalance ? 'Real Withdrawable Balance (0× wagering)' : 'Bonus Balance';
        note.textContent = capped
            ? `Daily cap reached (${fmt(cfg.maxPayout)} max/day) · Credited as ${mode}.`
            : `${cfg.rate}% of ${fmt(loss)} net loss · Credited as ${mode}.`;
    };

    if (input) {
        input.addEventListener('input', recalc);
        chips.forEach((chip) => {
            chip.addEventListener('click', () => {
                input.value = chip.getAttribute('data-sc-preset');
                recalc();
            });
        });
        recalc();
    }
});
</script>
@endsection
