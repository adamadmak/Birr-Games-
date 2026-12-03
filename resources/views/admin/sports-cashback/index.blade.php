@extends('layouts.admin')
@section('title', 'Daily Sports Cashback')

@section('content')
@php
    $rateLabel = rtrim(rtrim(number_format((float) $config['rate_pct'], 2, '.', ''), '0'), '.');
    $maxLabel = $config['max_payout'] > 0 ? \App\Support\Money::format($config['max_payout'], 0) : 'Unlimited';
@endphp

<header class="sb-header">
    <div>
        <span class="sb-eyebrow">Sportsbook Loyalty</span>
        <h1>Daily Sports Cashback ({{ $rateLabel }}%)</h1>
        <p>Configure daily sports net-loss cashback rules, inspect closed-day liability, trigger 1-click daily batch payouts, and audit every credited claim.</p>
    </div>
    <div class="sb-actions">
        <a class="sb-export-btn" href="{{ route('sports-cashback.index') }}" target="_blank" rel="noopener">
            <i class="fa-solid fa-up-right-from-square"></i> Preview Player Page
        </a>
        <a class="sb-export-btn" href="{{ route('admin.sports.tickets') }}">
            <i class="fa-solid fa-ticket"></i> Bet Tickets
        </a>
    </div>
</header>

<section class="sb-kpi-grid" aria-label="Sports cashback summary">
    <article class="sb-kpi-card">
        <span class="sb-kpi-label">Active Rule</span>
        <strong class="sb-kpi-value {{ $config['enabled'] ? 'positive' : '' }}">
            {{ $config['enabled'] ? $rateLabel . '% Active' : 'Paused' }}
        </strong>
        <span class="sb-kpi-sub">Min {{ \App\Support\Money::format($config['min_net_loss'], 0) }} · Cap {{ $maxLabel }}/day · {{ $config['credit_as_real'] ? 'Real Balance' : 'Bonus' }}</span>
    </article>
    <article class="sb-kpi-card">
        <span class="sb-kpi-label">Eligible Players ({{ $selectedDate }})</span>
        <strong class="sb-kpi-value">{{ number_format($preview['eligible_count']) }}</strong>
        <span class="sb-kpi-sub">{{ number_format($preview['already_claimed_count']) }} already credited ({{ \App\Support\Money::format($preview['already_paid_amount'], 2) }})</span>
    </article>
    <article class="sb-kpi-card">
        <span class="sb-kpi-label">Pending Liability ({{ $selectedDate }})</span>
        <strong class="sb-kpi-value">{{ \App\Support\Money::format($preview['total_liability'], 2) }}</strong>
        <span class="sb-kpi-sub">Ready for 1-click batch payout or self-claim</span>
    </article>
    <article class="sb-kpi-card">
        <span class="sb-kpi-label">Total Cashback Paid</span>
        <strong class="sb-kpi-value positive">{{ \App\Support\Money::format($totalPaidAllTime, 2) }}</strong>
        <span class="sb-kpi-sub">{{ number_format($totalClaimsCount) }} verified claim{{ $totalClaimsCount === 1 ? '' : 's' }} all time</span>
    </article>
</section>

@if(! $hasTable)
    <section class="admin-panel sb-filter-card">
        <strong>Database migration required.</strong>
        <p>Run pending migrations in <strong>Configuration → System</strong> to create the <code>sport_cashback_claims</code> table before issuing daily payouts.</p>
        <div>
            <a class="sb-export-btn" href="{{ route('admin.settings.index', ['tab' => 'system']) }}">Go to Configuration</a>
        </div>
    </section>
@else
    <div class="management-grid sb-cashback-grid">
        {{-- Configuration Form --}}
        <section class="admin-panel sb-panel">
            <div class="panel-title">
                <div>
                    <p>Program Rules</p>
                    <h2>Sports Cashback Settings</h2>
                </div>
            </div>
            <form class="admin-form" method="POST" action="{{ route('admin.sports-cashback.update') }}" data-testid="admin-cashback-settings-form">
                @csrf
                @method('PUT')
                <label class="sb-checkbox-row">
                    <input type="checkbox" name="sport_cashback_enabled" value="1" @checked($config['enabled'])>
                    <span>Enable Daily Sports Cashback</span>
                </label>
                <label class="sb-checkbox-row">
                    <input type="checkbox" name="sport_cashback_real_balance" value="1" @checked($config['credit_as_real'])>
                    <span>Credit as Real Withdrawable Balance (0&times; wagering)</span>
                </label>
                <div class="sb-form-grid-two">
                    <label>
                        Cashback Rate
                        <input type="number" step="0.5" min="1" max="50" name="sport_cashback_rate_pct" value="{{ old('sport_cashback_rate_pct', $config['rate_pct']) }}" required>
                        <small class="unit">%</small>
                    </label>
                    <label>
                        Claim Window
                        <input type="number" min="1" max="30" name="sport_cashback_claim_days" value="{{ old('sport_cashback_claim_days', $config['claim_window_days']) }}" required>
                        <small class="unit">Days</small>
                    </label>
                </div>
                <div class="sb-form-grid-two">
                    <label>
                        Min Daily Net Loss
                        <input type="number" step="1" min="0" name="sport_cashback_min_loss" value="{{ old('sport_cashback_min_loss', $config['min_net_loss']) }}" required>
                        <small>Minimum settled loss to qualify ({{ \App\Support\Money::code() }})</small>
                    </label>
                    <label>
                        Max Daily Payout
                        <input type="number" step="1" min="0" name="sport_cashback_max_payout" value="{{ old('sport_cashback_max_payout', $config['max_payout']) }}" required>
                        <small>0 = uncapped daily payout ({{ \App\Support\Money::code() }})</small>
                    </label>
                </div>
                <button type="submit">Save Sports Cashback Rules</button>
            </form>
        </section>

        {{-- 1-Click Daily Batch Issuer & Eligible Preview --}}
        <section class="admin-panel sb-filter-card">
            <div class="panel-title">
                <div>
                    <p>Daily Settlement Desk</p>
                    <h2>Closed-Day Eligible Preview &amp; Batch Payout</h2>
                </div>
            </div>

            <div class="sb-filter-row">
                <form method="GET" action="{{ route('admin.sports-cashback.index') }}" class="sb-filter-row">
                    <input class="sb-date" type="date" name="date" value="{{ $selectedDate }}" max="{{ now()->subDay()->toDateString() }}" aria-label="Inspect closed date">
                    <button type="submit" class="sb-export-btn">Preview</button>
                </form>

                <form method="POST" action="{{ route('admin.sports-cashback.issue-batch') }}" data-testid="admin-cashback-batch-form">
                    @csrf
                    <input type="hidden" name="date" value="{{ $selectedDate }}">
                    <button type="submit" class="sb-filter-btn" @disabled($preview['eligible_count'] === 0 || ! $config['enabled'])>
                        <i class="fa-solid fa-bolt"></i>
                        Issue {{ number_format($preview['eligible_count']) }} Payout{{ $preview['eligible_count'] === 1 ? '' : 's' }} ({{ \App\Support\Money::format($preview['total_liability'], 2) }})
                    </button>
                </form>
            </div>

            <p class="sb-kpi-sub">
                Automated schedule runs <code>php artisan sports:issue-cashback</code> daily at 00:15, and players can also self-claim anytime from <code>/sports-cashback</code>. Unique per-day guards guarantee zero duplicate credits.
            </p>

            @if(count($preview['candidates']) === 0)
                <p class="empty-note">
                    No unclaimed eligible players for <strong>{{ $selectedDate }}</strong>.
                </p>
            @else
                <div class="sb-table-scroll">
                    <table class="sb-table">
                        <thead>
                            <tr>
                                <th>Player</th>
                                <th>Tickets</th>
                                <th>Staked</th>
                                <th>Won</th>
                                <th>Net Loss</th>
                                <th>Cashback Due</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($preview['candidates'] as $cand)
                                <tr>
                                    <td>
                                        <a class="sb-player-name" href="{{ route('admin.members.show', $cand['user']) }}">{{ $cand['user']->name }}</a>
                                        <span class="sb-cell-sub">{{ $cand['user']->phone ?: ($cand['user']->username ?: '—') }}</span>
                                    </td>
                                    <td>{{ $cand['metrics']['tickets_count'] }}</td>
                                    <td>{{ \App\Support\Money::format($cand['metrics']['total_staked'], 2) }}</td>
                                    <td>{{ \App\Support\Money::format($cand['metrics']['total_won'], 2) }}</td>
                                    <td><strong class="sb-money-strong">{{ \App\Support\Money::format($cand['metrics']['net_loss'], 2) }}</strong></td>
                                    <td>
                                        <strong class="sb-money-won">{{ \App\Support\Money::format($cand['metrics']['cashback_amount'], 2) }}</strong>
                                        @if($cand['metrics']['capped'])<span class="sb-cell-sub">capped</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>

    {{-- Recent Credited Claims Ledger --}}
    <section class="sb-table-card">
        <div class="sb-table-head">
            <div>
                <h2>Recent Sports Cashback Payouts</h2>
                <p>Complete audit trail of all player self-claims, admin batch payouts, and automated daily credits.</p>
            </div>
            <span class="sb-count-pill">{{ $claims->count() }} shown</span>
        </div>

        @if($claims->isEmpty())
            <div class="sb-empty-cell">No sports cashback payouts have been credited yet.</div>
        @else
            <div class="sb-table-scroll">
                <table class="sb-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Player</th>
                            <th>Staked</th>
                            <th>Won / Void</th>
                            <th>Net Loss</th>
                            <th>Rate</th>
                            <th>Cashback Paid</th>
                            <th>Credit</th>
                            <th>Source</th>
                            <th>Credited At</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($claims as $claim)
                            <tr>
                                <td><strong class="sb-money-strong">{{ $claim->period_date }}</strong></td>
                                <td>
                                    @if($claim->user)
                                        <a class="sb-player-name" href="{{ route('admin.members.show', $claim->user) }}">{{ $claim->user->name }}</a>
                                        <span class="sb-cell-sub">{{ $claim->user->phone ?: ($claim->user->username ?: '—') }}</span>
                                    @else
                                        Deleted player
                                    @endif
                                </td>
                                <td>{{ \App\Support\Money::format($claim->total_staked, 2) }}</td>
                                <td>{{ \App\Support\Money::format((float) $claim->total_won + (float) $claim->total_void, 2) }}</td>
                                <td>{{ \App\Support\Money::format($claim->net_loss, 2) }}</td>
                                <td>{{ rtrim(rtrim(number_format((float) $claim->rate_pct, 2, '.', ''), '0'), '.') }}%</td>
                                <td><strong class="sb-money-won">+{{ \App\Support\Money::format($claim->cashback_amount, 2) }}</strong></td>
                                <td><span class="sb-badge {{ $claim->isRealBalance() ? 'sb-badge-won' : 'sb-badge-open' }}">{{ $claim->isRealBalance() ? 'Real' : 'Bonus' }}</span></td>
                                <td>
                                    {{ $claim->sourceLabel() }}
                                    @if($claim->issuedBy)<span class="sb-cell-sub">by {{ $claim->issuedBy->name }}</span>@endif
                                </td>
                                <td>{{ $claim->claimed_at?->format('M j, Y H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endif
@endsection
