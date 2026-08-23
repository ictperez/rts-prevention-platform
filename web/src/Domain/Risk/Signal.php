<?php

declare(strict_types=1);

namespace Rts\Domain\Risk;

/**
 * One observed fact, with when it was observed.
 *
 * The timestamp is not decoration: old signals lose weight (§10.5.5). A failed
 * attempt three weeks ago on a since-rescheduled order should not still be
 * dominating the score.
 */
final readonly class Signal
{
    public function __construct(
        public ReasonCode $code,
        public int $observedAtMillis,
        public string $detail = '',
    ) {
    }
}
