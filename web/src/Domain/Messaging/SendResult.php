<?php

declare(strict_types=1);

namespace Rts\Domain\Messaging;

/** What a transport did with a message it was handed. */
enum SendOutcome: string
{
    case ACCEPTED = 'ACCEPTED';
    /** Already known to the transport. A success: it prevents a double send. */
    case DUPLICATE_IGNORED = 'DUPLICATE_IGNORED';
    case REJECTED_EXPIRED = 'REJECTED_EXPIRED';
    case REJECTED_INVALID = 'REJECTED_INVALID';
    /**
     * Handed to a transport that will send it later, and has not yet.
     *
     * The Android gateway is pull-based: the platform enqueues, a device leases
     * the message minutes later, and only then does an SMS exist. ACCEPTED
     * would map to an outbox status of SENT, which would be a plain untruth -
     * and one the operator screen would repeat. The real SENT arrives as a
     * delivery status report from the handset that actually sent it.
     */
    case QUEUED_FOR_DEVICE = 'QUEUED_FOR_DEVICE';
    /** A gate is closed. Nothing was transmitted, and nothing was lost. */
    case BLOCKED_BY_GATE = 'BLOCKED_BY_GATE';
    case TRANSPORT_UNAVAILABLE = 'TRANSPORT_UNAVAILABLE';
}

final readonly class SendResult
{
    public function __construct(
        public SendOutcome $outcome,
        public string $messageId,
        public string $detail = '',
    ) {
    }

    public function isAccepted(): bool
    {
        return $this->outcome === SendOutcome::ACCEPTED;
    }
}
