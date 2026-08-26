<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * The catalogue's notation, made explicit (§5).
 *
 * `=` exact whole-message · `~` contains as a whole phrase · `/…/` anchored
 * regex. The distinction is not cosmetic: `WALA PA` matched as a substring
 * would fire `CUSTOMER_UNAVAILABLE` from the word `WALA` inside it, which is
 * collision-register row 8.
 */
enum MatchType: string
{
    case EXACT = 'EXACT';
    case PHRASE = 'PHRASE';
    case PATTERN = 'PATTERN';

    public function method(): ClassificationMethod
    {
        return $this === self::PATTERN ? ClassificationMethod::PATTERN : ClassificationMethod::KEYWORD;
    }
}
