<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * Transactional or promotional (CLAUDE.md §7.3, §13.3.2).
 *
 * Mandatory on every template, because the consent rules differ: promotional
 * sends require marketing consent, which is never inferred from a purchase.
 * Slice 3 sends only transactional messages; the classification exists now so
 * that the send path has something to check when promotional ones appear.
 */
enum MessageClass: string
{
    case TRANSACTIONAL = 'TRANSACTIONAL';
    case PROMOTIONAL = 'PROMOTIONAL';

    public function requiresMarketingConsent(): bool
    {
        return $this === self::PROMOTIONAL;
    }
}
