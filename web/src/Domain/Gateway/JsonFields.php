<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * Reading fields out of a device-supplied JSON body (contract §11.6).
 *
 * Everything the device sends is untrusted input, so every reader here is
 * **strict about type and rejects rather than coerces**: a JSON number where a
 * string belongs is a malformed request, not a value to cast. That mirrors the
 * `isString` checks in the Kotlin bootstrap, and it is what stops a body like
 * `{"device_id": 12}` from quietly becoming the string `"12"` and matching
 * something.
 */
final class JsonFields
{
    /** @param array<string,mixed> $body */
    public static function text(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * A string that is present and within bounds, or null.
     *
     * @param array<string,mixed> $body
     */
    public static function bounded(array $body, string $key, int $min, int $max): ?string
    {
        $value = self::text($body, $key);
        if ($value === null) {
            return null;
        }

        $length = strlen($value);

        return $length >= $min && $length <= $max ? $value : null;
    }

    /**
     * An integer, or null.
     *
     * Accepts only a JSON integer. A float or a numeric string is refused: the
     * device sends integers for these fields, and anything else means the
     * payload is not the one this contract describes.
     *
     * @param array<string,mixed> $body
     */
    public static function int(array $body, string $key): ?int
    {
        $value = $body[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /** @param array<string,mixed> $body */
    public static function bool(array $body, string $key): ?bool
    {
        $value = $body[$key] ?? null;

        return is_bool($value) ? $value : null;
    }

    /**
     * A JSON array of objects, or null when the key is absent or the wrong shape.
     *
     * @param array<string,mixed> $body
     * @return list<array<string,mixed>>|null
     */
    public static function objectList(array $body, string $key): ?array
    {
        $value = $body[$key] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }

        $items = [];
        foreach ($value as $item) {
            if (!is_array($item) || array_is_list($item)) {
                return null;
            }
            $items[] = $item;
        }

        return $items;
    }
}
