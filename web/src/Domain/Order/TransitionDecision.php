<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/** The engine's answer: what happened, and why - always explainable. */
final readonly class TransitionDecision
{
    public function __construct(
        public TransitionOutcome $outcome,
        public LifecycleState $previous,
        public LifecycleState $current,
        public string $reason,
    ) {
    }
}
