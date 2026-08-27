<?php

declare(strict_types=1);

namespace Rts\Domain\Change;

/**
 * Who is allowed to approve a change (DATA_MODEL.md §4.8 `review_route`).
 *
 * `AI_SAFE` does **not** mean "approved automatically". It marks a field §6.5
 * lists as eligible for AI safe-correction *later*, and §18.4.3 is explicit
 * that "safe correction" is a whitelist a human configures, never a judgement
 * the AI makes. With no AI tool surface built and `AI_ALLOW_ACTIONS` closed,
 * both routes lead to the same place in this slice: a person.
 */
enum ReviewRoute: string
{
    case AI_SAFE = 'AI_SAFE';
    case HUMAN = 'HUMAN';

    /**
     * Whether a human must approve this, given the AI gate.
     *
     * Fails closed: with the gate shut - which is its default and its state
     * throughout this slice - **everything** needs a human.
     */
    public function requiresHuman(bool $aiActionsAllowed): bool
    {
        return $this === self::HUMAN || !$aiActionsAllowed;
    }
}
