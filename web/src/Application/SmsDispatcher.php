<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Domain\Messaging\SendResult;
use Rts\Domain\Messaging\SmsTransport;
use Rts\Domain\Repository\MessageRepository;

/**
 * The single send path.
 *
 * Every outbound message in the platform goes through here, and the checks live
 * here rather than in each caller for one reason: a control that is
 * re-implemented per automation is a control that will be missing from one of
 * them. Suppression, consent and frequency caps will join the gate check in
 * this method as they are built - never below it, in a transport.
 *
 * The order of operations matters:
 *
 *  1. **Persist first.** The message is recorded before anything is attempted,
 *     so a crash mid-send leaves evidence rather than a silent gap.
 *  2. **Then check the gate.** With SMS_ALLOW_SEND closed the message stays in
 *     the outbox as QUEUED and is logged. Nothing is lost and nothing is sent -
 *     which is exactly what development should look like.
 *  3. **Then hand to the transport**, which may still refuse it.
 */
final class SmsDispatcher
{
    public function __construct(
        private readonly SmsTransport $transport,
        private readonly MessageRepository $messages,
        private readonly Gates $gates,
    ) {
    }

    /**
     * @param array{templateId?:string,templateVersion?:int,expectedReplyContext?:string} $provenance
     */
    public function dispatch(
        OutboundMessage $message,
        ?string $orderId,
        ?string $customerId,
        array $provenance = [],
    ): SendResult {
        $this->messages->recordOutbound($message, $orderId, $customerId, MessageStatus::QUEUED, $provenance);

        $blocked = $this->gates->blocksSending();
        if ($blocked !== null) {
            $this->messages->appendLog($message->messageId, 'BLOCKED_BY_GATE', $blocked);

            return new SendResult(SendOutcome::BLOCKED_BY_GATE, $message->messageId, $blocked);
        }

        $result = $this->transport->send($message);

        $status = match ($result->outcome) {
            SendOutcome::ACCEPTED => MessageStatus::SENT,
            // A duplicate is a success: it is the mechanism that stops a second
            // SMS reaching the customer after a lost acknowledgement.
            SendOutcome::DUPLICATE_IGNORED => MessageStatus::SENT,
            SendOutcome::REJECTED_EXPIRED => MessageStatus::EXPIRED,
            SendOutcome::REJECTED_INVALID => MessageStatus::SEND_FAILED,
            SendOutcome::TRANSPORT_UNAVAILABLE => MessageStatus::QUEUED,
            SendOutcome::BLOCKED_BY_GATE => MessageStatus::QUEUED,
        };

        $this->messages->updateStatus($message->messageId, $status, $result->detail);

        return $result;
    }

    /**
     * Drains delivery events and inbound messages, then acknowledges.
     *
     * Acknowledgement happens **after** the repository has committed, never
     * before: an inbound reply is the richest RTS signal the platform gets, and
     * losing one between two systems that each believe the other has it is not
     * a recoverable mistake.
     *
     * @return array{delivery:int,inbound:int}
     */
    public function drain(int $limit = 100): array
    {
        $deliveryEvents = $this->transport->pollDeliveryEvents($limit);
        $inbound = $this->transport->pollInbound($limit);

        $deliveryIds = [];
        foreach ($deliveryEvents as $event) {
            $this->messages->updateStatus($event->messageId, $event->status, $event->failureReason ?? '');
            $deliveryIds[] = $event->messageId;
        }

        $inboundIds = [];
        foreach ($inbound as $message) {
            $this->messages->recordInbound($message);
            $inboundIds[] = $message->deviceMessageId;
        }

        $this->transport->acknowledge($deliveryIds, $inboundIds);

        return ['delivery' => count($deliveryIds), 'inbound' => count($inboundIds)];
    }

    public function transportName(): string
    {
        return $this->transport->describe();
    }
}
