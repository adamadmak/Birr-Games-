<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Cached Schema::hasTable() guard for hot paths.
 *
 * This host does not run migrations on deploy, so money paths and boot hooks
 * check whether newer tables exist before touching them. Calling
 * Schema::hasTable() directly hits information_schema on every request (and
 * even inside FOR UPDATE locks). Caching positive results in the shared cache
 * eliminates those queries in production while immediately noticing newly
 * migrated tables (negative results are never persisted across requests).
 */
final class TableGuard
{
    private const CACHE_PREFIX = 'schema:has_table:';
    private const TTL_SECONDS = 300;

    /** @var array<string, bool> */
    private static array $memory = [];

    public static function has(string $table): bool
    {
        if (array_key_exists($table, self::$memory)) {
            return self::$memory[$table];
        }

        $useSharedCache = ! app()->runningUnitTests();
        $cacheKey = self::CACHE_PREFIX.$table;

        if ($useSharedCache) {
            try {
                if (Cache::get($cacheKey) === true) {
                    return self::$memory[$table] = true;
                }
            } catch (\Throwable) {
                // Fall through to live Schema check if cache is unavailable.
            }
        }

        try {
            $exists = Schema::hasTable($table);
        } catch (\Throwable) {
            $exists = false;
        }

        self::$memory[$table] = $exists;

        if ($exists && $useSharedCache) {
            try {
                Cache::put($cacheKey, true, self::TTL_SECONDS);
            } catch (\Throwable) {
                // Non-fatal: in-request memoisation still holds.
            }
        }

        return $exists;
    }

    public static function flush(?string $table = null): void
    {
        if ($table !== null) {
            unset(self::$memory[$table]);
            try {
                Cache::forget(self::CACHE_PREFIX.$table);
            } catch (\Throwable) {
            }

            return;
        }

        $tables = array_keys(self::$memory);
        self::$memory = [];
        foreach ($tables as $name) {
            try {
                Cache::forget(self::CACHE_PREFIX.$name);
            } catch (\Throwable) {
            }
        }
    }
}
