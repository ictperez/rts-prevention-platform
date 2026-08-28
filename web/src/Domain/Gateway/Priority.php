<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * Send-ordering hint (contract §10, `Enums.kt`).
 *
 * **An ordering hint and nothing else.** Contract §6.1 is explicit that
 * priority is "not a pacing bypass": a HIGH message is handed to the device
 * earlier, and is then paced by exactly the same local limits as every other
 * message. Nothing here may widen a rate limit.
 */
enum Priority: string
{
    case HIGH = 'HIGH';
    case NORMAL = 'NORMAL';
    case LOW = 'LOW';

    /** Unrecognised values become NORMAL, matching `Priority.parse` on the device. */
    public static function parse(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::NORMAL;
    }

    /** Lower sorts first. The queue orders by this, then by age. */
    public function rank(): int
    {
        return match ($this) {
            self::HIGH => 0,
            self::NORMAL => 1,
            self::LOW => 2,
        };
    }
}
