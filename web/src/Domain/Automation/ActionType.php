<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/**
 * The declarative action set (CLAUDE.md §8.3).
 *
 * An action **describes intent**; a dedicated executor performs it. Nothing in
 * this enum does anything - which is what lets the same automation be evaluated
 * against a real order with a dry-run executor that performs nothing at all.
 *
 * Three of the six are executable in this slice. The other three depend on
 * machinery that does not exist yet, and an executor that quietly ignored them
 * would be worse than one that refuses: an administrator would configure an
 * intervention that never happens and have no way to tell.
 */
enum ActionType: string
{
    case SEND_SMS = 'SEND_SMS';
    case CREATE_TASK = 'CREATE_TASK';
    case LOG_EVENT = 'LOG_EVENT';

    /** Needs the review-token service - slice 6. */
    case CREATE_REVIEW_LINK = 'CREATE_REVIEW_LINK';
    /** Needs the intervention model - slice 5. */
    case CREATE_RTS_INTERVENTION = 'CREATE_RTS_INTERVENTION';
    /** Needs the AI tool surface - phase 7, and AI_ALLOW_ACTIONS. */
    case CREATE_AI_TASK = 'CREATE_AI_TASK';

    public function isExecutable(): bool
    {
        return in_array($this, [self::SEND_SMS, self::CREATE_TASK, self::LOG_EVENT], true);
    }

    public function unavailableReason(): string
    {
        return match ($this) {
            self::CREATE_REVIEW_LINK => 'review tokens do not exist yet (slice 6)',
            self::CREATE_RTS_INTERVENTION => 'interventions do not exist yet (slice 5)',
            self::CREATE_AI_TASK => 'the AI tool surface does not exist yet (phase 7)',
            default => '',
        };
    }

    public static function parse(?string $value): ?self
    {
        return self::tryFrom((string) $value);
    }
}
