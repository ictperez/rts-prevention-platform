<?php

declare(strict_types=1);

namespace Rts\Domain\Messaging;

/**
 * Outbound message status.
 *
 * Mirrors the gateway contract's `message_status`, because a second vocabulary
 * for the same thing is a mapping bug waiting to happen.
 */
enum MessageStatus: string
{
    case QUEUED = 'QUEUED';
    case SENT = 'SENT';
    case SEND_FAILED = 'SEND_FAILED';
    case DELIVERED = 'DELIVERED';
    case DELIVERY_FAILED = 'DELIVERY_FAILED';

    /**
     * No delivery report arrived, and none is coming.
     *
     * **A normal terminal state, not a failure.** Whether the carrier returns
     * delivery reports at all is unverified (register V1), so silence must
     * never be read as unreachable - that would manufacture INVALID_PHONE
     * signals out of nothing.
     */
    case DELIVERY_UNKNOWN = 'DELIVERY_UNKNOWN';
    case EXPIRED = 'EXPIRED';

    /** The send was interrupted and cannot be proven either way; never re-sent. */
    case SEND_INDETERMINATE = 'SEND_INDETERMINATE';

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::DELIVERED,
            self::DELIVERY_FAILED,
            self::DELIVERY_UNKNOWN,
            self::EXPIRED,
            self::SEND_FAILED,
            self::SEND_INDETERMINATE,
        ], true);
    }

    /** Only a genuine failure to reach the handset feeds INVALID_PHONE. */
    public function indicatesUnreachable(): bool
    {
        return $this === self::DELIVERY_FAILED;
    }
}
