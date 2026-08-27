<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Change\AuditResult;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Change\OrderChangeAudit;
use Rts\Domain\Repository\ChangeAuditRepository;

/**
 * The immutable change audit (DATA_MODEL.md §4.9, §16.3.3).
 *
 * **Append only.** A plain INSERT with no `ON CONFLICT ... DO UPDATE`, and no
 * other statement in this class writes. A duplicate `audit_id` or a repeated
 * idempotency key raises rather than silently replacing a row: the second
 * caller did not witness the first change, and letting it overwrite the record
 * of one would destroy the only evidence of what actually happened.
 */
final class PdoChangeAuditRepository implements ChangeAuditRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function append(OrderChangeAudit $a): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO order_change_audit (
                audit_id, order_id, request_id, field, before_value, after_value,
                actor_type, actor_id, approved_by, approval_ref, applied_at,
                result, error, idempotency_key, correlation_id
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        )->execute([
            $a->auditId,
            $a->orderId,
            $a->requestId,
            $a->field->value,
            $a->before,
            $a->after,
            $a->actorType,
            $a->actorId,
            $a->approvedBy,
            $a->approvalRef,
            $a->appliedAtMillis,
            $a->result->value,
            $a->error,
            $a->idempotencyKey !== '' ? $a->idempotencyKey : null,
            $a->correlationId !== '' ? $a->correlationId : null,
        ]);
    }

    public function forOrder(string $orderId): array
    {
        // Oldest first: the history of an address reads forwards, and an
        // operator tracing how a parcel ended up somewhere needs it in order.
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_change_audit WHERE order_id = ? ORDER BY applied_at ASC, rowid ASC',
        );
        $stmt->execute([$orderId]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function forRequest(string $requestId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_change_audit WHERE request_id = ? ORDER BY applied_at ASC, rowid ASC',
        );
        $stmt->execute([$requestId]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function recent(int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_change_audit ORDER BY applied_at DESC, rowid DESC LIMIT ?',
        );
        $stmt->execute([$limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function hasKey(string $idempotencyKey): bool
    {
        if ($idempotencyKey === '') {
            return false;
        }

        $stmt = $this->db->pdo->prepare('SELECT 1 FROM order_change_audit WHERE idempotency_key = ? LIMIT 1');
        $stmt->execute([$idempotencyKey]);

        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): OrderChangeAudit
    {
        return new OrderChangeAudit(
            auditId: (string) $row['audit_id'],
            orderId: (string) $row['order_id'],
            requestId: (string) $row['request_id'],
            field: ChangeField::from((string) $row['field']),
            before: (string) $row['before_value'],
            after: (string) $row['after_value'],
            actorType: (string) $row['actor_type'],
            actorId: (string) $row['actor_id'],
            approvedBy: (string) $row['approved_by'],
            approvalRef: (string) $row['approval_ref'],
            appliedAtMillis: (int) $row['applied_at'],
            result: AuditResult::from((string) $row['result']),
            error: (string) $row['error'],
            idempotencyKey: (string) ($row['idempotency_key'] ?? ''),
            correlationId: (string) ($row['correlation_id'] ?? ''),
        );
    }
}
