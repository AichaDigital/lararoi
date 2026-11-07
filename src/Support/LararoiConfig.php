<?php

declare(strict_types=1);

namespace Aichadigital\Lararoi\Support;

use Aichadigital\Lararoi\Exceptions\InvalidConfigurationException;
use Illuminate\Support\Facades\Log;

/**
 * Typed read point for every scalar `lararoi.*` setting (AID-1885).
 *
 * Values reach the config repository untyped: env() returns strings for
 * anything that is not true/false/null, and a published config/lararoi.php
 * may hold whatever the consumer wrote. Reading them raw broke the package
 * under strict types (`CACHE_TTL=3600` in a .env reached Carbon::addSeconds()
 * as a string and threw a TypeError). Every scalar read goes through here:
 *
 * - each read carries its default at the read point (CONSTITUTION §13.5), so
 *   an older published config that lacks a key keeps the package behaviour;
 * - a value that cannot be read as the needed type fails loud with
 *   InvalidConfigurationException instead of falling back silently.
 *
 * tests/Unit/Config/ConfigReadDefaultsTest pins that these keys are read
 * nowhere else.
 */
final class LararoiConfig
{
    public const DEFAULT_CACHE_TTL = 86400;

    public const DEFAULT_TIMEOUT = 15;

    public static function cacheEnabled(): bool
    {
        return self::bool('cache.enabled', true);
    }

    /**
     * Cache time to live in seconds; 0 means every entry is already expired.
     */
    public static function cacheTtl(): int
    {
        return self::int('cache.ttl', self::DEFAULT_CACHE_TTL, min: 0);
    }

    /**
     * Provider request timeout in seconds.
     */
    public static function timeout(): int
    {
        return self::int('timeout', self::DEFAULT_TIMEOUT, min: 1);
    }

    public static function viesTestMode(): bool
    {
        return self::bool('vies.test_mode', false);
    }

    public static function isvatUseLive(): bool
    {
        return self::bool('provider_config.isvat.use_live', false);
    }

    /**
     * Explicit activation flag of a paid provider; defaults to true so the API
     * key alone activates it.
     */
    public static function providerEnabled(string $provider): bool
    {
        return self::bool("provider_config.{$provider}.enabled", true);
    }

    public static function trackingEnabled(): bool
    {
        return self::bool('tracking.enabled', false);
    }

    /**
     * Read a boolean setting. Accepts bools, 0/1 and the strings PHP's
     * FILTER_VALIDATE_BOOLEAN understands (true/false, 1/0, on/off, yes/no).
     * Null or an empty string means "not set" and yields the default.
     *
     * Any other scalar keeps the 1.x reading — PHP truthiness, what the flags
     * were checked with before — and logs a warning once per key: a consumer
     * whose .env says `VIESAPI_ENABLED=enabled` had the provider on, and a
     * minor release must not switch it off or crash on it. Non-scalars throw.
     */
    public static function bool(string $key, bool $default): bool
    {
        $value = config("lararoi.{$key}", $default);

        if ($value === null || $value === '') {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsed !== null) {
                return $parsed;
            }
        }

        if (! is_scalar($value)) {
            throw InvalidConfigurationException::forKey($key, 'a boolean (true/false, 1/0, on/off, yes/no)', $value);
        }

        self::warnOnce($key);

        return (bool) $value;
    }

    /**
     * Read an integer setting. Accepts ints, integral floats and strings of
     * decimal digits (surrounding whitespace allowed). Null or an empty string
     * means "not set" and yields the default.
     */
    public static function int(string $key, int $default, int $min = PHP_INT_MIN): int
    {
        $value = config("lararoi.{$key}", $default);

        if ($value === null || $value === '') {
            return $default;
        }

        $parsed = match (true) {
            is_int($value) => $value,
            is_float($value) && floor($value) === $value && abs($value) <= PHP_INT_MAX => (int) $value,
            is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1 => (int) trim($value),
            default => null,
        };

        if ($parsed === null || $parsed < $min) {
            throw InvalidConfigurationException::forKey($key, "an integer >= {$min}", $value);
        }

        return $parsed;
    }

    /**
     * @var array<string, true>
     */
    private static array $warned = [];

    /**
     * @internal Test seam: forget which keys already warned.
     */
    public static function flushWarnings(): void
    {
        self::$warned = [];
    }

    private static function warnOnce(string $key): void
    {
        if (isset(self::$warned[$key])) {
            return;
        }

        self::$warned[$key] = true;

        // The value itself is never logged: it may sit next to credentials.
        Log::warning("lararoi: \"lararoi.{$key}\" is not a recognised boolean (true/false, 1/0, on/off, yes/no); "
            .'it is read by PHP truthiness for compatibility. Fix the value: 2.0 will reject it.');
    }
}
