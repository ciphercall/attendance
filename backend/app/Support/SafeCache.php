<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Cache facade wrapper that never takes a page down when Redis/file cache is
 * unavailable (the dashboard, attendance requests and register pages all read
 * cache on first render).
 */
class SafeCache
{
    public static function remember(string $key, int|\DateInterval|\DateTimeInterface|null $ttl, Closure $callback): mixed
    {
        try {
            return Cache::remember($key, $ttl, $callback);
        } catch (Throwable) {
            return $callback();
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        try {
            return Cache::get($key, $default);
        } catch (Throwable) {
            return $default;
        }
    }

    public static function put(string $key, mixed $value, int|\DateInterval|\DateTimeInterface|null $ttl = null): bool
    {
        try {
            Cache::put($key, $value, $ttl);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public static function forget(string $key): bool
    {
        try {
            return Cache::forget($key);
        } catch (Throwable) {
            return false;
        }
    }

    public static function has(string $key): bool
    {
        try {
            return Cache::has($key);
        } catch (Throwable) {
            return false;
        }
    }
}
