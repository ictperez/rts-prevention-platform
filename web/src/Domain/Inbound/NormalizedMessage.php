<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * A message and the derived form used to match it.
 *
 * **Both, always.** The raw body is what an operator reads when a
 * classification turns out to be wrong, and normalization rules change - so the
 * normalized form is derived and recomputable while the original never moves
 * (catalogue §3, step 8).
 */
final readonly class NormalizedMessage
{
    public function __construct(
        public string $raw,
        public string $normalized,
    ) {
    }

    /**
     * Nothing here to classify.
     *
     * "Empty **or symbols only**" - collision register row 15. A message of
     * bare punctuation carries no intent, and guessing one from it would be
     * exactly the invention the register exists to prevent.
     */
    public function isEmpty(): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', $this->normalized) !== 1;
    }

    public function length(): int
    {
        return mb_strlen($this->raw);
    }
}
