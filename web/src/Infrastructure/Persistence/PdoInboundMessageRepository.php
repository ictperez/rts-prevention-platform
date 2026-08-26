<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Inbound\OrderMatchMethod;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Repository\InboundMessageRepository;

final class PdoInboundMessageRepository implements InboundMessageRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function store(InboundMessage $message): void
    {
        // DO NOTHING, not an upsert: the body is immutable once written
        // (§9.2.2). A redelivery must not be able to rewrite what a customer
        // said, even with what looks like the same text.
        $this->db->pdo->prepare(
            'INSERT INTO inbound_messages (device_message_id, from_e164, body, received_at, correlation_id)
             VALUES (?,?,?,?,?)
             ON CONFLICT(device_message_id) DO NOTHING',
        )->execute([
            $message->deviceMessageId,
            $message->fromE164,
            $message->body,
            $message->receivedAtMillis,
            $message->correlationId !== '' ? $message->correlationId : null,
        ]);
    }

    public function isProcessed(string $deviceMessageId): bool
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT processed_at FROM inbound_messages WHERE device_message_id = ?',
        );
        $stmt->execute([$deviceMessageId]);
        $value = $stmt->fetchColumn();

        return $value !== false && $value !== null;
    }

    public function markProcessed(
        string $deviceMessageId,
        string $customerId,
        ?string $orderId,
        OrderMatchMethod $matchMethod,
        int $atMillis,
        string $correlationId,
    ): void {
        $this->db->pdo->prepare(
            'UPDATE inbound_messages
             SET customer_id = ?, order_id = ?, order_match_method = ?, processed_at = ?, correlation_id = ?
             WHERE device_message_id = ?',
        )->execute([$customerId, $orderId, $matchMethod->value, $atMillis, $correlationId, $deviceMessageId]);
    }

    public function markQuarantined(string $deviceMessageId, int $atMillis, string $correlationId): void
    {
        // Marked processed as well as quarantined: it has been dealt with as
        // far as the pipeline can deal with it, and re-running it would only
        // reach the same conclusion. It stays visible to staff.
        $this->db->pdo->prepare(
            'UPDATE inbound_messages
             SET quarantined = 1, processed_at = ?, correlation_id = ?, order_match_method = ?
             WHERE device_message_id = ?',
        )->execute([$atMillis, $correlationId, OrderMatchMethod::NONE->value, $deviceMessageId]);
    }

    public function recent(int $limit = 50): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM inbound_messages ORDER BY received_at DESC LIMIT ?');
        $stmt->execute([$limit]);

        return $stmt->fetchAll();
    }

    public function quarantined(int $limit = 50): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM inbound_messages WHERE quarantined = 1 ORDER BY received_at DESC LIMIT ?',
        );
        $stmt->execute([$limit]);

        return $stmt->fetchAll();
    }
}
