<?php

declare(strict_types=1);

namespace Rts\Domain\Messaging;

/** A status change reported by the transport for one outbound message. */
final readonly class DeliveryEvent
{
    public function __construct(
        public string $messageId,
        public MessageStatus $status,
        public int $occurredAtMillis,
        public ?string $failureReason = null,
        public int $segmentsSent = 1,
    ) {
    }
}
