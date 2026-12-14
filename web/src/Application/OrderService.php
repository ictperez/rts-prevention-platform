<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\LifecycleEngine;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\OrderEvent;
use Rts\Domain\Order\Transition;
use Rts\Domain\Order\TransitionSource;
use Rts\Domain\Order\TransitionDecision;
use Rts\Application\Automation\AutomationEngine;
use Rts\Domain\Automation\AutomationTrigger;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Repository\OrderRepository;
use Rts\Domain\Risk\RiskAssessment;
use Rts\Domain\Risk\RiskScorer;
use Rts\Domain\Risk\Signal;

/**
 * Lifecycle transitions and rescoring, joined up.
 *
 * The pairing is the point: risk is recalculated **on every relevant event**
 * rather than on a schedule (CLAUDE.md §10.5.2). A failed delivery that raises
 * an order to CRITICAL six hours before anyone looks at a nightly batch is a
 * prevention opportunity already lost.
 */
final class OrderService
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly LifecycleEngine $lifecycle,
        private readonly RiskScorer $scorer,
        private readonly ?AutomationEngine $engine = null,
        private readonly ?\Rts\Domain\Repository\MessageRepository $messages = null,
        private readonly ?\Rts\Domain\Repository\ReviewTokenRepository $reviewTokens = null,
    ) {
    }

    /**
     * Records a new order and fires its awareness message (§6.2).
     *
     * ORDER_CREATED is the trigger: the customer learns the order exists, what
     * it contains and what it costs, before it is packed. Everything the
     * awareness SMS prevents - the wrong address, the wrong number, the order
     * nobody remembers placing - is cheapest to fix at this moment and most
     * expensive to fix after handover.
     *
     * The message goes through the ordinary send pipeline, so the gates decide
     * whether anything is transmitted. With SMS_ALLOW_SEND closed it lands in
     * the outbox, which is the correct outcome in development.
     */
    public function recordNewOrder(Order $order, int $nowMillis, string $sourceEventId = ''): TransitionDecision
    {
        $this->orders->save($order);

        $decision = $this->applyTransition($order, new Transition(
            LifecycleState::ORDER_CREATED,
            TransitionSource::PLATFORM,
            $sourceEventId !== '' ? $sourceEventId : 'intake_' . $order->orderId,
            'intake',
            $nowMillis,
        ));

        // The awareness SMS is no longer wired in here. ORDER_CREATED fires
        // the automation engine, and what happens next is configuration an
        // administrator owns (§8.1) rather than a call in this method.
        $this->fireTrigger(AutomationTrigger::ORDER_CREATED, $order, $nowMillis, $sourceEventId);

        return $decision;
    }

    /**
     * Applies a transition and records what happened - including when nothing
     * happened, because a rejected event is exactly what someone needs to see
     * when an order looks wrong.
     */
    public function applyTransition(Order $order, Transition $transition): TransitionDecision
    {
        $decision = $this->lifecycle->decide(
            $order->lifecycleState,
            $transition,
            $this->orders->appliedEventIds($order->orderId),
        );

        if ($decision->outcome->changedState()) {
            $order->lifecycleState = $decision->current;
            $this->orders->save($order);
        }

        $firesTrigger = $decision->outcome->changedState()
            && $decision->current !== LifecycleState::ORDER_CREATED
                ? AutomationTrigger::forLifecycleState($decision->current)
                : null;

        $this->orders->appendEvent(new OrderEvent(
            // A fresh row id every time. Reusing the vendor's event id here
            // would make a redelivered event collide with the row that recorded
            // its first arrival - and the second arrival is worth recording.
            eventId: 'evt_' . bin2hex(random_bytes(8)),
            orderId: $order->orderId,
            type: $decision->outcome->value,
            detail: $decision->reason,
            source: $transition->source->value,
            actor: $transition->actor,
            occurredAtMillis: $transition->occurredAtMillis,
            sourceEventId: $transition->sourceEventId,
            correlationId: $transition->correlationId,
        ));

        if ($decision->outcome->changedState() && $decision->current === LifecycleState::ORDER_CANCELLED) {
            // Before the trigger fires, so the closing text is the last one
            // queued and is not itself swept up.
            $this->closeCancelledOrder($order, $transition->occurredAtMillis);
        }

        if ($firesTrigger !== null) {
            $this->fireTrigger($firesTrigger, $order, $transition->occurredAtMillis, $transition->sourceEventId);
        }

        return $decision;
    }

    /**
     * What cancellation stops (D7, owner 2026-12-14): texts still waiting for
     * this order are cancelled, and the review link is revoked (§17.3).
     * Further status texts need no stopping - the state is terminal, so no
     * later Pancake status can fire one.
     */
    private function closeCancelledOrder(Order $order, int $nowMillis): void
    {
        $this->messages?->cancelQueuedForOrder($order->orderId, 'order cancelled');
        $this->reviewTokens?->revokeAllForOrder($order->orderId, $nowMillis, 'order cancelled');
    }

    /**
     * Fires the automations bound to a lifecycle transition.
     *
     * Only an applied transition fires anything: a redelivered or out-of-order
     * courier event changed nothing, so it must not cause a message either.
     */
    public function fireTrigger(
        AutomationTrigger $trigger,
        Order $order,
        int $nowMillis,
        string $sourceEventId = '',
    ): array {
        return $this->engine?->fire($trigger, $order, $nowMillis, $sourceEventId) ?? [];
    }

    /**
     * Recomputes and stores the risk assessment.
     *
     * @param list<Signal> $signals
     */
    public function rescore(Order $order, array $signals, int $nowMillis): RiskAssessment
    {
        $previousLevel = $order->riskLevel;
        $assessment = $this->scorer->score($signals, $order->lifecycleState, $nowMillis);

        $order->riskLevel = $assessment->level;
        $order->riskScore = $assessment->score;
        $this->orders->save($order);
        $this->orders->appendRiskScore($order->orderId, $assessment);

        $this->fireRiskThresholdCrossing($order, $previousLevel, $assessment, $nowMillis);

        return $assessment;
    }

    /**
     * Fires `RTS_RISK` on an upward threshold crossing (CLAUDE.md §10.4).
     *
     * **Once per level per order**, not on every recalculation. Risk is
     * recomputed on every relevant event, so an order sitting at HIGH would
     * otherwise raise a case each time anything happened to it, and the
     * intervention queue would fill with duplicates until an operator stopped
     * reading it.
     *
     * Three properties this deliberately has:
     *
     *  - **The lifecycle state is not touched.** `RTS_RISK` is an overlay, not
     *    a stage (§5.3). An order can be at risk while `ORDER_CREATED`,
     *    `IN_TRANSIT` or `DELIVERY_FAILED`, and moving it to a "risk state"
     *    would erase where it actually is.
     *  - **A jump fires once.** An order going straight from NONE to CRITICAL
     *    crosses three thresholds; it raises one case at the level it reached,
     *    and the levels it passed through are recorded as crossed so a later
     *    dip and re-climb does not raise them again.
     *  - **Falling does not fire anything.** Only upward crossings raise cases.
     */
    private function fireRiskThresholdCrossing(
        Order $order,
        RiskLevel $previousLevel,
        RiskAssessment $assessment,
        int $nowMillis,
    ): void {
        $level = $assessment->level;

        if (!$level->isHigherThan($previousLevel) || !$level->warrantsIntervention()) {
            return;
        }
        if ($order->lifecycleState === LifecycleState::ORDER_CANCELLED) {
            // Nothing left to prevent, and no warning text to send.
            return;
        }
        if ($this->orders->hasFiredRiskTrigger($order->orderId, $level)) {
            return;
        }

        foreach (RiskLevel::cases() as $crossed) {
            if ($crossed->warrantsIntervention() && $crossed->rank() <= $level->rank()) {
                $this->orders->recordRiskTriggerFire($order->orderId, $crossed, $assessment->score, $nowMillis);
            }
        }

        $this->fireTrigger(
            AutomationTrigger::RTS_RISK,
            $order,
            $nowMillis,
            // The source event id makes the automation engine's idempotency key
            // agree with this rule rather than fight it: the same crossing
            // cannot run an automation twice.
            sprintf('risk_%s_%s', $order->orderId, $level->value),
        );
    }
}
