<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Gateway\AckResult;
use Rts\Domain\Gateway\Priority;
use Rts\Domain\Gateway\QueuedMessage;
use Rts\Domain\Gateway\QueueState;
use Rts\Domain\Gateway\ReportedStatus;
use Rts\Domain\Repository\GatewayQueueRepository;

/**
 * Gateway traffic in the application's own database.
 *
 * The same `Database`, the same migrations, the same repository pattern as
 * everything else here - **not a second persistence system**.
 *
 * Three operations are written as single guarded statements rather than
 * read-then-write pairs, because each is a race the queue has to survive:
 * enqueue (a duplicate outbox id), lease (two devices, or one device polling
 * twice), and inbound claim (a re-upload during a retry).
 */
final class PdoGatewayQueueRepository implements GatewayQueueRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    // --- outbound queue ---

    public function enqueue(QueuedMessage $m): bool
    {
        // The unique index on outbox_message_id is what makes this safe: two
        // concurrent dispatches of the same message produce one queue row and
        // one failed insert, never two offers to the device.
        try {
            $this->db->pdo->prepare(
                'INSERT INTO gateway_outbound_queue (
                    gateway_message_id, outbox_message_id, device_id, correlation_id,
                    to_e164, body, segments_expected, priority, request_delivery_report,
                    state, lease_expires_at, lease_count, ack_result, acked_at, last_status,
                    created_at, expires_at, updated_at
                 ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            )->execute([
                $m->gatewayMessageId,
                $m->outboxMessageId,
                $m->deviceId,
                $m->correlationId,
                $m->toE164,
                $m->body,
                $m->segmentsExpected,
                $m->priority->value,
                $m->requestDeliveryReport ? 1 : 0,
                $m->state->value,
                $m->leaseExpiresAtMillis,
                $m->leaseCount,
                $m->ackResult?->value,
                $m->ackedAtMillis,
                $m->lastStatus?->value,
                $m->createdAtMillis,
                $m->expiresAtMillis,
                $m->updatedAtMillis !== 0 ? $m->updatedAtMillis : $m->createdAtMillis,
            ]);

            return true;
        } catch (\PDOException $e) {
            if (!self::isUniqueViolation($e)) {
                // A real database failure. Swallowing it here would turn a
                // broken schema into a queue that silently accepts nothing.
                throw $e;
            }

            // Already queued. A duplicate is not an error: it is the guarantee.
            return false;
        }
    }

    public function findByGatewayId(string $gatewayMessageId): ?QueuedMessage
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM gateway_outbound_queue WHERE gateway_message_id = ?',
        );
        $stmt->execute([$gatewayMessageId]);
        $row = $stmt->fetch();

        return $row === false ? null : self::hydrate($row);
    }

    public function findByOutboxId(string $outboxMessageId): ?QueuedMessage
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM gateway_outbound_queue WHERE outbox_message_id = ?',
        );
        $stmt->execute([$outboxMessageId]);
        $row = $stmt->fetch();

        return $row === false ? null : self::hydrate($row);
    }

    public function lease(string $deviceId, int $max, int $nowMillis, int $leaseSeconds, ?array $onlyTo = null): array
    {
        if ($max < 1 || $onlyTo === []) {
            return [];
        }
        [$toSql, $toArgs] = self::recipientFilter($onlyTo);

        $leased = [];
        $this->db->pdo->beginTransaction();

        try {
            $candidates = $this->db->pdo->prepare(
                'SELECT * FROM gateway_outbound_queue
                 WHERE device_id = ?
                   AND expires_at > ?
                   AND (state = ? OR (state = ? AND lease_expires_at <= ?))' . $toSql . '
                 ORDER BY CASE priority WHEN \'HIGH\' THEN 0 WHEN \'NORMAL\' THEN 1 ELSE 2 END,
                          created_at,
                          gateway_message_id
                 LIMIT ?',
            );
            $candidates->execute([
                $deviceId,
                $nowMillis,
                QueueState::QUEUED->value,
                QueueState::LEASED->value,
                $nowMillis,
                ...$toArgs,
                ...[$max],
            ]);

            $leaseExpiresAt = $nowMillis + ($leaseSeconds * 1000);

            foreach ($candidates->fetchAll() as $row) {
                // The claim repeats every eligibility condition in its WHERE
                // clause. Two devices - or one device polling twice - can both
                // read the row; only one UPDATE can match it.
                $claim = $this->db->pdo->prepare(
                    'UPDATE gateway_outbound_queue
                        SET state = ?, lease_expires_at = ?, lease_count = lease_count + 1, updated_at = ?
                      WHERE gateway_message_id = ?
                        AND expires_at > ?
                        AND (state = ? OR (state = ? AND lease_expires_at <= ?))',
                );
                $claim->execute([
                    QueueState::LEASED->value,
                    $leaseExpiresAt,
                    $nowMillis,
                    $row['gateway_message_id'],
                    $nowMillis,
                    QueueState::QUEUED->value,
                    QueueState::LEASED->value,
                    $nowMillis,
                ]);

                if ($claim->rowCount() !== 1) {
                    continue;
                }

                $row['state'] = QueueState::LEASED->value;
                $row['lease_expires_at'] = $leaseExpiresAt;
                $row['lease_count'] = (int) $row['lease_count'] + 1;
                $leased[] = self::hydrate($row);
            }

            $this->db->pdo->commit();
        } catch (\Throwable $e) {
            $this->db->pdo->rollBack();

            throw $e;
        }

        return $leased;
    }

    public function acknowledge(string $gatewayMessageId, AckResult $result, int $nowMillis): ?QueuedMessage
    {
        $message = $this->findByGatewayId($gatewayMessageId);
        if ($message === null) {
            return null;
        }

        $state = $result->resultingState();

        $this->db->pdo->prepare(
            'UPDATE gateway_outbound_queue
                SET state = ?, ack_result = ?, acked_at = ?, lease_expires_at = ?, updated_at = ?
              WHERE gateway_message_id = ?',
        )->execute([
            $state->value,
            $result->value,
            $nowMillis,
            // Backpressure returns the row to the queue, so the lease it held
            // must go with it: a QUEUED row carrying a live lease would be
            // skipped by the very query meant to offer it again.
            $state === QueueState::QUEUED ? null : $message->leaseExpiresAtMillis,
            $nowMillis,
            $gatewayMessageId,
        ]);

        return $this->findByGatewayId($gatewayMessageId);
    }

    public function releaseLease(string $gatewayMessageId, int $nowMillis): void
    {
        $this->db->pdo->prepare(
            'UPDATE gateway_outbound_queue
                SET state = ?, lease_expires_at = NULL, updated_at = ?
              WHERE gateway_message_id = ? AND state = ?',
        )->execute([QueueState::QUEUED->value, $nowMillis, $gatewayMessageId, QueueState::LEASED->value]);
    }

    public function expireStale(int $nowMillis, int $limit = 200): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM gateway_outbound_queue
              WHERE expires_at <= ? AND state IN (?, ?)
              ORDER BY expires_at
              LIMIT ?',
        );
        $stmt->execute([$nowMillis, QueueState::QUEUED->value, QueueState::LEASED->value, $limit]);

        $expired = [];
        foreach ($stmt->fetchAll() as $row) {
            $update = $this->db->pdo->prepare(
                'UPDATE gateway_outbound_queue
                    SET state = ?, updated_at = ?
                  WHERE gateway_message_id = ? AND state IN (?, ?)',
            );
            $update->execute([
                QueueState::EXPIRED->value,
                $nowMillis,
                $row['gateway_message_id'],
                QueueState::QUEUED->value,
                QueueState::LEASED->value,
            ]);

            if ($update->rowCount() === 1) {
                $row['state'] = QueueState::EXPIRED->value;
                $expired[] = self::hydrate($row);
            }
        }

        return $expired;
    }

    public function availableCount(string $deviceId, int $nowMillis, ?array $onlyTo = null): int
    {
        if ($onlyTo === []) {
            return 0;
        }
        [$toSql, $toArgs] = self::recipientFilter($onlyTo);
        $stmt = $this->db->pdo->prepare(
            'SELECT COUNT(*) AS n FROM gateway_outbound_queue
              WHERE device_id = ?
                AND expires_at > ?
                AND (state = ? OR (state = ? AND lease_expires_at <= ?))' . $toSql,
        );
        $stmt->execute([
            $deviceId,
            $nowMillis,
            QueueState::QUEUED->value,
            QueueState::LEASED->value,
            $nowMillis,
            ...$toArgs,
        ]);

        return (int) ($stmt->fetch()['n'] ?? 0);
    }

    /**
     * @param list<string>|null $onlyTo
     * @return array{0:string,1:list<string>}
     */
    private static function recipientFilter(?array $onlyTo): array
    {
        if ($onlyTo === null) {
            return ['', []];
        }
        $onlyTo = array_values(array_map('strval', $onlyTo));

        return [' AND to_e164 IN (' . implode(',', array_fill(0, count($onlyTo), '?')) . ')', $onlyTo];
    }

    public function outstandingCountsByDevice(int $nowMillis): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT device_id, COUNT(*) AS n FROM gateway_outbound_queue
              WHERE expires_at > ? AND state IN (?, ?)
              GROUP BY device_id',
        );
        $stmt->execute([$nowMillis, QueueState::QUEUED->value, QueueState::LEASED->value]);

        $counts = [];
        foreach ($stmt->fetchAll() as $row) {
            $counts[(string) $row['device_id']] = (int) $row['n'];
        }

        return $counts;
    }

    public function recent(int $limit = 50): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM gateway_outbound_queue ORDER BY created_at DESC LIMIT ?',
        );
        $stmt->execute([$limit]);

        return array_map(self::hydrate(...), $stmt->fetchAll());
    }

    // --- delivery status reports ---

    public function recordStatus(
        string $gatewayMessageId,
        ReportedStatus $status,
        string $deviceId,
        array $detail,
    ): bool {
        try {
            $this->db->pdo->prepare(
                'INSERT INTO gateway_status_reports (
                    gateway_message_id, status, device_id, occurred_at, reported_at,
                    segments_sent, segments_delivered, platform_result_code, reason,
                    attempt, correlation_id
                 ) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            )->execute([
                $gatewayMessageId,
                $status->value,
                $deviceId,
                $detail['occurredAt'],
                $detail['reportedAt'],
                $detail['segmentsSent'],
                $detail['segmentsDelivered'],
                $detail['platformResultCode'],
                $detail['reason'],
                $detail['attempt'],
                $detail['correlationId'],
            ]);

            return true;
        } catch (\PDOException $e) {
            if (!self::isUniqueViolation($e)) {
                throw $e;
            }

            // Contract §9: the same status may arrive more than once and must
            // be applied once. The primary key is that rule.
            return false;
        }
    }

    public function applyStatus(string $gatewayMessageId, ReportedStatus $status, int $nowMillis): void
    {
        $this->db->pdo->prepare(
            'UPDATE gateway_outbound_queue SET last_status = ?, state = ?, updated_at = ?
              WHERE gateway_message_id = ?',
        )->execute([
            $status->value,
            // Only a contract-terminal report closes the row. SEND_FAILED does
            // not: the device retries, and a later SENT is a progression.
            $status->isTerminal() ? QueueState::DONE->value : QueueState::ACKED->value,
            $nowMillis,
            $gatewayMessageId,
        ]);
    }

    public function statusHistory(string $gatewayMessageId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM gateway_status_reports WHERE gateway_message_id = ? ORDER BY occurred_at, status',
        );
        $stmt->execute([$gatewayMessageId]);

        return $stmt->fetchAll();
    }

    // --- inbound receipts ---

    public function claimInbound(
        string $deviceMessageId,
        string $deviceId,
        string $inboundMessageId,
        array $detail,
    ): array {
        $existing = $this->findInboundReceipt($deviceMessageId);
        if ($existing !== null) {
            return [
                'outcome' => $existing['device_id'] === $deviceId ? 'DUPLICATE' : 'WRONG_DEVICE',
                'inboundMessageId' => (string) $existing['inbound_message_id'],
            ];
        }

        try {
            $this->db->pdo->prepare(
                'INSERT INTO gateway_inbound_receipts (
                    device_message_id, inbound_message_id, device_id, from_e164,
                    received_at_device, received_at_server, parts_count, parts_complete,
                    sim_subscription, correlation_id
                 ) VALUES (?,?,?,?,?,?,?,?,?,?)',
            )->execute([
                $deviceMessageId,
                $inboundMessageId,
                $deviceId,
                $detail['fromE164'],
                $detail['receivedAtDevice'],
                $detail['receivedAtServer'],
                $detail['partsCount'],
                $detail['partsComplete'] ? 1 : 0,
                $detail['simSubscription'],
                $detail['correlationId'],
            ]);
        } catch (\PDOException $e) {
            if (!self::isUniqueViolation($e)) {
                throw $e;
            }

            // Lost a race with a concurrent upload of the same id. Re-read
            // rather than guess which side won.
            $row = $this->findInboundReceipt($deviceMessageId);

            return [
                'outcome' => $row !== null && $row['device_id'] === $deviceId ? 'DUPLICATE' : 'WRONG_DEVICE',
                'inboundMessageId' => (string) ($row['inbound_message_id'] ?? $inboundMessageId),
            ];
        }

        return ['outcome' => 'ACCEPTED', 'inboundMessageId' => $inboundMessageId];
    }

    public function findInboundReceipt(string $deviceMessageId): ?array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM gateway_inbound_receipts WHERE device_message_id = ?',
        );
        $stmt->execute([$deviceMessageId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Whether this failure is a uniqueness collision rather than a fault.
     *
     * SQLSTATE 23000 in both SQLite and MySQL. Checked rather than assumed,
     * because catching every `PDOException` as "already there" would hide a
     * missing column behind a queue that quietly accepts nothing.
     */
    private static function isUniqueViolation(\PDOException $e): bool
    {
        return $e->getCode() === '23000';
    }

    /** @param array<string,mixed> $row */
    private static function hydrate(array $row): QueuedMessage
    {
        return new QueuedMessage(
            gatewayMessageId: (string) $row['gateway_message_id'],
            outboxMessageId: (string) $row['outbox_message_id'],
            deviceId: (string) $row['device_id'],
            correlationId: (string) $row['correlation_id'],
            toE164: (string) $row['to_e164'],
            body: (string) $row['body'],
            segmentsExpected: (int) $row['segments_expected'],
            priority: Priority::parse($row['priority'] === null ? null : (string) $row['priority']),
            requestDeliveryReport: (int) $row['request_delivery_report'] === 1,
            state: QueueState::parse((string) $row['state']) ?? QueueState::QUEUED,
            createdAtMillis: (int) $row['created_at'],
            expiresAtMillis: (int) $row['expires_at'],
            leaseExpiresAtMillis: $row['lease_expires_at'] === null ? null : (int) $row['lease_expires_at'],
            leaseCount: (int) $row['lease_count'],
            ackResult: $row['ack_result'] === null ? null : AckResult::parse((string) $row['ack_result']),
            ackedAtMillis: $row['acked_at'] === null ? null : (int) $row['acked_at'],
            lastStatus: $row['last_status'] === null ? null : ReportedStatus::parse((string) $row['last_status']),
            updatedAtMillis: (int) $row['updated_at'],
        );
    }
}
