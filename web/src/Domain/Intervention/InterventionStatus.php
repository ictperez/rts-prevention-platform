<?php

declare(strict_types=1);

namespace Rts\Domain\Intervention;

/** The intervention lifecycle (CLAUDE.md §11.1, DATA_MODEL.md §4.21). */
enum InterventionStatus: string
{
    case OPEN = 'OPEN';
    case IN_PROGRESS = 'IN_PROGRESS';
    case RESOLVED = 'RESOLVED';
    case FAILED = 'FAILED';
    case EXPIRED = 'EXPIRED';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::RESOLVED, self::FAILED, self::EXPIRED => true,
            default => false,
        };
    }

    /** Still in the queue - what an operator's work list is made of. */
    public function isOpen(): bool
    {
        return !$this->isTerminal();
    }

    /**
     * Whether this transition is allowed.
     *
     * Terminal is terminal. Re-opening a resolved intervention would make the
     * outcome record - the thing §11.3 exists to feed back into weight
     * calibration - mean two different things at two different times.
     */
    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return false;
        }

        return match ($this) {
            self::OPEN => true,
            self::IN_PROGRESS => $next !== self::OPEN,
            default => false,
        };
    }
}
