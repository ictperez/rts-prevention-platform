<?php

declare(strict_types=1);

namespace Rts\Domain\Conversation;

/**
 * A thread with one customer, optionally scoped to one order (DATA_MODEL.md §4.14).
 *
 * **Inbound and outbound channel are separate fields.** The feasibility
 * research found that a registered Philippine alphanumeric sender ID is
 * one-way, so the number a customer replies to may not be the number that
 * messaged them. One `channel_id` would make that state unrepresentable, and
 * the platform would then have no way to say what actually happened.
 */
final class Conversation
{
    public function __construct(
        public readonly string $conversationId,
        public readonly string $customerId,
        public ?string $orderId = null,
        public ConversationState $state = ConversationState::OPEN,
        public ?string $assignee = null,
        public ?int $lastInboundAtMillis = null,
        public ?int $lastOutboundAtMillis = null,
        public ?string $awaitingReplyContext = null,
        public ?int $awaitingSinceMillis = null,
        public ?string $interventionId = null,
        public string $summary = '',
        public readonly int $createdAtMillis = 0,
        public int $updatedAtMillis = 0,
        public ?string $inboundChannelId = null,
        public ?string $outboundChannelId = null,
    ) {
    }

    public function recordInbound(int $atMillis): void
    {
        $this->lastInboundAtMillis = $atMillis;
        $this->updatedAtMillis = $atMillis;
        // A customer who has just said something is waiting on a person, not
        // the other way round. Anything else lets a thread sit in
        // PENDING_CUSTOMER while the customer waits. A thread marked done
        // opens again too: a new question after "Mark done" must reach a
        // person (owner, 2026-12-15: questions "automatically go to needs
        // reply").
        $this->state = ConversationState::PENDING_STAFF;
    }

    /**
     * "Ok", "noted", "salamat po" to an automatic text: recorded, and nobody
     * needs to answer it (owner, 2026-12-15). An earlier message still
     * waiting for a person keeps the thread in Needs reply.
     */
    public function recordAcknowledgement(int $atMillis): void
    {
        $earlierUnanswered = $this->lastInboundAtMillis !== null && $this->state->needsAttention();
        $this->lastInboundAtMillis = $atMillis;
        $this->updatedAtMillis = $atMillis;
        if (!$earlierUnanswered) {
            $this->state = ConversationState::RESOLVED;
        }
    }

    public function recordOutbound(int $atMillis, ?string $expectedReplyContext = null): void
    {
        $this->lastOutboundAtMillis = $atMillis;
        $this->updatedAtMillis = $atMillis;
        $this->awaitingReplyContext = $expectedReplyContext;
        $this->awaitingSinceMillis = $expectedReplyContext === null ? null : $atMillis;
    }

    public function resolve(string $by, int $atMillis, string $summary = ''): void
    {
        $this->state = ConversationState::RESOLVED;
        $this->assignee = $by;
        $this->updatedAtMillis = $atMillis;
        if ($summary !== '') {
            $this->summary = $summary;
        }
    }

    public function linkIntervention(string $interventionId): void
    {
        $this->interventionId = $interventionId;
    }
}
