<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * How an inbound message was attached to an order (INBOUND_SMS.md §6.4).
 *
 * `AMBIGUOUS` is a first-class outcome, not a failure to try harder. Attaching
 * a cancellation to the wrong order is worse than asking a human, so two
 * plausible candidates are recorded as ambiguous and routed to staff - never
 * resolved by picking one.
 */
enum OrderMatchMethod: string
{
    case EXPLICIT_REF = 'EXPLICIT_REF';
    case RECENT_OUTBOUND = 'RECENT_OUTBOUND';
    case SINGLE_ACTIVE = 'SINGLE_ACTIVE';
    case AMBIGUOUS = 'AMBIGUOUS';
    case NONE = 'NONE';

    public function identifiesOneOrder(): bool
    {
        return match ($this) {
            self::EXPLICIT_REF, self::RECENT_OUTBOUND, self::SINGLE_ACTIVE => true,
            default => false,
        };
    }

    public function describe(): string
    {
        return match ($this) {
            self::EXPLICIT_REF => 'the message names the order',
            self::RECENT_OUTBOUND => 'the order of the most recent message we sent',
            self::SINGLE_ACTIVE => 'the customer has one active order',
            self::AMBIGUOUS => 'more than one order could be meant - not guessed',
            self::NONE => 'no order could be identified',
        };
    }
}
