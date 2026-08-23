<?php

declare(strict_types=1);

namespace Rts\Domain\Messaging;

/**
 * The port every SMS transport implements.
 *
 * This is the seam that makes the Android phone optional. The RTS application
 * talks only to this interface; whether the far end is a fake in a test, an
 * owner-operated Android gateway on a SMART SIM, or something not yet chosen,
 * nothing above this line changes.
 *
 * Four capabilities, and no more:
 *
 *  - **send** a message the platform has already decided to send;
 *  - report **delivery/status events** for messages it accepted;
 *  - surface **inbound** messages from customers;
 *  - **acknowledge** what the platform has durably taken, so the transport can
 *    stop offering it.
 *
 * ### What a transport is not allowed to be
 *
 * A transport never decides *whether* to send. Consent, suppression, quiet
 * hours, frequency caps and the gate flags are checked in the send pipeline
 * above it (CLAUDE.md §13.3.3), so a transport that is compromised, buggy or
 * replaced cannot bypass a single one of them.
 *
 * A transport is also never given order or customer context. It gets a
 * destination and a body. That boundary is enforced on the device side too, and
 * keeping both ends honest is what makes it real rather than a convention.
 *
 * ### Delivery semantics
 *
 * At-least-once delivery, exactly-once effect. Implementations must treat a
 * repeated `messageId` as DUPLICATE_IGNORED rather than sending twice: a lost
 * acknowledgement is routine, and a customer receiving the same message twice
 * is the failure this rule exists to prevent.
 */
interface SmsTransport
{
    /**
     * Hands one message to the transport.
     *
     * Must be idempotent on `messageId`. Must never throw for an ordinary
     * failure - an unreachable transport is a SendResult, not an exception,
     * because the caller has to record it either way.
     */
    public function send(OutboundMessage $message): SendResult;

    /**
     * Status changes not yet acknowledged, oldest first.
     *
     * @return list<DeliveryEvent>
     */
    public function pollDeliveryEvents(int $limit = 100): array;

    /**
     * Customer replies not yet acknowledged, oldest first.
     *
     * @return list<InboundMessage>
     */
    public function pollInbound(int $limit = 100): array;

    /**
     * Confirms the platform has durably stored these events and messages.
     *
     * Until this is called the transport must keep offering them: acknowledging
     * before the platform has committed is how an inbound message - the richest
     * RTS signal there is - gets lost between two systems that each believe the
     * other has it.
     *
     * @param list<string> $deliveryMessageIds
     * @param list<string> $inboundDeviceMessageIds
     */
    public function acknowledge(array $deliveryMessageIds, array $inboundDeviceMessageIds): void;

    /** A short, operator-readable name for the diagnostics screen. */
    public function describe(): string;
}
