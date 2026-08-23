<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * How a rendered body will actually be billed.
 *
 * §7.4 requires the segment count and estimated cost to be logged, and §22 U15
 * records the open question this answers: the ten content elements the
 * awareness SMS must carry will not fit in one segment. Knowing by how much is
 * the difference between a cost estimate and a guess.
 */
final readonly class SegmentCount
{
    public function __construct(
        public int $segments,
        public int $characters,
        /** GSM-7 septets or UCS-2 code units, depending on encoding. */
        public int $units,
        public string $encoding,
        public int $unitsPerSegment,
    ) {
    }

    public function isSingleSegment(): bool
    {
        return $this->segments === 1;
    }

    public function describe(): string
    {
        return sprintf(
            '%d segment%s (%s, %d/%d units)',
            $this->segments,
            $this->segments === 1 ? '' : 's',
            $this->encoding,
            $this->units,
            $this->segments * $this->unitsPerSegment,
        );
    }
}
