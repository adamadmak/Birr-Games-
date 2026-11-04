<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * The screenshot a player attaches to a deposit, for the agent to check the
 * transfer against before approving.
 *
 * Kept in the database rather than on disk: the host replaces the container
 * on every deploy, and a screenshot that disappears is no evidence at all.
 * Every image is re-encoded on the way in (App\Services\DepositProofStore),
 * so what is stored is always a plain JPEG with no metadata.
 */
class DepositProof extends Model
{
    protected $fillable = ['agent_order_id', 'user_id', 'mime', 'bytes', 'width', 'height', 'data', 'content_hash'];

    protected $hidden = ['data', 'content_hash'];

    public const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(AgentOrder::class, 'agent_order_id');
    }

    /**
     * Migrations are applied by hand on this host (App\Services\PendingMigrations),
     * so the table is created on first use, the way site_media is. The migration
     * file is guarded the same way; whichever runs first wins.
     */
    public static function ensureTable(): void
    {
        if (! Schema::hasTable('deposit_proofs')) {
            Schema::create('deposit_proofs', function ($table) {
                $table->id();
                $table->unsignedBigInteger('agent_order_id')->unique();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('mime', 40);
                $table->unsignedInteger('bytes')->default(0);
                $table->unsignedSmallInteger('width')->default(0);
                $table->unsignedSmallInteger('height')->default(0);
                // sha256 of the file the player sent: one slip may back one deposit.
                $table->string('content_hash', 64)->nullable()->index();
                $table->longText('data');
                $table->timestamps();
            });

            return;
        }

        // A table made before slips were mandatory has no fingerprint column yet.
        if (! Schema::hasColumn('deposit_proofs', 'content_hash')) {
            Schema::table('deposit_proofs', function ($table) {
                $table->string('content_hash', 64)->nullable()->index();
            });
        }
    }

    /** Whether slips are being fingerprinted on this database yet (the column may not be there). */
    public static function hasFingerprintColumn(): bool
    {
        try {
            return Schema::hasColumn('deposit_proofs', 'content_hash');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether this exact file already backs another deposit that is still open
     * or was paid. A refused or cancelled deposit frees its slip, so a player
     * who photographed the wrong one can try again.
     */
    public static function fingerprintInUse(string $fingerprint, ?int $exceptOrderId = null): bool
    {
        if (! self::available() || ! self::hasFingerprintColumn()) {
            return false;
        }

        return self::query()
            ->where('content_hash', $fingerprint)
            ->when($exceptOrderId, fn ($query) => $query->where('agent_order_id', '!=', $exceptOrderId))
            ->whereIn('agent_order_id', AgentOrder::query()->whereIn('status', ['pending', 'success'])->select('id'))
            ->exists();
    }
    public static function available(): bool
    {
        try {
            return Schema::hasTable('deposit_proofs');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Which of these orders have a screenshot, without loading any image data.
     *
     * @param  iterable<AgentOrder>  $orders
     * @return array<int, true> keyed by order id
     */
    public static function idsFor(iterable $orders): array
    {
        $ids = collect($orders)->pluck('id')->filter()->all();
        if ($ids === [] || ! self::available()) {
            return [];
        }

        return array_fill_keys(self::query()->whereIn('agent_order_id', $ids)->pluck('agent_order_id')->all(), true);
    }
}
