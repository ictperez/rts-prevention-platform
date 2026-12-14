<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Gateway\AckResult;
use Rts\Domain\Gateway\QueuedMessage;
use Rts\Domain\Gateway\ReportedStatus;

/**
 * The outbound queue, delivery reports and inbound receipts the gateway uses.
 *
 * Separate from {@see GatewayRepository} because the two answer different
 * questions - one is device identity and credentials, this one is traffic - and
 * because a component that needs to move messages has no business being handed
 * the methods that redeem enrolment codes.
 *
 * `lease`, `acknowledge` and `recordStatus` are single calls rather than
 * read-then-write pairs for the same reason `redeemCode` is: two devices
 * polling at once, or one retrying an acknowledgement, is exactly what these
 * have to survive.
 */
interface GatewayQueueRepository
{
    // --- outbound queue ---

    /**
     * Enqueues a message for a device.
     *
     * Returns false when this `outboxMessageId` is already queued. That is the
     * platform-side half of exactly-once: the device's dedup ledger stops a
     * duplicate that got as far as the handset, and this stops one ever being
     * offered twice in the first place.
     */
    public function enqueue(QueuedMessage $message): bool;

    public function findByGatewayId(string $gatewayMessageId): ?QueuedMessage;

    public function findByOutboxId(string $outboxMessageId): ?QueuedMessage;

    /**
     * Leases up to `$max` available messages to one device, atomically.
     *
     * Available means: assigned to this device, not past `expires_at`, and
     * either queued or holding a lease that has lapsed. Ordered by priority
     * then age, so the oldest urgent message goes first.
     *
     * With `$onlyTo` (test mode), only messages to those numbers are offered;
     * the rest stay queued, untouched, until they expire.
     *
     * @param list<string>|null $onlyTo E.164 numbers, or null for any recipient
     * @return list<QueuedMessage> with `leaseExpiresAtMillis` already set
     */
    public function lease(string $deviceId, int $max, int $nowMillis, int $leaseSeconds, ?array $onlyTo = null): array;

    /**
     * Applies one acknowledgement.
     *
     * Returns the row as it now stands, or null when the id is unknown. The
     * caller checks device ownership; this is the write.
     */
    public function acknowledge(
        string $gatewayMessageId,
        AckResult $result,
        int $nowMillis,
    ): ?QueuedMessage;

    /** Returns a lapsed lease to the queue so it can be offered again. */
    public function releaseLease(string $gatewayMessageId, int $nowMillis): void;

    /**
     * Marks everything past its expiry, once, and reports what changed.
     *
     * @return list<QueuedMessage> newly expired, so their outbox rows can follow
     */
    public function expireStale(int $nowMillis, int $limit = 200): array;

    /**
     * How many messages this device could still be handed right now.
     *
     * @param list<string>|null $onlyTo as for {@see lease()}
     */
    public function availableCount(string $deviceId, int $nowMillis, ?array $onlyTo = null): int;

    /** Outstanding work per device: the only input the router needs. */
    public function outstandingCountsByDevice(int $nowMillis): array;

    /** @return list<QueuedMessage> newest first, for the operator console */
    public function recent(int $limit = 50): array;

    // --- delivery status reports ---

    /**
     * Records one report, once.
     *
     * Returns false when `(gatewayMessageId, status)` has already been
     * recorded. Contract §9: the same status may arrive more than once and must
     * be **applied** once - so the duplicate is a success with no second
     * business effect, not an error.
     *
     * @param array{occurredAt:int,reportedAt:int,segmentsSent:?int,segmentsDelivered:?int,platformResultCode:?int,reason:?string,attempt:int,correlationId:string} $detail
     */
    public function recordStatus(
        string $gatewayMessageId,
        ReportedStatus $status,
        string $deviceId,
        array $detail,
    ): bool;

    /** Marks the queue row's latest applied status, and its state with it. */
    public function applyStatus(string $gatewayMessageId, ReportedStatus $status, int $nowMillis): void;

    /** @return list<array<string,mixed>> every report for one message, oldest first */
    public function statusHistory(string $gatewayMessageId): array;

    // --- inbound receipts ---

    /**
     * Claims a device message id for one device.
     *
     * The return says which of the three §8 buckets the upload falls in:
     * `ACCEPTED` first time, `DUPLICATE` on a repeat from the same device, and
     * `WRONG_DEVICE` when another device already uploaded that id - which is
     * not a duplicate but a collision, and must not be answered as if the
     * message were already safely stored.
     *
     * @param array<string,mixed> $detail
     * @return array{outcome:string,inboundMessageId:string}
     */
    public function claimInbound(
        string $deviceMessageId,
        string $deviceId,
        string $inboundMessageId,
        array $detail,
    ): array;

    public function findInboundReceipt(string $deviceMessageId): ?array;
}
