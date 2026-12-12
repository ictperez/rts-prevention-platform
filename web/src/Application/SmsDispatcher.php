<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Order\PhoneNumber;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Domain\Messaging\SendResult;
use Rts\Domain\Messaging\SmsTransport;
use Rts\Domain\Repository\CustomerRepository;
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
 *  2. **Then check suppression.** A customer who has opted out is not messaged,
 *     and the check happens here - once, centrally, for every message
 *     including retries (§13.3.3). Suppression checked per caller is
 *     suppression that will be missing from one of them.
 *  3. **Then check the gate.** With SMS_ALLOW_SEND closed the message stays in
 *     the outbox as QUEUED and is logged. Nothing is lost and nothing is sent -
 *     which is exactly what development should look like.
 *  4. **Then hand to the transport**, which may still refuse it.
 *
 * Suppression is checked **before** the gate on purpose. Both stop the send, but
 * they are different facts: "we would not message this person" outlives any
 * configuration, while "sending is switched off" is a deployment state. If the
 * gate were checked first, opening it would silently turn suppressed messages
 * into sent ones.
 */
final class SmsDispatcher
{
    public function __construct(
        private readonly SmsTransport $transport,
        private readonly MessageRepository $messages,
        private readonly Gates $gates,
        private readonly ?CustomerRepository $customers = null,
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

        if ($this->isSuppressed($message->toE164, $customerId)) {
            $this->messages->updateStatus(
                $message->messageId,
                MessageStatus::CANCELLED,
                'recipient has opted out of messaging',
            );
            $this->messages->appendLog($message->messageId, 'SUPPRESSED', 'recipient has opted out');

            return new SendResult(
                SendOutcome::BLOCKED_BY_GATE,
                $message->messageId,
                'recipient has opted out of messaging',
            );
        }

        $blocked = $this->gates->blocksSending($message->toE164);
        if ($blocked !== null) {
            $this->messages->appendLog($message->messageId, 'BLOCKED_BY_GATE', $blocked);

            return new SendResult(SendOutcome::BLOCKED_BY_GATE, $message->messageId, $blocked);
        }

        $result = $this->transport->send($message);

        $status = match ($result->outcome) {
            SendOutcome::ACCEPTED => MessageStatus::SENT,
            // A duplicate is a success - it is the mechanism that stops a second
            // SMS reaching the customer after a lost acknowledgement - but it
            // establishes **no new fact about this message**. The first dispatch
            // already set the status, and delivery reports may have advanced it
            // since. Writing SENT here would reset a DELIVERED message to SENT,
            // and would claim a queued one had been sent.
            SendOutcome::DUPLICATE_IGNORED => null,
            // Accepted for later transport, not sent. The handset reports SENT
            // when it has actually handed the message to the network.
            SendOutcome::QUEUED_FOR_DEVICE => MessageStatus::QUEUED,
            SendOutcome::REJECTED_EXPIRED => MessageStatus::EXPIRED,
            SendOutcome::REJECTED_INVALID => MessageStatus::SEND_FAILED,
            SendOutcome::TRANSPORT_UNAVAILABLE => MessageStatus::QUEUED,
            SendOutcome::BLOCKED_BY_GATE => MessageStatus::QUEUED,
        };

        if ($status === null) {
            $this->messages->appendLog($message->messageId, 'DUPLICATE_IGNORED', $result->detail);

            return $result;
        }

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

    /**
     * Whether this recipient has withdrawn consent.
     *
     * Keyed on the **destination number first**, not the customer id. §9.4 says
     * an opt-out stops messages "to that number", and it is the number the
     * customer typed STOP from. A caller that passed no customer id - or the
     * wrong one - would otherwise route straight past a suppression the
     * platform has already recorded, which is the exact failure this check
     * exists to prevent.
     */
    private function isSuppressed(string $toE164, ?string $customerId): bool
    {
        if ($this->customers === null) {
            return false;
        }

        $normalized = PhoneNumber::normalize($toE164) ?? $toE164;
        if ($this->customers->findByPhone($normalized)?->suppressed === true) {
            return true;
        }

        return $customerId !== null && ($this->customers->find($customerId)?->suppressed === true);
    }

    public function transportName(): string
    {
        return $this->transport->describe();
    }
}
