<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/**
 * The operators a condition may use (CLAUDE.md §8.5).
 *
 * A closed set, deliberately. An administrator configures **data**, never an
 * expression: there is no "evaluate this string", no callback, no code path
 * from configuration to execution. That is the whole reason conditions are
 * shaped this way, and it is why `matches` is the only operator that touches a
 * regular expression - anchored and length-bounded, below.
 */
enum ConditionOperator: string
{
    case EQ = 'eq';
    case NEQ = 'neq';
    case GT = 'gt';
    case GTE = 'gte';
    case LT = 'lt';
    case LTE = 'lte';
    case IN = 'in';
    case NOT_IN = 'not_in';
    case EXISTS = 'exists';
    case NOT_EXISTS = 'not_exists';
    /** Anchored and length-bounded. Never a raw pattern from configuration. */
    case MATCHES = 'matches';

    /** Unknown operator → null, so the caller can fail closed and log it. */
    public static function parse(?string $value): ?self
    {
        return self::tryFrom((string) $value);
    }

    /** These two ask about presence, so a missing field is not a failure. */
    public function testsPresence(): bool
    {
        return $this === self::EXISTS || $this === self::NOT_EXISTS;
    }
}
