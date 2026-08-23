<?php

declare(strict_types=1);

namespace Rts\Domain\Task;

/**
 * Work queued for a human operator (CLAUDE.md §8.3 `CREATE_TASK`).
 *
 * Minimal on purpose. §11 defines the full intervention record - type, risk
 * level at creation, assignee, due date, actions taken, outcome - and that
 * belongs to the slice that builds interventions. A task here is the smaller
 * thing an automation can produce today: something a person needs to look at.
 */
final readonly class Task
{
    public function __construct(
        public string $taskId,
        public string $orderId,
        public string $summary,
        public string $detail,
        public string $priority,
        public int $createdAtMillis,
        public string $correlationId = '',
        public string $status = 'OPEN',
    ) {
    }
}
