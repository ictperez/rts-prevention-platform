<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Sms;

use Rts\Application\Clock;
use Rts\Application\Gateway\DeviceRouter;
use Rts\Domain\Gateway\DeviceCrypto;
use Rts\Domain\Gateway\Priority;
use Rts\Domain\Gateway\QueuedMessage;
use Rts\Domain\Gateway\QueueState;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Domain\Messaging\SendResult;
use Rts\Domain\Messaging\SmsTransport;
use Rts\Domain\Repository\GatewayQueueRepository;

/**
 * The transport that hands messages to an Android gateway device.
 *
 * ### Where this sits
 *
 * Downstream of {@see \Rts\Application\SmsDispatcher}, exactly like the fake.
 * It adds **no bypass**: suppression, consent and the `SMS_ALLOW_SEND` gate are
 * all decided above it, so with the gate closed nothing is ever enqueued and a
 * tampered device has nothing to send. This class cannot enqueue a message the
 * pipeline did not authorize, because it is only ever called with one.
 *
 * **The device never decides whether an RTS message should be sent.** By the
 * time a message reaches this class that decision is made, recorded in the
 * outbox, and audited. The gateway transports an already-authorized job.
 *
 * ### Why it only implements `send`
 *
 * {@see SmsTransport} is a pull-shaped port, and this transport is push-shaped:
 * the device uploads delivery reports and inbound SMS over HTTPS, and those
 * endpoints commit to the platform's own stores *inside the request*, before
 * the 200 that lets the device delete its local copy. That is the same
 * guarantee `pollX`/`acknowledge` provide - the platform has it durably before
 * the other side stops offering it - reached from the other direction. So there
 * is nothing left un-ingested for a poll to return, and both pollers correctly
 * return nothing.
 */
final class GatewayQueueTransport implements SmsTransport
{
    public function __construct(
        private readonly GatewayQueueRepository $queue,
        private readonly DeviceRouter $router,
        private readonly Clock $clock,
        /** The brand this send path serves - the primary routing key (§12.2). */
        private readonly string $businessId,
        private readonly int $leaseSeconds = 300,
    ) {
    }

    public function send(OutboundMessage $message): SendResult
    {
        // The clock, not the message's own created_at: expiry is a fact about
        // when the queue is asked, not about when the caller built the record.
        $now = $this->clock->now();

        // Already queued: the platform-side half of exactly-once. The device's
        // dedup ledger stops a duplicate that reached the handset; this stops
        // one ever being offered.
        $existing = $this->queue->findByOutboxId($message->messageId);
        if ($existing !== null) {
            return new SendResult(
                SendOutcome::DUPLICATE_IGNORED,
                $message->messageId,
                'already queued for ' . $existing->deviceId . ' - re-acknowledged, NOT re-queued',
            );
        }

        if ($message->toE164 === '' || !str_starts_with($message->toE164, '+')) {
            return new SendResult(
                SendOutcome::REJECTED_INVALID,
                $message->messageId,
                'destination is not in E.164 form',
            );
        }

        if ($message->body === '') {
            return new SendResult(SendOutcome::REJECTED_INVALID, $message->messageId, 'empty body');
        }

        if ($message->isExpired($now)) {
            return new SendResult(
                SendOutcome::REJECTED_EXPIRED,
                $message->messageId,
                'past its expiry before it could be queued',
            );
        }

        $device = $this->router->select($this->businessId, $now);
        if ($device === null) {
            // No active device for this brand. The message stays QUEUED in the
            // outbox and is retried; it is never sent from another brand's SIM.
            return new SendResult(
                SendOutcome::TRANSPORT_UNAVAILABLE,
                $message->messageId,
                'no ACTIVE gateway device for business ' . $this->businessId,
            );
        }

        $queued = new QueuedMessage(
            // Opaque and cloud-issued. `Ids.isCloudMessageId` on the device
            // requires the msg_ prefix; the rest carries no meaning, which is
            // the point - the platform's own outbox id embeds the order id.
            gatewayMessageId: 'msg_' . DeviceCrypto::randomToken(12),
            outboxMessageId: $message->messageId,
            deviceId: $device->deviceId,
            // PayloadGuard rejects a message with a blank correlation id, so
            // one is minted when the caller supplied none.
            correlationId: $message->correlationId !== ''
                ? $message->correlationId
                : 'cor_' . DeviceCrypto::randomToken(9),
            toE164: $message->toE164,
            body: $message->body,
            segmentsExpected: $message->segmentCount(),
            priority: Priority::NORMAL,
            requestDeliveryReport: $message->requestDeliveryReport,
            state: QueueState::QUEUED,
            createdAtMillis: $message->createdAtMillis,
            expiresAtMillis: $message->expiresAtMillis,
            updatedAtMillis: $now,
        );

        if (!$this->queue->enqueue($queued)) {
            // Lost a race with a concurrent dispatch of the same message.
            return new SendResult(
                SendOutcome::DUPLICATE_IGNORED,
                $message->messageId,
                'already queued - re-acknowledged, NOT re-queued',
            );
        }

        return new SendResult(
            SendOutcome::QUEUED_FOR_DEVICE,
            $message->messageId,
            'queued for ' . $device->deviceId . ' as ' . $queued->gatewayMessageId,
        );
    }

    /** Nothing to poll: the device pushes, and the endpoint commits. */
    public function pollDeliveryEvents(int $limit = 100): array
    {
        return [];
    }

    /** Nothing to poll: the device pushes, and the endpoint commits. */
    public function pollInbound(int $limit = 100): array
    {
        return [];
    }

    /** Nothing to acknowledge: nothing was ever offered by a poll. */
    public function acknowledge(array $deliveryMessageIds, array $inboundDeviceMessageIds): void
    {
    }

    public function describe(): string
    {
        return 'ANDROID GATEWAY QUEUE (business ' . $this->businessId . '; a device must lease and send)';
    }

    public function leaseSeconds(): int
    {
        return $this->leaseSeconds;
    }
}
