<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Change\ChangeField;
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

    /**
     * The Orders screen's search: filters, sort and one page.
     *
     * @return array{orders:list<Order>,total:int,storeNames:array<string,string>,customers:array<string,array{name:string,phone:string}>,tabCounts:array<string,int>}
     */
    public function search(\Rts\Domain\Order\OrderQuery $query): array;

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

    /**
     * Whether `RTS_RISK` has already fired for this order at this level.
     *
     * The "once per level per order" rule (CLAUDE.md §10.4) lives here rather
     * than in a comparison against the previous level, because the previous
     * level is not enough: an order that falls from HIGH to LOW and climbs back
     * has crossed upward again, and firing a second time would put a duplicate
     * case in a queue that is only useful while an operator trusts it.
     */
    /**
     * Writes what Pancake now says about an order's delivery details, money
     * and customer: the second narrow door, beside applyApprovedFieldChange().
     *
     * Only the Pancake sync calls it. Pancake is the source of truth for
     * order data (§4.3), so an address, amount or customer changed there is
     * taken as is; the sync records which fields changed as a PANCAKE_UPDATED
     * event. Before 2026-12-15 the sync used save(), which leaves these
     * columns alone, so a change made in Pancake after an order was first
     * read never reached the platform.
     */
    public function refreshFromPancake(Order $order): void;

    /**
     * Writes one approved field change onto the platform's copy.
     *
     * Deliberately **not** part of `save()`. That method's upsert leaves the
     * address columns alone on purpose - it is what stops an ordinary save
     * anywhere in the platform from quietly moving a parcel - and this is the
     * one narrow door that may change them. It exists so that the only code
     * able to alter an address is code that has already written an audit row.
     *
     * @return bool whether a row was changed
     */
    public function applyApprovedFieldChange(string $orderId, ChangeField $field, string $value): bool;

    /**
     * This customer's orders, newest first.
     *
     * Used to identify which order an inbound reply is about (INBOUND_SMS.md
     * §6.4). Returns all of them, not the "active" ones, because deciding what
     * counts as active is the caller's judgement and not the store's.
     *
     * @return list<Order>
     */
    public function forCustomer(string $customerId, int $limit = 50): array;

    public function hasFiredRiskTrigger(string $orderId, RiskLevel $level): bool;

    /** Records that this level has been crossed upward. Idempotent. */
    public function recordRiskTriggerFire(string $orderId, RiskLevel $level, float $score, int $atMillis): void;

    /** @return list<RiskLevel> levels already fired for this order */
    public function firedRiskTriggers(string $orderId): array;
}
