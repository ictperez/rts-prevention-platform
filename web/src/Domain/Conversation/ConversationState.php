<?php

declare(strict_types=1);

namespace Rts\Domain\Conversation;

/** Where a thread stands (CLAUDE.md §9.5, DATA_MODEL.md §4.14). */
enum ConversationState: string
{
    case OPEN = 'OPEN';
    /** We answered; the ball is with the customer. */
    case PENDING_CUSTOMER = 'PENDING_CUSTOMER';
    /** The customer said something and nobody has dealt with it. */
    case PENDING_STAFF = 'PENDING_STAFF';
    case RESOLVED = 'RESOLVED';

    public function needsAttention(): bool
    {
        return $this === self::OPEN || $this === self::PENDING_STAFF;
    }
}
