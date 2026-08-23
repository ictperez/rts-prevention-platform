<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * What kind of reply a message invites (CLAUDE.md §7.3, DATA_MODEL.md §4.10).
 *
 * This is what makes an inbound `"YES"` resolvable. A bare affirmative means
 * nothing on its own - yes to what? - so every outbound message records the
 * context it established, and an inbound reply is read against it, months later
 * if a dispute requires it.
 *
 * **The awareness SMS declares `ORDER_DETAILS_CONFIRMATION` even though it asks
 * for nothing** (INBOUND_SMS.md §7). If a customer volunteers *"tama po"*, that
 * is a genuine confirmation and deserves to be captured as one.
 */
enum ExpectedReplyContext: string
{
    case NONE = 'NONE';
    case ORDER_DETAILS_CONFIRMATION = 'ORDER_DETAILS_CONFIRMATION';
    case AVAILABILITY_QUERY = 'AVAILABILITY_QUERY';
    case RESCHEDULE_PROPOSAL = 'RESCHEDULE_PROPOSAL';
    case CANCELLATION_CONFIRMATION = 'CANCELLATION_CONFIRMATION';
    case CORRECTION_CONFIRMATION = 'CORRECTION_CONFIRMATION';

    public static function parse(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::NONE;
    }
}
