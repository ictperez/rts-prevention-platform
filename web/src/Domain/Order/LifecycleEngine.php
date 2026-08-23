<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * Applies lifecycle transitions (CLAUDE.md §5.4).
 *
 * Pure: it takes the order's current state and the history of source event ids
 * already seen, and returns a decision. No I/O, no clock, no randomness - so
 * every rule below is testable by table rather than by orchestration.
 *
 * Three rules do the real work, and all three exist because real courier feeds
 * misbehave:
 *
 *  1. **Idempotent.** The same (order, state, source event) must not re-fire an
 *     automation. Redelivery is normal; a duplicate customer SMS is not.
 *  2. **Out-of-order tolerant.** DELIVERED can arrive before OUT_FOR_DELIVERY.
 *     A regression is recorded as an anomaly rather than "fixed" by rewriting
 *     where the order is.
 *  3. **Never regress a terminal state.** A delivered order does not go back
 *     into transit because a stale event turned up.
 */
final class LifecycleEngine
{
    /**
     * @param list<string> $seenEventIds source event ids already applied to this order
     */
    public function decide(LifecycleState $current, Transition $transition, array $seenEventIds): TransitionDecision
    {
        if ($transition->to === LifecycleState::UNKNOWN) {
            return new TransitionDecision(
                TransitionOutcome::REJECTED_UNKNOWN,
                $current,
                $current,
                'unmapped vendor status - raise a SystemEvent for mapping review rather than guessing',
            );
        }

        if ($transition->sourceEventId !== '' && in_array($transition->sourceEventId, $seenEventIds, true)) {
            return new TransitionDecision(
                TransitionOutcome::SKIPPED_DUPLICATE,
                $current,
                $current,
                sprintf('source event %s already applied', $transition->sourceEventId),
            );
        }

        if ($current === $transition->to) {
            // Same state again from a different event: not a duplicate event,
            // but not a change either. Nothing downstream should re-fire.
            return new TransitionDecision(
                TransitionOutcome::SKIPPED_DUPLICATE,
                $current,
                $current,
                'order is already in this state',
            );
        }

        if ($current->isTerminal()) {
            return new TransitionDecision(
                TransitionOutcome::REJECTED_REGRESSION,
                $current,
                $current,
                sprintf('%s is terminal; %s arrived afterwards', $current->value, $transition->to->value),
            );
        }

        if ($transition->to->ordinal() < $current->ordinal()) {
            return new TransitionDecision(
                TransitionOutcome::REJECTED_REGRESSION,
                $current,
                $current,
                sprintf(
                    'out-of-order event: %s is behind %s - recorded as an anomaly, state unchanged',
                    $transition->to->value,
                    $current->value,
                ),
            );
        }

        return new TransitionDecision(
            TransitionOutcome::APPLIED,
            $current,
            $transition->to,
            sprintf('%s -> %s by %s', $current->value, $transition->to->value, $transition->source->value),
        );
    }
}
