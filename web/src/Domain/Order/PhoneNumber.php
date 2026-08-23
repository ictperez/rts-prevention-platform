<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * Philippine mobile numbers, normalized and validated.
 *
 * The platform stores numbers E.164-normalized as text (DATA_MODEL.md §16.3.6)
 * and the market is the Philippines with +63 numbering (CLAUDE.md §22.3.4).
 * That gives one checkable rule and no more: a mobile number is `+63` followed
 * by ten digits beginning with `9`.
 *
 * **What this deliberately does not do** is decide whether a number is
 * *allocated* or *in service*. Prefix tables change, and a number that looks
 * wrong to a lookup table but works in practice would have the platform
 * flagging a customer who is perfectly reachable. Reachability is answered by a
 * delivery receipt, not by a guess about the prefix - which is why §10.3 lists
 * "SMS delivery receipt reports failure" as the other half of INVALID_PHONE.
 */
final class PhoneNumber
{
    /**
     * Normalizes common Philippine forms to E.164.
     *
     * Accepts `09XXXXXXXXX`, `9XXXXXXXXX`, `639XXXXXXXXX`, `+639XXXXXXXXX`, and
     * anything with spaces, dashes or brackets. Returns null when the input
     * cannot be read as a PH mobile number - **null, never a repaired guess**:
     * a number invented to make a record look complete is a message sent to a
     * stranger.
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $raw) ?? '';

        $national = match (true) {
            str_starts_with($digits, '639') && strlen($digits) === 12 => substr($digits, 2),
            str_starts_with($digits, '09') && strlen($digits) === 11 => substr($digits, 1),
            str_starts_with($digits, '9') && strlen($digits) === 10 => $digits,
            default => null,
        };

        return $national === null ? null : '+63' . $national;
    }

    /** True when the stored value is a well-formed PH mobile number. */
    public static function isValid(?string $e164): bool
    {
        return $e164 !== null && preg_match('/^\+639\d{9}$/', $e164) === 1;
    }

    /** Masked for display and logs (CLAUDE.md §19.6). Never the full number. */
    public static function mask(?string $e164): string
    {
        if ($e164 === null || $e164 === '') {
            return 'no number';
        }

        $digits = preg_replace('/\D/', '', $e164) ?? '';

        return '+63' . str_repeat('•', 6) . substr($digits, -4);
    }
}
