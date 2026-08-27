<?php

declare(strict_types=1);

namespace Rts\Domain\Change;

/**
 * How an attempted change ended (DATA_MODEL.md §4.9).
 *
 * > `SKIPPED_GATE` is a **first-class result**: when `PANCAKE_ALLOW_WRITES` is
 * > closed, the intended change is still recorded. The audit trail shows what
 * > *would* have happened, which is exactly what you need when opening the gate
 * > later.
 */
enum AuditResult: string
{
    case SUCCESS = 'SUCCESS';
    case FAILED = 'FAILED';
    case SKIPPED_GATE = 'SKIPPED_GATE';

    /** True where the platform's own copy of the order now carries the new value. */
    public function changedTheOrder(): bool
    {
        return $this === self::SUCCESS;
    }
}
