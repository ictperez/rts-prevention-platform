<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * One authorized SMS waiting for, or held by, a gateway device.
 *
 * ### Two identities, deliberately
 *
 * `gatewayMessageId` is what crosses the wire and is the device's dedup key
 * (contract §11.4). `outboxMessageId` is the platform's own
 * `sms_outbox.message_id`, which is **never** sent to the device, because the
 * platform mints it as `msg_<template category>_<order id>` - it carries an
 * order identity and a template category, and contract rule 1 says the device
 * never receives order data. Minting a separate opaque id costs one column and
 * keeps that rule true; reusing the platform id would break it in the very
 * first field of the very first message.
 *
 * The mapping is one-to-one and stored, so a status report still lands on the
 * right outbox row: identity is preserved, it is simply not disclosed.
 *
 * ### What is not here
 *
 * No order id, no customer id, no name, no address, no value, no template id,
 * no risk score. A destination and a rendered body, which is the whole of what
 * a transport needs (`PayloadGuard`, contract §6.1).
 */
final class QueuedMessage
{
    public function __construct(
        public readonly string $gatewayMessageId,
        public readonly string $outboxMessageId,
        public readonly string $deviceId,
        public readonly string $correlationId,
        public readonly string $toE164,
        public readonly string $body,
        public readonly int $segmentsExpected,
        public readonly Priority $priority,
        public readonly bool $requestDeliveryReport,
        public QueueState $state,
        public readonly int $createdAtMillis,
        public readonly int $expiresAtMillis,
        public ?int $leaseExpiresAtMillis = null,
        public int $leaseCount = 0,
        public ?AckResult $ackResult = null,
        public ?int $ackedAtMillis = null,
        public ?ReportedStatus $lastStatus = null,
        public int $updatedAtMillis = 0,
    ) {
    }

    public function isExpired(int $nowMillis): bool
    {
        return $nowMillis >= $this->expiresAtMillis;
    }

    /**
     * Whether a lease may hand this row out now.
     *
     * A lapsed lease is leasable again with no write of any kind: recovery from
     * a dead handset is the absence of a renewal, not a job that has to run.
     */
    public function isAvailableAt(int $nowMillis): bool
    {
        if (!$this->state->isLeasable() || $this->isExpired($nowMillis)) {
            return false;
        }

        return $this->state === QueueState::QUEUED
            || ($this->leaseExpiresAtMillis !== null && $this->leaseExpiresAtMillis <= $nowMillis);
    }

    /**
     * The message exactly as `JsonCodec.toOutboundMessage` reads it.
     *
     * Field names, types and timestamp format are all taken from that function
     * rather than from prose: a key it does not read is invisible, and a
     * timestamp that is not ISO-8601 with an offset silently becomes 0, which
     * for `expires_at` means "already expired".
     *
     * @return array<string,mixed>
     */
    public function toWire(): array
    {
        return [
            'message_id' => $this->gatewayMessageId,
            'correlation_id' => $this->correlationId,
            'to' => $this->toE164,
            'body' => $this->body,
            'segments_expected' => $this->segmentsExpected,
            'priority' => $this->priority->value,
            'created_at' => Iso8601::format($this->createdAtMillis),
            'expires_at' => Iso8601::format($this->expiresAtMillis),
            'lease_expires_at' => Iso8601::format($this->leaseExpiresAtMillis ?? $this->expiresAtMillis),
            'request_delivery_report' => $this->requestDeliveryReport,
            // Single-SIM MVP: there is no second subscription to hint at, and
            // dual-SIM behaviour is unverified (V13). Explicitly null rather
            // than absent, so "we know of none" is distinguishable from an
            // older server that never sent the key.
            'subscription_hint' => null,
        ];
    }
}
