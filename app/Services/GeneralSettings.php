<?php

namespace App\Services;

use App\Models\GeneralSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

final class GeneralSettings
{
    public const CACHE_KEY = 'general_settings:all';

    /** @return array<string, string|null> */
    private static function all(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, fn () => GeneralSetting::query()->pluck('value', 'key')->all());
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget('platform_config:show');
    }

    public static function string(string $key, string $fallback): string
    {
        $value = self::all()[$key] ?? null;
        return $value === null ? $fallback : (string) $value;
    }

    public static function int(string $key, int $fallback): int
    {
        $value = self::all()[$key] ?? null;
        return $value === null ? $fallback : max(0, (int) $value);
    }

    public static function decimal(string $key, float $fallback): float
    {
        $value = self::all()[$key] ?? null;
        return $value === null ? $fallback : max(0, (float) $value);
    }

    public static function bool(string $key, bool $fallback): bool
    {
        $value = self::all()[$key] ?? null;
        return $value === null ? $fallback : filter_var($value, FILTER_VALIDATE_BOOL);
    }

    public static function secret(string $key, ?string $fallback = null): ?string
    {
        $value = self::all()[$key] ?? null;
        if ($value === null || $value === '') {
            return $fallback;
        }

        try {
            return Crypt::decryptString((string) $value);
        } catch (\Throwable) {
            // Existing installations may have stored this value before
            // encrypted settings were introduced.
            return (string) $value;
        }
    }
}
