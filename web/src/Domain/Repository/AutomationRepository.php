<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Automation\Automation;
use Rts\Domain\Automation\AutomationRun;
use Rts\Domain\Automation\AutomationTrigger;

interface AutomationRepository
{
    public function save(Automation $automation): void;

    public function find(string $automationId): ?Automation;

    /**
     * Enabled automations for a trigger, in execution order.
     *
     * Ordered by priority then automation id (§8.6.6), so the same trigger
     * always runs the same automations in the same sequence - a run that
     * depended on row order would not be reproducible.
     *
     * @return list<Automation>
     */
    public function enabledFor(AutomationTrigger $trigger): array;

    /** Removes an automation; its past runs stay in the log. */
    public function delete(string $automationId): void;

    /** @return list<Automation> */
    public function all(): array;

    public function recordRun(AutomationRun $run): void;

    /** True when this idempotency key has already been recorded (§8.6.1). */
    public function hasRunWithKey(string $idempotencyKey): bool;

    /** @return list<AutomationRun> newest first */
    public function runsForOrder(string $orderId, int $limit = 100): array;

    /** @return list<AutomationRun> newest first */
    public function recentRuns(int $limit = 100): array;
}
