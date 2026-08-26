<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use PDO;
use Rts\Domain\Intervention\InterventionStatus;
use Rts\Domain\Intervention\InterventionType;
use Rts\Domain\Intervention\RtsIntervention;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Repository\InterventionRepository;

final class PdoInterventionRepository implements InterventionRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(RtsIntervention $i): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO rts_interventions (
                intervention_id, order_id, customer_id, type, trigger_reasons,
                risk_level_at_creation, risk_score_at_creation, order_state_at_creation,
                status, assignee, due_at, actions_taken, outcome, resolved_at, resolved_by,
                order_terminal_state, notes, correlation_id, idempotency_key, source_ref,
                classification_intent, requires_human_approval, created_at
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(intervention_id) DO UPDATE SET
                status = excluded.status,
                assignee = excluded.assignee,
                due_at = excluded.due_at,
                actions_taken = excluded.actions_taken,
                outcome = excluded.outcome,
                resolved_at = excluded.resolved_at,
                resolved_by = excluded.resolved_by,
                order_terminal_state = excluded.order_terminal_state,
                notes = excluded.notes',
        )->execute([
            $i->interventionId,
            $i->orderId,
            $i->customerId,
            $i->type->value,
            json_encode($i->triggerReasons),
            $i->riskLevelAtCreation->value,
            $i->riskScoreAtCreation,
            $i->orderStateAtCreation->value,
            $i->status->value,
            $i->assignee,
            $i->dueAtMillis,
            json_encode($i->actionsTaken),
            $i->outcome,
            $i->resolvedAtMillis,
            $i->resolvedBy,
            $i->orderTerminalState?->value,
            $i->notes,
            $i->correlationId,
            // An empty key must not collide with another empty key under the
            // unique index, so absence is stored as NULL rather than ''.
            $i->idempotencyKey !== '' ? $i->idempotencyKey : null,
            $i->sourceRef,
            $i->classificationIntent,
            $i->requiresHumanApproval ? 1 : 0,
            $i->createdAtMillis,
        ]);
    }

    public function find(string $interventionId): ?RtsIntervention
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM rts_interventions WHERE intervention_id = ?');
        $stmt->execute([$interventionId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function queue(int $limit = 100): array
    {
        // Most urgent first: risk level at creation, then oldest. An
        // intervention nobody works is not an intervention, so when there are
        // more than there is time for, this ordering decides which get worked.
        $stmt = $this->db->pdo->prepare(
            "SELECT * FROM rts_interventions
             WHERE status IN ('OPEN','IN_PROGRESS')
             ORDER BY CASE risk_level_at_creation
                        WHEN 'CRITICAL' THEN 0 WHEN 'HIGH' THEN 1 WHEN 'MEDIUM' THEN 2
                        WHEN 'LOW' THEN 3 ELSE 4 END,
                      created_at ASC
             LIMIT ?",
        );
        $stmt->execute([$limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function forOrder(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM rts_interventions WHERE order_id = ? ORDER BY created_at DESC',
        );
        $stmt->execute([$orderId]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function all(int $limit = 200): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM rts_interventions ORDER BY created_at DESC LIMIT ?');
        $stmt->execute([$limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function hasWithIdempotencyKey(string $key): bool
    {
        if ($key === '') {
            return false;
        }

        $stmt = $this->db->pdo->prepare('SELECT 1 FROM rts_interventions WHERE idempotency_key = ? LIMIT 1');
        $stmt->execute([$key]);

        return $stmt->fetchColumn() !== false;
    }

    public function countsByStatus(): array
    {
        $counts = [];
        foreach ($this->db->pdo->query('SELECT status, COUNT(*) AS n FROM rts_interventions GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): RtsIntervention
    {
        return new RtsIntervention(
            interventionId: (string) $row['intervention_id'],
            orderId: (string) $row['order_id'],
            customerId: (string) $row['customer_id'],
            type: InterventionType::from((string) $row['type']),
            triggerReasons: $this->decodeList($row['trigger_reasons']),
            riskLevelAtCreation: RiskLevel::parse((string) $row['risk_level_at_creation']),
            riskScoreAtCreation: (float) $row['risk_score_at_creation'],
            orderStateAtCreation: LifecycleState::parse((string) $row['order_state_at_creation']),
            createdAtMillis: (int) $row['created_at'],
            status: InterventionStatus::from((string) $row['status']),
            assignee: $row['assignee'] !== null ? (string) $row['assignee'] : null,
            dueAtMillis: $row['due_at'] !== null ? (int) $row['due_at'] : null,
            actionsTaken: $this->decodeList($row['actions_taken']),
            outcome: (string) $row['outcome'],
            resolvedAtMillis: $row['resolved_at'] !== null ? (int) $row['resolved_at'] : null,
            resolvedBy: $row['resolved_by'] !== null ? (string) $row['resolved_by'] : null,
            orderTerminalState: $row['order_terminal_state'] !== null
                ? LifecycleState::parse((string) $row['order_terminal_state'])
                : null,
            notes: (string) $row['notes'],
            correlationId: (string) ($row['correlation_id'] ?? ''),
            idempotencyKey: (string) ($row['idempotency_key'] ?? ''),
            sourceRef: $row['source_ref'] !== null ? (string) $row['source_ref'] : null,
            classificationIntent: $row['classification_intent'] !== null
                ? (string) $row['classification_intent']
                : null,
            requiresHumanApproval: (int) $row['requires_human_approval'] === 1,
        );
    }

    /** @return array<int,mixed> */
    private function decodeList(mixed $json): array
    {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
