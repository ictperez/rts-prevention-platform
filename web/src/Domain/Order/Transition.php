<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * One proposed lifecycle change.
 *
 * `sourceEventId` is what makes idempotency possible: courier webhooks are
 * redelivered, and re-firing an automation because a network retried is how a
 * customer gets the same SMS twice.
 */
final readonly class Transition
{
    public function __construct(
        public LifecycleState $to,
        public TransitionSource $source,
        public string $sourceEventId,
        public string $actor,
        public int $occurredAtMillis,
        public string $correlationId = '',
    ) {
    }
}
