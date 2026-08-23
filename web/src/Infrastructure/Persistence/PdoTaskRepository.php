<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Repository\TaskRepository;
use Rts\Domain\Task\Task;

final class PdoTaskRepository implements TaskRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(Task $task): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO tasks (task_id, order_id, summary, detail, priority, status, correlation_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(task_id) DO UPDATE SET status = excluded.status',
        )->execute([
            $task->taskId,
            $task->orderId,
            $task->summary,
            $task->detail,
            $task->priority,
            $task->status,
            $task->correlationId,
            $task->createdAtMillis,
        ]);
    }

    public function open(int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare(
            "SELECT * FROM tasks WHERE status = 'OPEN' ORDER BY created_at DESC LIMIT ?",
        );
        $stmt->execute([$limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function forOrder(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM tasks WHERE order_id = ? ORDER BY created_at DESC');
        $stmt->execute([$orderId]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function countOpen(): int
    {
        return (int) ($this->db->pdo->query("SELECT COUNT(*) AS n FROM tasks WHERE status = 'OPEN'")
            ->fetch()['n'] ?? 0);
    }

    private function hydrate(array $row): Task
    {
        return new Task(
            (string) $row['task_id'],
            (string) $row['order_id'],
            (string) $row['summary'],
            (string) $row['detail'],
            (string) $row['priority'],
            (int) $row['created_at'],
            (string) $row['correlation_id'],
            (string) $row['status'],
        );
    }
}
