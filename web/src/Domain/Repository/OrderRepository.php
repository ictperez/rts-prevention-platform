<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Order\Order;
use Rts\Domain\Order\OrderEvent;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Risk\RiskAssessment;

/**
 * Orders, behind an interface.
 *
 * The repository layer is mandatory (DATA_MODEL.md §16.3.9): no business logic
 * may reach the storage engine directly. That rule is what makes the store
 * replaceable - SQLite locally, MySQL on shared hosting, something else later -
 * without touching a single caller.
 */
interface OrderRepository
{
    public function save(Order $order): void;

    public function find(string $orderId): ?Order;

    /** @return list<Order> */
    public function all(int $limit = 200): array;

    /** @return list<Order> */
    public function atOrAboveRisk(RiskLevel $level, int $limit = 200): array;

    public function appendEvent(OrderEvent $event): void;

    /** @return list<OrderEvent> newest first */
    public function events(string $orderId, int $limit = 100): array;

    /** @return list<string> source event ids already applied to this order */
    public function appliedEventIds(string $orderId): array;

    /**
     * Failed delivery attempts, counted from the order's own timeline.
     *
     * Counted rather than stored: a counter can drift from the events that
     * produced it, and the timeline is what an operator will be shown when they
     * ask why an order is scored the way it is.
     *
     * @return array{count:int,lastAtMillis:int|null}
     */
    public function deliveryFailureHistory(string $orderId): array;

    /**
     * Scores are appended, never updated in place (§10.5.3), so the score an
     * operator acted on months ago remains reconstructable.
     */
    public function appendRiskScore(string $orderId, RiskAssessment $assessment): void;

    public function latestRiskAssessment(string $orderId): ?RiskAssessment;

    /** @return array<string,int> lifecycle state => count */
    public function countsByState(): array;

    /** @return array<string,int> risk level => count */
    public function countsByRiskLevel(): array;
}
