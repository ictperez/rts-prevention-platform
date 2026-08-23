<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/** How a run ended (DATA_MODEL.md §4.18). */
enum RunOutcome: string
{
    case SUCCESS = 'SUCCESS';
    case PARTIAL = 'PARTIAL';
    case FAILED = 'FAILED';
    /** Seen before. **Recorded**, never silently dropped (§8.6.1). */
    case SKIPPED_DUPLICATE = 'SKIPPED_DUPLICATE';
    case SKIPPED_CONDITIONS = 'SKIPPED_CONDITIONS';
    /** Reserved: rate limiting is stored but not yet enforced. */
    case SKIPPED_RATE_LIMIT = 'SKIPPED_RATE_LIMIT';
    /** Evaluated against a real order; nothing executed (§8.7). */
    case DRY_RUN = 'DRY_RUN';

    public function executedAnything(): bool
    {
        return in_array($this, [self::SUCCESS, self::PARTIAL, self::FAILED], true);
    }
}
