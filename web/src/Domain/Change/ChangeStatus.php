<?php

declare(strict_types=1);

namespace Rts\Domain\Change;

/**
 * A change request's lifecycle (DATA_MODEL.md §4.8).
 *
 * `PENDING → APPROVED → APPLIED` is the only path to a changed order, and each
 * arrow is a separate, audited act. Collapsing any two of them would be the
 * whole failure this slice exists to prevent: a customer's text becoming an
 * order mutation with nobody in between.
 */
enum ChangeStatus: string
{
    case PENDING = 'PENDING';
    case APPROVED = 'APPROVED';
    case REJECTED = 'REJECTED';
    case APPLIED = 'APPLIED';
    case FAILED = 'FAILED';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::REJECTED, self::APPLIED => true,
            default => false,
        };
    }

    public function isOpen(): bool
    {
        return match ($this) {
            self::PENDING, self::APPROVED, self::FAILED => true,
            default => false,
        };
    }

    /**
     * Legal transitions.
     *
     * `FAILED → APPLIED` is allowed: a write that failed because a gate was
     * closed or a dependency was down should be retryable once the cause is
     * fixed, and forcing an operator to re-approve would lose the approval that
     * was already given.
     *
     * `APPLIED` is terminal. Re-applying would write a second audit row whose
     * `before` value is the value the first row already produced, and the
     * history would then describe a change nobody made.
     */
    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return false;
        }

        return match ($this) {
            self::PENDING => in_array($next, [self::APPROVED, self::REJECTED], true),
            self::APPROVED => in_array($next, [self::APPLIED, self::FAILED, self::REJECTED], true),
            self::FAILED => in_array($next, [self::APPLIED, self::REJECTED], true),
            self::REJECTED, self::APPLIED => false,
        };
    }
}
