<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\OutboundMessage;

interface MessageRepository
{
    /**
     * @param array{templateId?:string,templateVersion?:int,expectedReplyContext?:string} $provenance
     *        which template and version produced this body (§7.1), and the
     *        reply context it established (§7.3) - what makes an inbound "YES"
     *        resolvable months later
     */
    public function recordOutbound(
        OutboundMessage $message,
        ?string $orderId,
        ?string $customerId,
        MessageStatus $status,
        array $provenance = [],
    ): void;

    public function updateStatus(string $messageId, MessageStatus $status, string $detail = ''): void;

    public function recordInbound(InboundMessage $message): void;

    public function appendLog(string $messageId, string $type, string $detail): void;

    /** @return list<array<string,mixed>> */
    public function outboxForOrder(string $orderId): array;

    /**
     * What delivery receipts say about reaching this order's customer.
     *
     * Absence of a receipt is neither outcome. Whether the carrier returns
     * receipts at all is unverified (register V1), so "no receipt" must never
     * be reported as a failure.
     *
     * @return array{confirmed:bool,failed:bool,confirmedAtMillis:int|null,failedAtMillis:int|null}
     */
    /** @return list<array<string,mixed>> every text to this customer, newest first */
    public function outboxForCustomer(string $customerId, int $limit = 100): array;

    public function deliveryOutcomesForOrder(string $orderId): array;

    /** @return list<array<string,mixed>> */
    public function recentInbound(int $limit = 50): array;

    /**
     * The most recent outbound message to this number, if any.
     *
     * Supplies both halves of the reply context: which order we last wrote to
     * them about (§6.4 rank 2), and what that message invited (§7.3). Without
     * the second, an inbound "YES" is unresolvable.
     *
     * With `$transmittedOnly`, only a message that actually left the platform
     * counts (SENT, DELIVERED, DELIVERY_UNKNOWN). That is the form the reply
     * context needs: a message held in the outbox by a closed gate asked the
     * customer nothing, so it cannot give their "YES" a meaning.
     *
     * @return array{orderId:?string,templateId:?string,expectedReplyContext:?string,sentAtMillis:int}|null
     */
    public function lastOutboundTo(string $toE164, bool $transmittedOnly = false): ?array;

    /**
     * Cancels every still-queued message for this customer.
     *
     * Required by §9.4: an opt-out stops pending sends, not only future ones.
     * Returns how many were stopped, because "we suppressed them" and "we
     * suppressed them and caught three messages on the way out" are different
     * facts and the audit record should carry the second.
     *
     * @return int how many were cancelled
     */
    public function cancelQueuedFor(string $customerId, MessageStatus $status, string $reason): int;

    /**
     * Cancels the messages for one order that have not reached a device yet
     * (the order was cancelled). Same rules as `cancelQueuedFor`.
     *
     * @return int how many were cancelled
     */
    public function cancelQueuedForOrder(string $orderId, string $reason): int;

    /**
     * Cancels every message still waiting to go, for every order (owner,
     * 2026-12-15: clear the texts queued with old wording). Same rules as
     * `cancelQueuedFor`: a message a phone already took keeps its real status,
     * and nothing is deleted - each stays listed as cancelled.
     *
     * @return int how many were cancelled
     */
    public function cancelAllQueued(string $reason): int;

    /**
     * Texts still waiting to go that no phone has taken yet, oldest first.
     *
     * @return list<array<string,mixed>>
     */
    public function waitingToGo(): array;

    /**
     * One outbox row, or null.
     *
     * @return array<string,mixed>|null
     */
    public function outboxRow(string $messageId): ?array;

    /**
     * Every text still waiting to go, newest first, with who it is for, its
     * order and where the phone is with it (`phone_state`: null when no phone
     * has it). Paged, in one query.
     *
     * @return array{rows: list<array<string,mixed>>, total: int}
     */
    public function outboxQueue(string $search, int $limit, int $offset): array;

    /** Cancels one text if it is still waiting and no phone has taken it. */
    public function cancelQueued(string $messageId, string $reason): bool;

    /**
     * Texts cancelled with a reason containing this text, oldest first.
     *
     * @return list<array<string,mixed>> outbox rows
     */
    public function cancelledWith(string $reasonContains): array;

    /** @return array<string,int> status => count */
    public function countsByStatus(): array;
}
