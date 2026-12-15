<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Automation\Action;
use Rts\Domain\Automation\ActionResult;
use Rts\Domain\Automation\Automation;
use Rts\Domain\Automation\AutomationRun;
use Rts\Domain\Automation\AutomationTrigger;
use Rts\Domain\Automation\Condition;
use Rts\Domain\Automation\ConditionResult;
use Rts\Domain\Automation\RunOutcome;
use Rts\Domain\Repository\AutomationRepository;

final class PdoAutomationRepository implements AutomationRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(Automation $automation): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO automations (automation_id, name, description, enabled, trigger_name,
                conditions_json, actions_json, delay, priority, max_retries, retry_backoff,
                rate_limit_json, idempotency_key_template, version, created_at, updated_at, updated_by)
             VALUES (:id, :name, :description, :enabled, :trigger, :conditions, :actions, :delay,
                :priority, :retries, :backoff, :rate, :key_template, :version, :created, :updated, :by)
             ON CONFLICT(automation_id) DO UPDATE SET
                name = excluded.name,
                description = excluded.description,
                enabled = excluded.enabled,
                trigger_name = excluded.trigger_name,
                conditions_json = excluded.conditions_json,
                actions_json = excluded.actions_json,
                delay = excluded.delay,
                priority = excluded.priority,
                max_retries = excluded.max_retries,
                retry_backoff = excluded.retry_backoff,
                rate_limit_json = excluded.rate_limit_json,
                idempotency_key_template = excluded.idempotency_key_template,
                version = excluded.version,
                updated_at = excluded.updated_at,
                updated_by = excluded.updated_by',
        )->execute([
            'id' => $automation->automationId,
            'name' => $automation->name,
            'description' => $automation->description,
            'enabled' => $automation->enabled ? 1 : 0,
            'trigger' => $automation->trigger->value,
            'conditions' => json_encode(
                array_map(static fn (Condition $c): array => $c->toArray(), $automation->conditions),
                JSON_THROW_ON_ERROR,
            ),
            'actions' => json_encode(
                array_map(static fn (Action $a): array => $a->toArray(), $automation->actions),
                JSON_THROW_ON_ERROR,
            ),
            'delay' => $automation->delay,
            'priority' => $automation->priority,
            'retries' => $automation->maxRetries,
            'backoff' => $automation->retryBackoff,
            'rate' => json_encode($automation->rateLimit, JSON_THROW_ON_ERROR),
            'key_template' => $automation->idempotencyKeyTemplate,
            'version' => $automation->version,
            'created' => $automation->createdAtMillis,
            'updated' => $automation->updatedAtMillis,
            'by' => $automation->updatedBy,
        ]);
    }

    public function find(string $automationId): ?Automation
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM automations WHERE automation_id = ?');
        $stmt->execute([$automationId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function enabledFor(AutomationTrigger $trigger): array
    {
        // Priority then id, so the sequence is reproducible (§8.6.6).
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM automations
             WHERE trigger_name = ? AND enabled = 1
             ORDER BY priority ASC, automation_id ASC',
        );
        $stmt->execute([$trigger->value]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function delete(string $automationId): void
    {
        $this->db->pdo->prepare('DELETE FROM automations WHERE automation_id = ?')->execute([$automationId]);
    }

    public function all(): array
    {
        return array_map($this->hydrate(...), $this->db->pdo->query(
            'SELECT * FROM automations ORDER BY trigger_name, priority, automation_id',
        )->fetchAll());
    }

    public function recordRun(AutomationRun $run): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO automation_runs (run_id, automation_id, automation_version, trigger_name,
                order_id, source_event_id, idempotency_key, conditions_evaluated, condition_result,
                actions_attempted, outcome, error, started_at, finished_at, duration_ms, correlation_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        )->execute([
            $run->runId,
            $run->automationId,
            $run->automationVersion,
            $run->trigger->value,
            $run->orderId,
            $run->sourceEventId,
            $run->idempotencyKey,
            // PRESERVE_ZERO_FRACTION keeps 1250.0 from coming back as 1250.
            // An audit record that quietly changes the type of the value a
            // condition compared is lying about what was compared.
            json_encode(
                array_map(static fn (ConditionResult $r): array => $r->toArray(), $run->conditionResults),
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            ),
            $run->conditionsPassed ? 1 : 0,
            json_encode(
                array_map(static fn (ActionResult $r): array => $r->toArray(), $run->actionResults),
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            ),
            $run->outcome->value,
            $run->error,
            $run->startedAtMillis,
            $run->finishedAtMillis,
            $run->durationMillis(),
            $run->correlationId,
        ]);
    }

    /** @return array<string,array<string,int>> automation id => outcome => runs since the given time */
    public function outcomeCountsSince(int $sinceMillis): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT automation_id, outcome, COUNT(*) AS n FROM automation_runs WHERE started_at >= ? GROUP BY automation_id, outcome',
        );
        $stmt->execute([$sinceMillis]);
        $counts = [];
        foreach ($stmt->fetchAll() as $r) {
            $counts[(string) $r['automation_id']][(string) $r['outcome']] = (int) $r['n'];
        }

        return $counts;
    }

    public function hasRunWithKey(string $idempotencyKey): bool
    {
        // Only a run that actually executed claims a key. A SKIPPED_DUPLICATE
        // row records that a duplicate arrived; it must not itself become the
        // reason a later legitimate run is refused.
        $stmt = $this->db->pdo->prepare(
            "SELECT COUNT(*) AS n FROM automation_runs
             WHERE idempotency_key = ? AND outcome NOT IN ('SKIPPED_DUPLICATE', 'DRY_RUN')",
        );
        $stmt->execute([$idempotencyKey]);

        return (int) ($stmt->fetch()['n'] ?? 0) > 0;
    }

    public function runsForOrder(string $orderId, int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM automation_runs WHERE order_id = ? ORDER BY started_at DESC, rowid DESC LIMIT ?',
        );
        $stmt->execute([$orderId, $limit]);

        return array_map($this->hydrateRun(...), $stmt->fetchAll());
    }

    public function recentRuns(int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM automation_runs ORDER BY started_at DESC, rowid DESC LIMIT ?',
        );
        $stmt->execute([$limit]);

        return array_map($this->hydrateRun(...), $stmt->fetchAll());
    }

    private function hydrate(array $row): Automation
    {
        return new Automation(
            automationId: (string) $row['automation_id'],
            name: (string) $row['name'],
            description: (string) $row['description'],
            enabled: (bool) $row['enabled'],
            trigger: AutomationTrigger::from((string) $row['trigger_name']),
            conditions: array_map(
                static fn (array $c): Condition => Condition::fromArray($c),
                json_decode((string) $row['conditions_json'], true, 512, JSON_THROW_ON_ERROR) ?: [],
            ),
            actions: array_map(
                static fn (array $a): Action => Action::fromArray($a),
                json_decode((string) $row['actions_json'], true, 512, JSON_THROW_ON_ERROR) ?: [],
            ),
            delay: (string) $row['delay'],
            priority: (int) $row['priority'],
            maxRetries: (int) $row['max_retries'],
            retryBackoff: (string) $row['retry_backoff'],
            rateLimit: json_decode((string) $row['rate_limit_json'], true, 512, JSON_THROW_ON_ERROR) ?: [],
            idempotencyKeyTemplate: (string) $row['idempotency_key_template'],
            version: (int) $row['version'],
            createdAtMillis: (int) $row['created_at'],
            updatedAtMillis: (int) $row['updated_at'],
            updatedBy: (string) $row['updated_by'],
        );
    }

    private function hydrateRun(array $row): AutomationRun
    {
        $conditions = array_map(
            static fn (array $r): ConditionResult => new ConditionResult(
                (string) ($r['field'] ?? ''),
                (string) ($r['op'] ?? ''),
                $r['expected'] ?? null,
                $r['actual'] ?? null,
                (bool) ($r['passed'] ?? false),
                (string) ($r['note'] ?? ''),
            ),
            json_decode((string) $row['conditions_evaluated'], true, 512, JSON_THROW_ON_ERROR) ?: [],
        );

        $actions = array_map(
            static fn (array $r): ActionResult => new ActionResult(
                (string) ($r['type'] ?? ''),
                (bool) ($r['ok'] ?? false),
                (string) ($r['detail'] ?? ''),
                is_array($r['parameters'] ?? null) ? $r['parameters'] : [],
            ),
            json_decode((string) $row['actions_attempted'], true, 512, JSON_THROW_ON_ERROR) ?: [],
        );

        return new AutomationRun(
            runId: (string) $row['run_id'],
            automationId: (string) $row['automation_id'],
            automationVersion: (int) $row['automation_version'],
            trigger: AutomationTrigger::from((string) $row['trigger_name']),
            orderId: (string) $row['order_id'],
            sourceEventId: (string) $row['source_event_id'],
            idempotencyKey: (string) $row['idempotency_key'],
            conditionResults: array_values($conditions),
            conditionsPassed: (bool) $row['condition_result'],
            actionResults: array_values($actions),
            outcome: RunOutcome::from((string) $row['outcome']),
            error: (string) $row['error'],
            startedAtMillis: (int) $row['started_at'],
            finishedAtMillis: (int) $row['finished_at'],
            correlationId: (string) $row['correlation_id'],
        );
    }
}
