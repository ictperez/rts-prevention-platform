<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * One dictionary entry.
 *
 * Data, not code. §12 requires the dictionaries to be configuration - versioned,
 * attributable, editable without a deploy - for the same reason automations are:
 * a past classification must stay explainable, and Filipino usage shifts.
 *
 * `ruleId` is what gets stored on a classification, never the raw regex. A
 * pattern rewritten during tuning would otherwise make every historical record
 * that cites it unreadable.
 */
final readonly class Rule
{
    /**
     * @param bool $contextDependent the match hands off to Layer 3 rather than
     *        resolving (§4.1.4) - `YES` means nothing until the platform knows
     *        what it last asked
     * @param bool $weak reduced-confidence terms (§5.1): `SALAMAT` and `OK`
     *        alone need a confirmation context or they resolve to OTHER
     */
    public function __construct(
        public string $ruleId,
        public Intent $intent,
        public MatchType $type,
        public string $value,
        public int $layer = 1,
        public bool $contextDependent = false,
        public bool $weak = false,
        /** Staff-added (2026-12-15): letters held down ("DUTYYY") match one. The value is stored that way. */
        public bool $stretchy = false,
    ) {
    }

    /** "DUTYYY" -> "DUTY": what a stretchy rule compares. */
    public static function unstretch(string $text): string
    {
        return (string) preg_replace('/(\p{L})\1+/u', '$1', $text);
    }

    /**
     * Tries this rule against a normalized message.
     *
     * Returns the matched text, or null. The matched text - not a boolean - is
     * what makes "longest match wins" (§4.1.2) computable.
     */
    public function match(string $normalized): ?string
    {
        if ($this->stretchy) {
            $normalized = self::unstretch($normalized);
        }

        return match ($this->type) {
            MatchType::EXACT => $this->matchExact($normalized),
            MatchType::PHRASE => $this->matchPhrase($normalized),
            MatchType::PATTERN => $this->matchPattern($normalized),
        };
    }

    private function matchExact(string $normalized): ?string
    {
        // Trailing punctuation is stripped for comparison so "CANCEL." is the
        // same whole message as "CANCEL". Nothing else is - an exact rule that
        // tolerated extra words would stop being exact, and OPT_OUT depends on
        // exactly that strictness (§5.11).
        $stripped = rtrim($normalized, ' .!?,');

        return $stripped === $this->value ? $this->value : null;
    }

    private function matchPhrase(string $normalized): ?string
    {
        // Whole-phrase, bounded by non-word characters or the ends of the
        // message. Substring containment is what makes WALA PA look like
        // CUSTOMER_UNAVAILABLE (register row 8), so it is not used.
        $quoted = preg_quote($this->value, '/');

        return preg_match('/(?<![\p{L}\p{N}])' . $quoted . '(?![\p{L}\p{N}])/u', $normalized) === 1
            ? $this->value
            : null;
    }

    private function matchPattern(string $normalized): ?string
    {
        // Length-bounded: an unbounded regex over attacker-supplied text is a
        // denial-of-service waiting to be discovered (CLAUDE.md §8.5's
        // "anchored, length-bounded" rule, applied to inbound too).
        if (strlen($normalized) > 640) {
            $normalized = substr($normalized, 0, 640);
        }

        return preg_match($this->value, $normalized, $m) === 1 ? ($m[0] === '' ? $this->value : $m[0]) : null;
    }
}
