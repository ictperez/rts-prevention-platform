<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * One entry in an order's timeline.
 *
 * Append-only. A rejected transition is recorded here too - an out-of-order
 * courier event that changed nothing is exactly the thing someone will need to
 * see when they ask why an order looks wrong.
 */
final readonly class OrderEvent
{
    public function __construct(
        public string $eventId,
        public string $orderId,
        public string $type,
        public string $detail,
        public string $source,
        public string $actor,
        public int $occurredAtMillis,
        /**
         * The vendor's event id, when there was one.
         *
         * Deliberately NOT the row's identity: one source event can produce
         * several timeline rows - applied once, then skipped each time the
         * courier redelivers it - and every one of those is worth seeing.
         * Deduplication keys on this; the row keys on eventId.
         */
        public string $sourceEventId = '',
        public string $correlationId = '',
    ) {
    }
}
