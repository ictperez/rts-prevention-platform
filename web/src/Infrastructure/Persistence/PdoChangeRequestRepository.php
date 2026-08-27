<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Change\ChangeField;
use Rts\Domain\Change\ChangeSource;
use Rts\Domain\Change\ChangeStatus;
use Rts\Domain\Change\OrderChangeRequest;
use Rts\Domain\Change\ReviewRoute;
use Rts\Domain\Repository\ChangeRequestRepository;

final class PdoChangeRequestRepository implements ChangeRequestRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(OrderChangeRequest $r): void
    {
        // The proposal itself never changes - only its status and who decided.
        // current_value and requested_value are absent from the UPDATE clause
        // on purpose: an approver must see what the customer was looking at,
        // and a proposal that could be edited after the fact is not evidence.
        $this->db->pdo->prepare(
            'INSERT INTO order_change_requests (
                request_id, order_id, customer_id, field, current_value, requested_value,
                source, source_ref, status, review_route, priority,
                decided_by, decided_at, decision_note, correlation_id, created_at, updated_at
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(request_id) DO UPDATE SET
                status = excluded.status,
                decided_by = excluded.decided_by,
                decided_at = excluded.decided_at,
                decision_note = excluded.decision_note,
                updated_at = excluded.updated_at',
        )->execute([
            $r->requestId,
            $r->orderId,
            $r->customerId,
            $r->field->value,
            $r->currentValue,
            $r->requestedValue,
            $r->source->value,
            $r->sourceRef,
            $r->status->value,
            $r->reviewRoute->value,
            $r->priority,
            $r->decidedBy,
            $r->decidedAtMillis,
            $r->decisionNote,
            $r->correlationId !== '' ? $r->correlationId : null,
            $r->createdAtMillis,
            $r->updatedAtMillis,
        ]);
    }

    public function find(string $requestId): ?OrderChangeRequest
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM order_change_requests WHERE request_id = ?');
        $stmt->execute([$requestId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function forOrder(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_change_requests WHERE order_id = ? ORDER BY created_at DESC',
        );
        $stmt->execute([$orderId]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function queue(int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare(
            "SELECT * FROM order_change_requests
             WHERE status IN ('PENDING','APPROVED','FAILED')
             ORDER BY CASE priority
                        WHEN 'URGENT' THEN 0 WHEN 'HIGH' THEN 1 WHEN 'NORMAL' THEN 2 ELSE 3 END,
                      created_at ASC
             LIMIT ?",
        );
        $stmt->execute([$limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function withStatus(ChangeStatus $status, int $limit = 200): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_change_requests WHERE status = ? ORDER BY created_at DESC LIMIT ?',
        );
        $stmt->execute([$status->value, $limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function countsByStatus(): array
    {
        $counts = [];
        $sql = 'SELECT status, COUNT(*) AS n FROM order_change_requests GROUP BY status';
        foreach ($this->db->pdo->query($sql) as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    public function hasOpenDuplicate(string $orderId, string $field, string $requestedValue): bool
    {
        $stmt = $this->db->pdo->prepare(
            "SELECT 1 FROM order_change_requests
             WHERE order_id = ? AND field = ? AND requested_value = ?
               AND status IN ('PENDING','APPROVED')
             LIMIT 1",
        );
        $stmt->execute([$orderId, $field, $requestedValue]);

        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): OrderChangeRequest
    {
        return new OrderChangeRequest(
            requestId: (string) $row['request_id'],
            orderId: (string) $row['order_id'],
            customerId: (string) $row['customer_id'],
            field: ChangeField::from((string) $row['field']),
            currentValue: (string) $row['current_value'],
            requestedValue: (string) $row['requested_value'],
            source: ChangeSource::from((string) $row['source']),
            sourceRef: (string) $row['source_ref'],
            reviewRoute: ReviewRoute::from((string) $row['review_route']),
            priority: (string) $row['priority'],
            createdAtMillis: (int) $row['created_at'],
            status: ChangeStatus::from((string) $row['status']),
            updatedAtMillis: (int) $row['updated_at'],
            decidedBy: $row['decided_by'] !== null ? (string) $row['decided_by'] : null,
            decidedAtMillis: $row['decided_at'] !== null ? (int) $row['decided_at'] : null,
            decisionNote: (string) $row['decision_note'],
            correlationId: (string) ($row['correlation_id'] ?? ''),
        );
    }
}
