<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/** What the lifecycle engine did with a proposed transition. */
enum TransitionOutcome: string
{
    case APPLIED = 'APPLIED';
    /** Same (order, state, source event) seen before. A no-op, not an error. */
    case SKIPPED_DUPLICATE = 'SKIPPED_DUPLICATE';
    /** Arrived out of order, or after a terminal state. Recorded, not applied. */
    case REJECTED_REGRESSION = 'REJECTED_REGRESSION';
    /** An unmapped vendor status. Raises an event for mapping review. */
    case REJECTED_UNKNOWN = 'REJECTED_UNKNOWN';

    public function changedState(): bool
    {
        return $this === self::APPLIED;
    }
}
