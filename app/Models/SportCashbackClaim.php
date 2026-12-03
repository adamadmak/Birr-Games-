<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SportCashbackClaim extends Model
{
    public const CREDIT_REAL = 'real';
    public const CREDIT_BONUS = 'bonus';

    public const SOURCE_PLAYER_CLAIM = 'player_claim';
    public const SOURCE_ADMIN_BATCH = 'admin_batch';
    public const SOURCE_SCHEDULED = 'scheduled';

    protected $fillable = [
        'user_id',
        'period_date',
        'total_staked',
        'total_won',
        'total_void',
        'net_loss',
        'rate_pct',
        'cashback_amount',
        'credit_type',
        'source',
        'issued_by_user_id',
        'wallet_transaction_id',
        'claimed_at',
    ];

    protected function casts(): array
    {
        return [
            'total_staked' => 'decimal:2',
            'total_won' => 'decimal:2',
            'total_void' => 'decimal:2',
            'net_loss' => 'decimal:2',
            'rate_pct' => 'decimal:2',
            'cashback_amount' => 'decimal:2',
            'claimed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id')->withTrashed();
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_transaction_id');
    }

    public function periodCarbon(): Carbon
    {
        return Carbon::parse($this->period_date)->startOfDay();
    }

    public function isRealBalance(): bool
    {
        return $this->credit_type === self::CREDIT_REAL;
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_ADMIN_BATCH => 'Admin Daily Batch',
            self::SOURCE_SCHEDULED => 'Auto Daily Payout',
            default => 'Player Claim',
        };
    }
}
