<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Task\Task;

interface TaskRepository
{
    public function save(Task $task): void;

    /** @return list<Task> newest first */
    public function open(int $limit = 100): array;

    /** @return list<Task> */
    public function forOrder(string $orderId): array;

    public function countOpen(): int;
}
