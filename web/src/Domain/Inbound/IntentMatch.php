<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * One rule firing on one message.
 *
 * Carries the matched text because "longest and most specific match wins"
 * (§4.1.2) is decided on length, and carries the rule id because §12 requires a
 * classification to stay explainable after the dictionary that produced it has
 * been retuned.
 */
final readonly class IntentMatch
{
    public function __construct(
        public Intent $intent,
        public string $ruleId,
        public MatchType $type,
        public string $matchedText,
        public int $layer,
        public bool $contextDependent = false,
        public bool $weak = false,
        public bool $wholeMessage = false,
    ) {
    }

    public static function from(Rule $rule, string $matchedText, bool $wholeMessage): self
    {
        return new self(
            $rule->intent,
            $rule->ruleId,
            $rule->type,
            $matchedText,
            $rule->layer,
            $rule->contextDependent,
            $rule->weak,
            $wholeMessage,
        );
    }

    public function method(): ClassificationMethod
    {
        return $this->type->method();
    }

    /**
     * The base confidence for this kind of match (catalogue §8).
     *
     * An exact keyword that *is* the whole message reads more reliably than the
     * same keyword buried in a longer one - there is simply less room for the
     * surrounding words to have changed its meaning.
     */
    public function baseConfidence(): float
    {
        if ($this->layer === 0 && $this->type !== MatchType::PATTERN) {
            return 1.00;
        }

        return match ($this->type) {
            MatchType::EXACT => $this->wholeMessage ? 0.95 : 0.85,
            MatchType::PHRASE => $this->wholeMessage ? 0.95 : 0.85,
            MatchType::PATTERN => 0.75,
        };
    }
}
