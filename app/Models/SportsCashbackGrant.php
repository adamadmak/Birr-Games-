<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SportsCashbackGrant extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_FORFEITED = 'forfeited';

    protected $fillable = [
        'user_id',
        'period_key',
        'period_start',
        'period_end',
        'real_staked',
        'real_returned',
        'net_loss',
        'percent',
        'amount',
        'forfeited',
        'status',
        'source',
        'expires_at',
        'closed_at',
        'forfeit_reason',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'real_staked' => 'decimal:2',
            'real_returned' => 'decimal:2',
            'net_loss' => 'decimal:2',
            'percent' => 'decimal:2',
            'amount' => 'decimal:2',
            'forfeited' => 'decimal:2',
            'expires_at' => 'datetime',
            'closed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function remaining(): float
    {
        if ($this->status !== self::STATUS_ACTIVE) {
            return 0.0;
        }

        return max(0.0, round((float) $this->amount - (float) $this->forfeited, 2));
    }
}
