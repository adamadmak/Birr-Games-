<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class PlatformSetting extends Model
{
    private const SHARED_CACHE_KEY = 'platform_settings.all';
    private const SHARED_CACHE_TTL = 300;

    protected static array $valueCache = [];

    public $timestamps = false;

    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    protected static bool $allLoaded = false;

    /**
     * Settings are read a handful of times per page — limits, prizes, welcome balance — and
     * each miss used to be its own query. The table is tiny, so the first read pulls the lot
     * and every later read is served from memory.
     */
    public static function valueFor(string $key, mixed $default = null): mixed
    {
        if (! static::$allLoaded && ! array_key_exists($key, static::$valueCache)) {
            static::warm();
        }

        return static::$valueCache[$key] ?? $default;
    }

    /** Load every setting in one query (backed by shared cache across requests). */
    public static function warm(): void
    {
        try {
            $all = Cache::remember(
                self::SHARED_CACHE_KEY,
                self::SHARED_CACHE_TTL,
                static fn (): array => static::query()->pluck('value', 'key')->all()
            );
            static::$valueCache = (is_array($all) ? $all : []) + static::$valueCache;
            static::$allLoaded = true;
        } catch (\Throwable) {
            try {
                static::$valueCache = static::query()->pluck('value', 'key')->all() + static::$valueCache;
                static::$allLoaded = true;
            } catch (\Throwable) {
                // A missing table during install or migration must not break page rendering.
                static::$allLoaded = false;
            }
        }
    }

    public static function telegramSupportUrl(): string
    {
        $val = trim((string) static::valueFor('telegram_support_username', 'FaithAdam'));
        if ($val === '') {
            $val = 'FaithAdam';
        }
        if (str_starts_with($val, 'http://') || str_starts_with($val, 'https://')) {
            return $val;
        }

        return 'https://t.me/'.ltrim($val, '@');
    }

    public static function flushValueCache(): void
    {
        static::$valueCache = [];
        static::$allLoaded = false;
        try {
            Cache::forget(self::SHARED_CACHE_KEY);
        } catch (\Throwable) {
        }
    }
}
