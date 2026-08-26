<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\ExpectedReplyContext;

/**
 * The classification record (catalogue §9, DATA_MODEL.md §4.15).
 *
 * A description of what the customer appears to want. **It authorises nothing.**
 * Producing one has no side effects at all - that is what makes the separation
 * in §10 structural rather than a promise.
 *
 * `orderStateAtClassification` and `riskLevelAtClassification` are frozen
 * deliberately: the order will have moved on by the time anyone asks why this
 * was read the way it was, and a record that re-reads current state answers a
 * different question from the one being asked.
 */
final readonly class Classification
{
    /**
     * @param list<Intent> $intents always a list, ranked by conflict-resolution
     *        order - a message saying "wala ako bukas, pwede ba Saturday?" is
     *        two intents, and dropping either loses the actionable half
     * @param list<string> $matchedKeywords the exact dictionary entries that fired
     * @param list<string> $matchedPatterns pattern **identifiers**, never raw regex
     */
    public function __construct(
        public string $rawBody,
        public string $normalizedBody,
        public array $intents,
        public Intent $primaryIntent,
        public float $confidence,
        public ClassificationMethod $method,
        public array $matchedKeywords,
        public array $matchedPatterns,
        public ExtractedEntities $entities,
        public ExpectedReplyContext $expectedReplyContext,
        public LifecycleState $orderStateAtClassification,
        public RiskLevel $riskLevelAtClassification,
        public string $classifierVersion,
        public int $classifiedAtMillis,
        public bool $escalatedToHuman,
        public string $reasoning = '',
        /** @var array<string,mixed> */
        public array $contextEvaluated = [],
    ) {
    }

    public function has(Intent $intent): bool
    {
        return in_array($intent, $this->intents, true);
    }

    /** True when no automated consequential action may follow, whatever the confidence. */
    public function requiresHuman(): bool
    {
        return $this->escalatedToHuman
            || $this->primaryIntent->isMeta()
            || $this->primaryIntent->isHighStakes();
    }

    /** @return list<string> */
    public function intentValues(): array
    {
        return array_map(static fn (Intent $i): string => $i->value, $this->intents);
    }

    public function describe(): string
    {
        return sprintf(
            '%s (%.2f, %s%s)',
            $this->primaryIntent->value,
            $this->confidence,
            $this->method->value,
            count($this->intents) > 1 ? ', +' . (count($this->intents) - 1) . ' more' : '',
        );
    }
}
