<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\LifecycleEngine;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\OrderEvent;
use Rts\Domain\Order\Transition;
use Rts\Domain\Order\TransitionDecision;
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
    ) {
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

        return $decision;
    }

    /**
     * Recomputes and stores the risk assessment.
     *
     * @param list<Signal> $signals
     */
    public function rescore(Order $order, array $signals, int $nowMillis): RiskAssessment
    {
        $assessment = $this->scorer->score($signals, $order->lifecycleState, $nowMillis);

        $order->riskLevel = $assessment->level;
        $order->riskScore = $assessment->score;
        $this->orders->save($order);
        $this->orders->appendRiskScore($order->orderId, $assessment);

        return $assessment;
    }
}
