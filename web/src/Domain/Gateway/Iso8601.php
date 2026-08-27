<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * Timestamps on the wire (contract §1).
 *
 * **ISO-8601 with an explicit offset, never epoch millis.** The Android client
 * parses every timestamp with `java.time.OffsetDateTime.parse` - a bare number
 * would throw there and the field would silently become 0, which for
 * `expires_at` means "already expired" and for `server_time` means 1970.
 *
 * Asia/Manila, matching `JsonCodec.iso()` on the device. The offset is explicit
 * so the value is unambiguous wherever it is read.
 */
final class Iso8601
{
    public const ZONE = 'Asia/Manila';

    public static function format(int $millis): string
    {
        $seconds = intdiv($millis, 1000);
        $fraction = $millis - ($seconds * 1000);

        $time = (new \DateTimeImmutable('@' . $seconds))
            ->setTimezone(new \DateTimeZone(self::ZONE));

        // Matches ISO_OFFSET_DATE_TIME: milliseconds appear only when non-zero,
        // exactly as java.time formats them.
        return $fraction === 0
            ? $time->format('Y-m-d\TH:i:sP')
            : $time->format('Y-m-d\TH:i:s') . sprintf('.%03d', $fraction) . $time->format('P');
    }

    /** Parses a device-supplied timestamp. Null when unreadable - never a guess. */
    public static function parse(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $time = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }

        return (int) $time->format('Uv');
    }
}
