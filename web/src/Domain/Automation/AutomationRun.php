<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/**
 * The execution log for one run (DATA_MODEL.md §4.18, CLAUDE.md §8.6.5).
 *
 * Append-only. It records the conditions **with their results**, not just the
 * verdict, because the question this table exists to answer is "why did this
 * customer get this message?" - and that question is only ever asked when
 * something has gone wrong, long after the run.
 */
final readonly class AutomationRun
{
    /**
     * @param list<ConditionResult> $conditionResults
     * @param list<ActionResult> $actionResults
     */
    public function __construct(
        public string $runId,
        public string $automationId,
        public int $automationVersion,
        public AutomationTrigger $trigger,
        public string $orderId,
        public string $sourceEventId,
        public string $idempotencyKey,
        public array $conditionResults,
        public bool $conditionsPassed,
        public array $actionResults,
        public RunOutcome $outcome,
        public string $error,
        public int $startedAtMillis,
        public int $finishedAtMillis,
        public string $correlationId,
    ) {
    }

    public function durationMillis(): int
    {
        return max(0, $this->finishedAtMillis - $this->startedAtMillis);
    }

    /** A one-line summary for the operator's screen. */
    public function describe(): string
    {
        return sprintf(
            '%s %s → %s (%d condition%s, %d action%s)',
            $this->automationId,
            $this->trigger->value,
            $this->outcome->value,
            count($this->conditionResults),
            count($this->conditionResults) === 1 ? '' : 's',
            count($this->actionResults),
            count($this->actionResults) === 1 ? '' : 's',
        );
    }
}
