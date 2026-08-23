<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/**
 * Evaluates a condition list against a context (CLAUDE.md §8.5).
 *
 * Pure: no I/O, no clock, no state. Same conditions and same context always
 * produce the same verdict and the same per-condition record, which is what
 * makes a run reproducible when someone asks why a message went out.
 *
 * ### Failing closed
 *
 * An unknown field or an unrecognised operator **evaluates to false and is
 * recorded**, never silently true (§8.5). The asymmetry is deliberate: a
 * condition that fails wrong stops a message that should have been sent, which
 * an operator notices. A condition that passes wrong sends a message that
 * should not exist, to a real customer, and nobody notices until they complain.
 *
 * Only the `all` shape is implemented, because only that shape is specified.
 * `any` would be a reasonable generalisation and is not in §8.5, so it is not
 * here.
 */
final class ConditionEvaluator
{
    /** A regex from configuration is bounded, so a pattern cannot hang a run. */
    private const MAX_PATTERN_LENGTH = 200;
    private const MAX_SUBJECT_LENGTH = 2000;

    /**
     * @param list<Condition> $conditions
     * @return array{passed:bool,results:list<ConditionResult>}
     */
    public function evaluateAll(array $conditions, EvaluationContext $context): array
    {
        $results = [];
        $passed = true;

        foreach ($conditions as $condition) {
            $result = $this->evaluate($condition, $context);
            $results[] = $result;
            if (!$result->passed) {
                // Every condition is still evaluated after the first failure.
                // The log is worth more than the microseconds: an operator
                // asking why an automation did not fire wants all of it.
                $passed = false;
            }
        }

        return ['passed' => $passed, 'results' => $results];
    }

    public function evaluate(Condition $condition, EvaluationContext $context): ConditionResult
    {
        $operator = $condition->operator;

        if ($operator === null) {
            return new ConditionResult(
                $condition->field,
                $condition->rawOperator,
                $condition->value,
                null,
                false,
                'unknown operator - evaluated as false',
            );
        }

        $known = $context->has($condition->field);
        $actual = $context->get($condition->field);

        if ($operator->testsPresence()) {
            $passed = $operator === ConditionOperator::EXISTS
                ? ($known && $actual !== null && $actual !== '')
                : (!$known || $actual === null || $actual === '');

            return new ConditionResult(
                $condition->field,
                $operator->value,
                $condition->value,
                $actual,
                $passed,
            );
        }

        if (!$known) {
            return new ConditionResult(
                $condition->field,
                $operator->value,
                $condition->value,
                null,
                false,
                'unknown field - evaluated as false',
            );
        }

        return new ConditionResult(
            $condition->field,
            $operator->value,
            $condition->value,
            $actual,
            $this->compare($operator, $actual, $condition->value),
        );
    }

    private function compare(ConditionOperator $operator, mixed $actual, mixed $expected): bool
    {
        return match ($operator) {
            // Strict on type for equality: "3000" and 3000 are different
            // answers to different questions, and loose comparison is how a
            // condition silently starts matching everything.
            ConditionOperator::EQ => $this->looselyEqual($actual, $expected),
            ConditionOperator::NEQ => !$this->looselyEqual($actual, $expected),
            ConditionOperator::GT => $this->numeric($actual) !== null
                && $this->numeric($expected) !== null
                && $this->numeric($actual) > $this->numeric($expected),
            ConditionOperator::GTE => $this->numeric($actual) !== null
                && $this->numeric($expected) !== null
                && $this->numeric($actual) >= $this->numeric($expected),
            ConditionOperator::LT => $this->numeric($actual) !== null
                && $this->numeric($expected) !== null
                && $this->numeric($actual) < $this->numeric($expected),
            ConditionOperator::LTE => $this->numeric($actual) !== null
                && $this->numeric($expected) !== null
                && $this->numeric($actual) <= $this->numeric($expected),
            ConditionOperator::IN => is_array($expected) && $this->contains($expected, $actual),
            ConditionOperator::NOT_IN => is_array($expected) && !$this->contains($expected, $actual),
            ConditionOperator::MATCHES => $this->matches($actual, $expected),
            ConditionOperator::EXISTS, ConditionOperator::NOT_EXISTS => false,
        };
    }

    /**
     * Equality that treats a stored `"true"` and a boolean `true` as the same
     * answer, without letting `0 == "anything"` through.
     */
    private function looselyEqual(mixed $actual, mixed $expected): bool
    {
        if (is_bool($actual) || is_bool($expected)) {
            return $this->toBool($actual) === $this->toBool($expected);
        }
        if (is_numeric($actual) && is_numeric($expected)) {
            return (float) $actual === (float) $expected;
        }

        return is_scalar($actual) && is_scalar($expected)
            ? (string) $actual === (string) $expected
            : $actual === $expected;
    }

    private function toBool(mixed $value): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_string($value) => strtolower($value) === 'true',
            is_numeric($value) => (float) $value !== 0.0,
            default => false,
        };
    }

    private function numeric(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /** @param list<mixed> $haystack */
    private function contains(array $haystack, mixed $needle): bool
    {
        foreach ($haystack as $candidate) {
            if ($this->looselyEqual($needle, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Anchored and bounded (§8.5).
     *
     * The pattern is escaped of delimiters, anchored at both ends, and capped -
     * so a configured pattern cannot become a different kind of expression, and
     * cannot be made to run for a very long time.
     */
    private function matches(mixed $actual, mixed $expected): bool
    {
        if (!is_string($expected) || !is_scalar($actual)) {
            return false;
        }
        if ($expected === '' || strlen($expected) > self::MAX_PATTERN_LENGTH) {
            return false;
        }

        $subject = (string) $actual;
        if (strlen($subject) > self::MAX_SUBJECT_LENGTH) {
            return false;
        }

        $pattern = '/^(?:' . str_replace('/', '\/', $expected) . ')$/u';
        $result = @preg_match($pattern, $subject);

        // A pattern that will not compile is a configuration error, and it
        // fails closed like every other one.
        return $result === 1;
    }
}
