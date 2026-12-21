<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Conversation\Conversation;
use Rts\Domain\Conversation\ConversationMessage;

interface ConversationRepository
{
    public function save(Conversation $conversation): void;

    public function find(string $conversationId): ?Conversation;

    /** The open thread for this customer and order, if one exists. */
    public function findFor(string $customerId, ?string $orderId): ?Conversation;

    public function appendMessage(ConversationMessage $message): void;

    /**
     * The thread, **oldest first**.
     *
     * Chronological, not newest-first: an operator reading a conversation needs
     * to see what was asked before what was answered, or the replies make no
     * sense.
     *
     * @return list<ConversationMessage>
     */
    public function messages(string $conversationId, int $limit = 200): array;

    /** @return list<Conversation> most recently active first */
    public function recent(int $limit = 100): array;

    /**
     * The risk signals this order's classified replies produced (catalogue §11).
     *
     * Reads the reason code the **action policy** authorised, not the intent -
     * so the risk model consumes exactly what was permitted, and the chain from
     * message to score has one link rather than two independent readings.
     *
     * @return list<array{code:string,atMillis:int,detail:string}>
     */
    public function riskSignalsForOrder(string $orderId): array;

    /** @return list<ConversationMessage> newest first, across all threads */
    public function recentInboundMessages(int $limit = 50): array;

    /**
     * The customer's latest text in each of these conversations.
     *
     * @param list<string> $conversationIds
     * @return array<string,array{body:string,at:int}> keyed by conversation id
     */
    public function latestInbound(array $conversationIds): array;
}
