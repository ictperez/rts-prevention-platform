<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Sms;

use Rts\Domain\Messaging\DeliveryEvent;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Domain\Messaging\SendResult;
use Rts\Domain\Messaging\SmsTransport;

/**
 * The development and test transport.
 *
 * Nothing leaves the process. Messages are recorded in memory so a test can
 * assert exactly what would have been sent, and a developer can build the whole
 * RTS application - awareness, verification, coordination, intervention -
 * without a phone, a SIM, or a single real SMS.
 *
 * It is a **fake, not a mock**: it implements the real semantics, including the
 * ones that are easy to get wrong and expensive to discover late.
 *
 *  - A repeated `messageId` is DUPLICATE_IGNORED, never a second send. That is
 *    the invariant the entire device-side dedup ledger exists to protect, and
 *    it deserves to be exercised on every test run rather than only on hardware.
 *  - An expired message is refused. A stale operational message is worse than
 *    none: "your parcel arrives today" sent tomorrow costs trust.
 *  - Delivery events and inbound messages must be acknowledged before they stop
 *    being offered, so the loss window is testable.
 *
 * The simulation helpers - simulateDelivery, simulateInbound - are what let a
 * test drive the customer's side of a conversation. They are the developer's
 * hands, not the transport's behaviour.
 */
final class FakeSmsTransport implements SmsTransport
{
    /** @var array<string,OutboundMessage> */
    private array $accepted = [];

    /** @var list<array{message:OutboundMessage,atMillis:int}> */
    private array $sentLog = [];

    /** @var array<string,DeliveryEvent> */
    private array $pendingDelivery = [];

    /** @var array<string,InboundMessage> */
    private array $pendingInbound = [];

    /** @var list<SendResult> */
    private array $refusals = [];

    private bool $available = true;

    public function __construct(private int $nowMillis = 0)
    {
    }

    public function setNow(int $millis): void
    {
        $this->nowMillis = $millis;
    }

    /** Simulates the gateway being offline, so recovery paths can be tested. */
    public function setAvailable(bool $available): void
    {
        $this->available = $available;
    }

    public function send(OutboundMessage $message): SendResult
    {
        if (isset($this->accepted[$message->messageId])) {
            // THE critical behaviour: the customer must receive exactly one
            // message however many times this is called.
            return $this->record(new SendResult(
                SendOutcome::DUPLICATE_IGNORED,
                $message->messageId,
                'already accepted - re-acknowledged, NOT re-sent',
            ));
        }

        if ($message->toE164 === '' || !str_starts_with($message->toE164, '+')) {
            return $this->record(new SendResult(
                SendOutcome::REJECTED_INVALID,
                $message->messageId,
                'destination is not in E.164 form',
            ));
        }

        if ($message->body === '') {
            return $this->record(new SendResult(
                SendOutcome::REJECTED_INVALID,
                $message->messageId,
                'empty body',
            ));
        }

        if ($message->isExpired($this->nowMillis)) {
            return $this->record(new SendResult(
                SendOutcome::REJECTED_EXPIRED,
                $message->messageId,
                'past its expiry on arrival - a stale operational message is worse than none',
            ));
        }

        if (!$this->available) {
            return $this->record(new SendResult(
                SendOutcome::TRANSPORT_UNAVAILABLE,
                $message->messageId,
                'transport offline - the message stays queued for retry',
            ));
        }

        $this->accepted[$message->messageId] = $message;
        $this->sentLog[] = ['message' => $message, 'atMillis' => $this->nowMillis];
        $this->pendingDelivery[$message->messageId] = new DeliveryEvent(
            $message->messageId,
            MessageStatus::SENT,
            $this->nowMillis,
            segmentsSent: $message->segmentCount(),
        );

        return new SendResult(SendOutcome::ACCEPTED, $message->messageId);
    }

    public function pollDeliveryEvents(int $limit = 100): array
    {
        return array_slice(array_values($this->pendingDelivery), 0, $limit);
    }

    public function pollInbound(int $limit = 100): array
    {
        return array_slice(array_values($this->pendingInbound), 0, $limit);
    }

    public function acknowledge(array $deliveryMessageIds, array $inboundDeviceMessageIds): void
    {
        foreach ($deliveryMessageIds as $id) {
            unset($this->pendingDelivery[$id]);
        }
        foreach ($inboundDeviceMessageIds as $id) {
            unset($this->pendingInbound[$id]);
        }
    }

    public function describe(): string
    {
        return 'FAKE (in-memory; nothing leaves this process)';
    }

    // ---- the developer's hands, not the transport's behaviour ----

    /** Moves an accepted message to a later status, as a carrier would. */
    public function simulateDelivery(string $messageId, MessageStatus $status, ?string $failureReason = null): void
    {
        if (!isset($this->accepted[$messageId])) {
            return;
        }
        $this->pendingDelivery[$messageId] = new DeliveryEvent(
            $messageId,
            $status,
            $this->nowMillis,
            $failureReason,
            $this->accepted[$messageId]->segmentCount(),
        );
    }

    /** A customer replies. */
    public function simulateInbound(string $fromE164, string $body, string $deviceMessageId = ''): InboundMessage
    {
        $id = $deviceMessageId !== '' ? $deviceMessageId : 'dmsg_' . bin2hex(random_bytes(6));
        $message = new InboundMessage($id, $fromE164, $body, $this->nowMillis);
        $this->pendingInbound[$id] = $message;

        return $message;
    }

    /** @return list<OutboundMessage> everything actually transmitted, in order */
    public function sentMessages(): array
    {
        return array_map(static fn (array $row): OutboundMessage => $row['message'], $this->sentLog);
    }

    public function sentCountTo(string $toE164): int
    {
        return count(array_filter($this->sentMessages(), static fn ($m): bool => $m->toE164 === $toE164));
    }

    /** @return list<SendResult> everything refused, for assertions about what did NOT happen */
    public function refusals(): array
    {
        return $this->refusals;
    }

    private function record(SendResult $result): SendResult
    {
        $this->refusals[] = $result;

        return $result;
    }
}
