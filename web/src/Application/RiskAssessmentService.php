<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\Order;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\MessageRepository;
use Rts\Domain\Repository\OrderRepository;
use Rts\Domain\Risk\OrderFacts;
use Rts\Domain\Risk\RiskAssessment;
use Rts\Domain\Risk\Signal;
use Rts\Domain\Risk\SignalDeriver;

/**
 * Gathers an order's facts, derives its signals, and scores it.
 *
 * The split matters: **this** class touches repositories, and the rules it
 * calls touch nothing. That is what keeps every risk rule testable by table
 * rather than by standing up a database, and what keeps a rule from quietly
 * growing a dependency on data nobody expected it to read.
 *
 * Callers no longer hand-write signals. They name an order.
 */
final class RiskAssessmentService
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly CustomerRepository $customers,
        private readonly MessageRepository $messages,
        private readonly OrderService $orderService,
        private readonly SignalDeriver $deriver = new SignalDeriver(),
    ) {
    }

    /**
     * Derives the signals an order's own data supports.
     *
     * @return list<Signal>
     */
    public function deriveSignals(Order $order, int $nowMillis): array
    {
        return $this->deriver->derive($this->gather($order, $nowMillis));
    }

    /** Derives, scores, and stores - the whole path from stored data to a level. */
    public function assess(Order $order, int $nowMillis): RiskAssessment
    {
        return $this->orderService->rescore($order, $this->deriveSignals($order, $nowMillis), $nowMillis);
    }

    /**
     * Re-assesses the whole book.
     *
     * Risk is recalculated on every relevant event (§10.5.2); this is the
     * backstop for the signals that change with time alone - decay, and an
     * order ageing without confirmation - not a replacement for event-driven
     * scoring.
     *
     * @return array{assessed:int,atRisk:int}
     */
    public function assessAll(int $nowMillis, int $limit = 500): array
    {
        $assessed = 0;
        $atRisk = 0;

        foreach ($this->orders->all($limit) as $order) {
            $assessment = $this->assess($order, $nowMillis);
            $assessed++;
            if ($assessment->level->warrantsIntervention()) {
                $atRisk++;
            }
        }

        return ['assessed' => $assessed, 'atRisk' => $atRisk];
    }

    private function gather(Order $order, int $nowMillis): OrderFacts
    {
        $customer = $this->customers->find($order->customerId);
        $failures = $this->orders->deliveryFailureHistory($order->orderId);
        $receipts = $this->messages->deliveryOutcomesForOrder($order->orderId);

        return new OrderFacts(
            lifecycleState: $order->lifecycleState,
            addressComplete: $order->hasCompleteAddress(),
            missingAddressParts: $order->missingAddressParts(),
            // A missing customer record is treated as an unusable number rather
            // than as a valid one. Failing closed here costs an operator a
            // glance; failing open sends a message into the void.
            phoneWellFormed: $customer?->hasWellFormedPhone() ?? false,
            deliveryReceiptFailed: $receipts['failed'],
            deliveryReceiptConfirmed: $receipts['confirmed'],
            failedDeliveryAttempts: $failures['count'],
            createdAtMillis: $order->createdAtMillis,
            nowMillis: $nowMillis,
            lastDeliveryFailureAtMillis: $failures['lastAtMillis'],
            deliveryConfirmedAtMillis: $receipts['confirmedAtMillis'],
        );
    }
}
