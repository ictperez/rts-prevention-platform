<?php

declare(strict_types=1);

namespace Rts\Domain\Risk;

use Rts\Domain\Order\RiskLevel;

/**
 * A score and, inseparably, the reasons for it.
 *
 * The two are never stored apart. A score with no reasons cannot be acted on by
 * an operator, cannot be tuned, and cannot be defended in a dispute - which is
 * the whole argument in §10.1 against an opaque model.
 */
final readonly class RiskAssessment
{
    /**
     * @param list<array{code:string,points:float,explain:string,detail?:string}> $reasons
     * @param list<string> $clearedCodes signals cancelled by a resolving signal
     */
    public function __construct(
        public float $score,
        public RiskLevel $level,
        public array $reasons,
        public array $clearedCodes,
        public string $modelVersion,
        public int $computedAtMillis,
    ) {
    }

    /** Plain-language lines an operator can act on, strongest first. */
    public function explanations(): array
    {
        return array_map(static fn (array $r): string => $r['explain'], $this->reasons);
    }

    public function hasReason(ReasonCode $code): bool
    {
        foreach ($this->reasons as $reason) {
            if ($reason['code'] === $code->value) {
                return true;
            }
        }

        return false;
    }
}
