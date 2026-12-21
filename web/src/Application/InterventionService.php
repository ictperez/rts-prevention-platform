<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Intervention\InterventionType;
use Rts\Domain\Intervention\RtsIntervention;
use Rts\Domain\Order\Order;
use Rts\Domain\Repository\InterventionRepository;
use Rts\Domain\Repository\OrderRepository;

/**
 * Opening and working intervention cases (CLAUDE.md §11).
 *
 * **Opening a case changes nothing about the order.** Not its lifecycle state,
 * not its address, not whether it ships. A `HOLD_DISPATCH` intervention is a
 * request for a person to stop a parcel, recorded and queued - the stopping
 * itself is a gated, approved, audited write that does not exist yet and will
 * not be reachable from here when it does.
 *
 * That is the whole shape of "classification is not authorization": the
 * customer's words become a case, and a person turns a case into an action.
 */
final class InterventionService
{
    /** How long an operator has before a case is overdue, by urgency. */
    private const DUE_MINUTES = [
        'CRITICAL' => 60,
        'HIGH' => 4 * 60,
        'MEDIUM' => 24 * 60,
    ];

    public function __construct(
        private readonly InterventionRepository $interventions,
        private readonly OrderRepository $orders,
    ) {
    }

    /**
     * Opens a case, unless this exact cause has already opened one.
     *
     * Returns the existing case on a duplicate rather than null: the caller
     * still needs something to link the conversation message to, and a
     * redelivered message should point at the case its first delivery raised.
     *
     * @param list<string> $triggerReasons
     */
    public function open(
        Order $order,
        InterventionType $type,
        array $triggerReasons,
        int $nowMillis,
        string $idempotencyKey = '',
        ?string $sourceRef = null,
        ?string $classificationIntent = null,
        string $correlationId = '',
        string $notes = '',
        bool $requiresHumanApproval = true,
    ): RtsIntervention {
        if ($idempotencyKey !== '' && $this->interventions->hasWithIdempotencyKey($idempotencyKey)) {
            foreach ($this->interventions->forOrder($order->orderId) as $existing) {
                if ($existing->idempotencyKey === $idempotencyKey) {
                    return $existing;
                }
            }
        }

        $intervention = new RtsIntervention(
            interventionId: 'itv_' . bin2hex(random_bytes(8)),
            orderId: $order->orderId,
            customerId: $order->customerId,
            type: $type,
            triggerReasons: $triggerReasons,
            riskLevelAtCreation: $order->riskLevel,
            riskScoreAtCreation: $order->riskScore,
            orderStateAtCreation: $order->lifecycleState,
            createdAtMillis: $nowMillis,
            dueAtMillis: $this->dueAt($order, $nowMillis),
            correlationId: $correlationId,
            idempotencyKey: $idempotencyKey,
            sourceRef: $sourceRef,
            classificationIntent: $classificationIntent,
            notes: $notes,
            // §11.2: HOLD_DISPATCH and CANCEL_ORDER mutate Pancake and are
            // therefore gated, human-approved and fully audited. Everything
            // else here still needs a person; nothing in this slice works a
            // case automatically.
            requiresHumanApproval: $requiresHumanApproval || $type->mutatesOrderBook(),
        );

        $this->interventions->save($intervention);

        return $intervention;
    }

    public function claim(string $interventionId, string $assignee, int $nowMillis): ?RtsIntervention
    {
        $intervention = $this->interventions->find($interventionId);
        if ($intervention === null) {
            return null;
        }

        $intervention->claim($assignee, $nowMillis);
        $this->interventions->save($intervention);

        return $intervention;
    }

    /**
     * Closes a case with its outcome.
     *
     * The outcome is recorded **separately from the order's fate** (§2.2). An
     * order that was at risk, was intervened on, and was then delivered may
     * have been delivered anyway; collapsing the two would turn every worked
     * case into a claimed save, and the platform would be measuring its own
     * optimism.
     */
    public function resolve(
        string $interventionId,
        string $actor,
        string $outcome,
        int $nowMillis,
    ): ?RtsIntervention {
        $intervention = $this->interventions->find($interventionId);
        if ($intervention === null) {
            return null;
        }

        $intervention->resolve($actor, $outcome, $nowMillis);

        $order = $this->orders->find($intervention->orderId);
        if ($order !== null && $order->lifecycleState->isTerminal()) {
            $intervention->orderTerminalState = $order->lifecycleState;
        }

        $this->interventions->save($intervention);

        return $intervention;
    }

    /**
     * Closes every open case of an order that has ended. Returns how many.
     * Nothing happens for an order that is still open.
     */
    public function closeForEndedOrder(Order $order, int $nowMillis): int
    {
        if (!$order->lifecycleState->isTerminal()) {
            return 0;
        }
        $closed = 0;
        foreach ($this->interventions->forOrder($order->orderId) as $case) {
            if ($case->isOpen()) {
                $case->closeBecauseOrderEnded($order->lifecycleState, $nowMillis);
                $this->interventions->save($case);
                ++$closed;
            }
        }

        return $closed;
    }

    /**
     * Closes the open cases of every order that has already ended: run by
     * `install`, for cases opened before this existed.
     */
    public function closeForEndedOrders(int $nowMillis): int
    {
        $closed = 0;
        $seen = [];
        foreach ($this->interventions->queue(5000) as $case) {
            if (isset($seen[$case->orderId])) {
                continue;
            }
            $seen[$case->orderId] = true;
            $order = $this->orders->find($case->orderId);
            if ($order !== null) {
                $closed += $this->closeForEndedOrder($order, $nowMillis);
            }
        }

        return $closed;
    }

    public function fail(string $interventionId, string $actor, string $reason, int $nowMillis): ?RtsIntervention
    {
        $intervention = $this->interventions->find($interventionId);
        if ($intervention === null) {
            return null;
        }

        $intervention->fail($actor, $reason, $nowMillis);
        $this->interventions->save($intervention);

        return $intervention;
    }

    /** @return list<RtsIntervention> */
    public function queue(int $limit = 100): array
    {
        return $this->interventions->queue($limit);
    }

    private function dueAt(Order $order, int $nowMillis): ?int
    {
        $minutes = self::DUE_MINUTES[$order->riskLevel->value] ?? null;

        return $minutes === null ? null : $nowMillis + ($minutes * 60_000);
    }
}
