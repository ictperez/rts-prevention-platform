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
    public function deliveryOutcomesForOrder(string $orderId): array;

    /** @return list<array<string,mixed>> */
    public function recentInbound(int $limit = 50): array;

    /** @return array<string,int> status => count */
    public function countsByStatus(): array;
}
