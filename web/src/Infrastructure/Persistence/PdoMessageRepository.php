<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Repository\MessageRepository;

final class PdoMessageRepository implements MessageRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function recordOutbound(
        OutboundMessage $message,
        ?string $orderId,
        ?string $customerId,
        MessageStatus $status,
        array $provenance = [],
    ): void {
        // ON CONFLICT DO NOTHING: recording the same message id twice must not
        // create a second outbox row, for the same reason it must not create a
        // second SMS.
        $this->db->pdo->prepare(
            'INSERT INTO sms_outbox (message_id, order_id, customer_id, to_e164, body, status, segments,
                template_id, template_version, expected_reply_context, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(message_id) DO NOTHING',
        )->execute([
            $message->messageId,
            $orderId,
            $customerId,
            $message->toE164,
            $message->body,
            $status->value,
            $message->segmentCount(),
            $provenance['templateId'] ?? null,
            $provenance['templateVersion'] ?? null,
            $provenance['expectedReplyContext'] ?? null,
            $message->createdAtMillis,
            $message->createdAtMillis,
        ]);
    }

    public function updateStatus(string $messageId, MessageStatus $status, string $detail = ''): void
    {
        $this->db->pdo->prepare(
            'UPDATE sms_outbox SET status = ?, detail = ?, updated_at = ? WHERE message_id = ?',
        )->execute([$status->value, $detail, (int) (microtime(true) * 1000), $messageId]);

        $this->appendLog($messageId, $status->value, $detail);
    }

    public function recordInbound(InboundMessage $message): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO inbound_messages (device_message_id, from_e164, body, received_at)
             VALUES (?, ?, ?, ?)
             ON CONFLICT(device_message_id) DO NOTHING',
        )->execute([
            $message->deviceMessageId,
            $message->fromE164,
            $message->body,
            $message->receivedAtMillis,
        ]);
    }

    public function appendLog(string $messageId, string $type, string $detail): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO sms_message_log (message_id, type, detail, at) VALUES (?, ?, ?, ?)',
        )->execute([$messageId, $type, $detail, (int) (microtime(true) * 1000)]);
    }

    public function outboxForOrder(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM sms_outbox WHERE order_id = ? ORDER BY created_at DESC',
        );
        $stmt->execute([$orderId]);

        return $stmt->fetchAll();
    }

    public function outboxForCustomer(string $customerId, int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM sms_outbox WHERE customer_id = ? ORDER BY created_at DESC LIMIT ?');
        $stmt->execute([$customerId, $limit]);

        return $stmt->fetchAll();
    }

    public function deliveryOutcomesForOrder(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT status, MAX(updated_at) AS at FROM sms_outbox WHERE order_id = ? GROUP BY status',
        );
        $stmt->execute([$orderId]);

        $result = ['confirmed' => false, 'failed' => false, 'confirmedAtMillis' => null, 'failedAtMillis' => null];
        foreach ($stmt->fetchAll() as $row) {
            $status = MessageStatus::tryFrom((string) $row['status']);
            if ($status === MessageStatus::DELIVERED) {
                $result['confirmed'] = true;
                $result['confirmedAtMillis'] = (int) $row['at'];
            }
            // DELIVERY_UNKNOWN is deliberately absent from this branch: it is a
            // normal terminal state, not evidence of an unreachable handset.
            if ($status === MessageStatus::DELIVERY_FAILED) {
                $result['failed'] = true;
                $result['failedAtMillis'] = (int) $row['at'];
            }
        }

        return $result;
    }

    public function recentInbound(int $limit = 50): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM inbound_messages ORDER BY received_at DESC LIMIT ?',
        );
        $stmt->execute([$limit]);

        return $stmt->fetchAll();
    }

    public function lastOutboundTo(string $toE164, bool $transmittedOnly = false): ?array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT order_id, template_id, expected_reply_context, created_at
             FROM sms_outbox WHERE to_e164 = ?'
            . ($transmittedOnly ? " AND status IN ('SENT', 'DELIVERED', 'DELIVERY_UNKNOWN')" : '')
            . ' ORDER BY created_at DESC, rowid DESC LIMIT 1',
        );
        $stmt->execute([$toE164]);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        return [
            'orderId' => $row['order_id'] !== null ? (string) $row['order_id'] : null,
            'templateId' => $row['template_id'] !== null ? (string) $row['template_id'] : null,
            'expectedReplyContext' => $row['expected_reply_context'] !== null
                ? (string) $row['expected_reply_context']
                : null,
            'sentAtMillis' => (int) $row['created_at'],
        ];
    }

    public function cancelQueuedFor(string $customerId, MessageStatus $status, string $reason): int
    {
        return $this->cancelQueuedWhere('o.customer_id = ?', $customerId, $status, $reason);
    }

    public function cancelQueuedForOrder(string $orderId, string $reason): int
    {
        return $this->cancelQueuedWhere('o.order_id = ?', $orderId, MessageStatus::CANCELLED, $reason);
    }

    public function cancelledWith(string $reasonContains): array
    {
        $stmt = $this->db->pdo->prepare(
            "SELECT * FROM sms_outbox WHERE status = 'CANCELLED' AND instr(detail, ?) > 0 ORDER BY created_at",
        );
        $stmt->execute([$reasonContains]);

        return $stmt->fetchAll();
    }

    public function cancelAllQueued(string $reason): int
    {
        return $this->cancelQueuedWhere('o.status = ?', 'QUEUED', MessageStatus::CANCELLED, $reason);
    }

    public function waitingToGo(): array
    {
        return $this->db->pdo->query(
            "SELECT o.* FROM sms_outbox o
              WHERE o.status = 'QUEUED'
                AND NOT EXISTS (
                    SELECT 1 FROM gateway_outbound_queue g
                     WHERE g.outbox_message_id = o.message_id AND g.state <> 'QUEUED'
                )
              ORDER BY o.created_at, o.message_id",
        )->fetchAll();
    }

    public function outboxRow(string $messageId): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM sms_outbox WHERE message_id = ?');
        $stmt->execute([$messageId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function outboxQueue(string $search, int $limit, int $offset): array
    {
        $needle = mb_strtolower(trim($search));
        $where = "o.status = 'QUEUED'";
        $args = [];
        if ($needle !== '') {
            $like = '%' . addcslashes($needle, '%_\\') . '%';
            $digits = preg_match('/^\d{4,}$/', $needle) === 1 ? '%' . $needle : '';
            $where .= " AND (LOWER(COALESCE(c.name, '')) LIKE ? ESCAPE '\\'
                         OR (? <> '' AND o.to_e164 LIKE ?)
                         OR LOWER(COALESCE(o.order_id, '')) LIKE ? ESCAPE '\\'
                         OR LOWER(COALESCE(r.pancake_order_id, '')) LIKE ? ESCAPE '\\')";
            $args = [$like, $digits, $digits, $like, $like];
        }
        $from = "FROM sms_outbox o
                 LEFT JOIN customers c ON c.customer_id = o.customer_id
                 LEFT JOIN orders r ON r.order_id = o.order_id
                 LEFT JOIN gateway_outbound_queue g ON g.outbox_message_id = o.message_id
                 WHERE {$where}";
        $count = $this->db->pdo->prepare("SELECT COUNT(*) {$from}");
        $count->execute($args);
        $stmt = $this->db->pdo->prepare(
            "SELECT o.*, c.name AS customer_name, r.pancake_order_id, r.rts_risk_level, g.state AS phone_state
             {$from}
             ORDER BY o.created_at DESC, o.message_id
             LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
        );
        $stmt->execute($args);

        return ['rows' => $stmt->fetchAll(), 'total' => (int) $count->fetchColumn()];
    }

    public function cancelQueued(string $messageId, string $reason): bool
    {
        return $this->cancelQueuedWhere('o.message_id = ?', $messageId, MessageStatus::CANCELLED, $reason) === 1;
    }

    /**
     * Cancels QUEUED outbox rows that no device has taken yet.
     *
     * A message waiting in the gateway queue is cancelled there too, so a
     * phone can never lease it afterwards. A message a phone has already
     * leased or accepted is left alone and keeps its real status: the phone
     * may be sending it, and calling it cancelled would be a lie about what
     * the customer received.
     */
    private function cancelQueuedWhere(string $where, string $value, MessageStatus $status, string $reason): int
    {
        $stmt = $this->db->pdo->prepare(
            "SELECT o.message_id FROM sms_outbox o
              WHERE {$where} AND o.status = 'QUEUED'
                AND NOT EXISTS (
                    SELECT 1 FROM gateway_outbound_queue g
                     WHERE g.outbox_message_id = o.message_id AND g.state <> 'QUEUED'
                )",
        );
        $stmt->execute([$value]);
        $ids = array_map(static fn (array $r): string => (string) $r['message_id'], $stmt->fetchAll());

        $queue = $this->db->pdo->prepare(
            "UPDATE gateway_outbound_queue SET state = 'CANCELLED', updated_at = ?
              WHERE outbox_message_id = ? AND state = 'QUEUED'",
        );
        foreach ($ids as $id) {
            $queue->execute([(int) floor(microtime(true) * 1000), $id]);
            $this->updateStatus($id, $status, $reason);
            $this->appendLog($id, 'CANCELLED', $reason);
        }

        return count($ids);
    }

    public function countsByStatus(): array
    {
        $rows = $this->db->pdo->query(
            'SELECT status AS k, COUNT(*) AS n FROM sms_outbox GROUP BY status',
        )->fetchAll();

        return array_combine(array_column($rows, 'k'), array_map('intval', array_column($rows, 'n')));
    }
}
