<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/**
 * One condition, with what it was compared against and how it came out.
 *
 * DATA_MODEL.md §4.18 is explicit that a run stores each condition **with its
 * result**, not just the verdict: without it, "why did this customer get this
 * message?" is unanswerable, and that question is asked precisely when
 * something has gone wrong.
 */
final readonly class ConditionResult
{
    public function __construct(
        public string $field,
        public string $operator,
        public mixed $expected,
        public mixed $actual,
        public bool $passed,
        public string $note = '',
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'op' => $this->operator,
            'expected' => $this->expected,
            'actual' => $this->actual,
            'passed' => $this->passed,
            'note' => $this->note,
        ];
    }

    public function describe(): string
    {
        return sprintf(
            '%s %s %s (actual %s) → %s%s',
            $this->field,
            $this->operator,
            Condition::format($this->expected),
            Condition::format($this->actual),
            $this->passed ? 'PASS' : 'FAIL',
            $this->note !== '' ? ' (' . $this->note . ')' : '',
        );
    }
}
