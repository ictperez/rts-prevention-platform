<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\OutboundMessage;

interface MessageRepository
{
    public function recordOutbound(
        OutboundMessage $message,
        ?string $orderId,
        ?string $customerId,
        MessageStatus $status,
    ): void;

    public function updateStatus(string $messageId, MessageStatus $status, string $detail = ''): void;

    public function recordInbound(InboundMessage $message): void;

    public function appendLog(string $messageId, string $type, string $detail): void;

    /** @return list<array<string,mixed>> */
    public function outboxForOrder(string $orderId): array;

    /** @return list<array<string,mixed>> */
    public function recentInbound(int $limit = 50): array;

    /** @return array<string,int> status => count */
    public function countsByStatus(): array;
}
