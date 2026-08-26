<?php

declare(strict_types=1);

namespace Rts\Domain\Conversation;

use Rts\Domain\Inbound\Classification;

/**
 * One message in a thread, with everything needed to explain it (DATA_MODEL.md §4.15).
 *
 * For an inbound message that means the classification **and** what was done
 * about it - or refused, and why. §9 of `INBOUND_SMS.md` is explicit that
 * recording refusals matters as much as recording actions: "we classified this
 * as a cancellation and did *not* cancel, because the order was already in
 * transit" is what an operator or an auditor actually needs to read.
 */
final readonly class ConversationMessage
{
    /** @param list<string> $refusals */
    public function __construct(
        public string $convMessageId,
        public string $conversationId,
        public MessageDirection $direction,
        public string $sourceRef,
        public string $body,
        public int $createdAtMillis,
        public ?Classification $classification = null,
        public string $actionTaken = 'NONE',
        public array $refusals = [],
        public ?string $interventionId = null,
        public ?string $resultingRiskLevel = null,
        public ?float $resultingRiskScore = null,
        public ?string $templateId = null,
        public ?string $expectedReplyContext = null,
    ) {
    }

    public function isInbound(): bool
    {
        return $this->direction === MessageDirection::INBOUND;
    }
}
