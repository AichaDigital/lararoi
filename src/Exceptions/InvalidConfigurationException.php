<?php

declare(strict_types=1);

namespace Aichadigital\Lararoi\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when a scalar `lararoi.*` setting holds a value that cannot be read
 * as the type the package needs (e.g. `cache.ttl` = "24h").
 *
 * A malformed value fails loud instead of silently falling back to the
 * default: a typo in a consumer's .env must not change behaviour unnoticed.
 * The message names the key and the received type, never the value.
 */
class InvalidConfigurationException extends InvalidArgumentException
{
    public static function forKey(string $key, string $expected, mixed $value): self
    {
        return new self(sprintf(
            'Invalid lararoi configuration: "lararoi.%s" must be %s, got %s.',
            $key,
            $expected,
            get_debug_type($value),
        ));
    }
}
