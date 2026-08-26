<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

use Rts\Domain\Template\ExpectedReplyContext;

/**
 * Deterministic inbound classification (INBOUND_SMS_INTENT_CATALOG.md §4-§8).
 *
 * **Pure.** No I/O, no clock, no randomness, no repository - a classification
 * is a description, and producing one must not be able to change anything. That
 * is what makes "classification is not authorization" (§10) a property of the
 * code rather than a rule someone has to remember.
 *
 * The layers run in a fixed order, and the order is a safety property:
 *
 *  - **Layer 0** resolves `OPT_OUT` and `DID_NOT_ORDER` and nothing may
 *    override them. One is a compliance obligation that cannot wait for a
 *    model or a provider; the other is the highest-value RTS signal there is,
 *    because a missed one ships a parcel that was always coming back.
 *  - **Layer 1/2** are the keyword and pattern dictionaries, longest match
 *    first.
 *  - **Layer 3** resolves what the deterministic layers could only mark as
 *    context-dependent. `YES` means nothing until this runs.
 *
 * There is no Layer 4 here. An AI classifier is a later phase, and §4.1.1
 * requires that Layers 0-3 never depend on one existing.
 */
final class Classifier
{
    /** §8 thresholds. Configuration in spirit; the values are the catalogue's. */
    public const THRESHOLD_AUTOMATED = 0.90;
    public const THRESHOLD_LOW_RISK = 0.70;
    public const THRESHOLD_HUMAN_REVIEW = 0.50;

    /** Negators that suppress a nearby cancel term (register row 3). */
    private const NEGATORS = ['DONT', "DON'T", 'DO', 'NOT', 'WAG', 'HUWAG', 'DI', 'HINDI', 'AYAW'];

    /** Quantity and partial modifiers that force human review (register row 7). */
    private const PARTIAL_MODIFIERS = ['ISA', 'ISANG', 'YUNG ISA', 'ONE', 'ONLY', 'LANG', 'PARTIAL', 'IBA'];

    private readonly IntentDictionary $dictionary;

    private readonly Normalizer $normalizer;

    public function __construct(?IntentDictionary $dictionary = null, ?Normalizer $normalizer = null)
    {
        // The dictionaries are configuration (§12), so they are injectable -
        // a tuning pass replaces the data, not this class.
        $this->dictionary = $dictionary ?? IntentDictionary::default();
        $this->normalizer = $normalizer ?? new Normalizer();
    }

    public function classify(string $rawBody, ClassificationContext $context): Classification
    {
        $message = $this->normalizer->normalize($rawBody);

        // Register row 15: empty or symbols only is UNKNOWN. Not a guess, not
        // OTHER - there is nothing here to have understood.
        if ($message->isEmpty()) {
            return $this->result(
                $message,
                [Intent::UNKNOWN],
                Intent::UNKNOWN,
                0.0,
                ClassificationMethod::KEYWORD,
                [],
                [],
                new ExtractedEntities(),
                $context,
                true,
                'the message contains no words to classify',
            );
        }

        $layerZero = $this->matchLayerZero($message->normalized);
        if ($layerZero !== null) {
            return $this->fromLayerZero($message, $layerZero, $context);
        }

        $matches = $this->matchOrdinary($message->normalized);

        return $this->resolve($message, $matches, $context);
    }

    // ---------------------------------------------------------------- layer 0

    /**
     * The safety overrides, evaluated first and never skipped (§4).
     *
     * Within Layer 0 the conflict order still holds: `OPT_OUT` outranks
     * `DID_NOT_ORDER`, so a message that somehow matched both is a consent
     * withdrawal first.
     */
    private function matchLayerZero(string $normalized): ?IntentMatch
    {
        $best = null;
        foreach ($this->dictionary->layerZeroRules() as $rule) {
            $matched = $rule->match($normalized);
            if ($matched === null) {
                continue;
            }
            $candidate = IntentMatch::from($rule, $matched, $this->isWholeMessage($matched, $normalized));

            if ($best === null
                || $candidate->intent->rank() < $best->intent->rank()
                || ($candidate->intent->rank() === $best->intent->rank()
                    && strlen($candidate->matchedText) > strlen($best->matchedText))
            ) {
                $best = $candidate;
            }
        }

        return $best;
    }

    private function fromLayerZero(
        NormalizedMessage $message,
        IntentMatch $match,
        ClassificationContext $context,
    ): Classification {
        $confidence = $match->baseConfidence();
        if ($match->weak) {
            $confidence -= 0.15;
        }
        if ($message->length() > 320) {
            $confidence -= 0.10;
        }

        return $this->result(
            $message,
            [$match->intent],
            $match->intent,
            // A Layer 0 match is never demoted by a confidence band. OPT_OUT
            // must suppress with zero latency, and DID_NOT_ORDER must reach a
            // human - a threshold that could turn either into UNKNOWN would
            // defeat the reason they are Layer 0 at all.
            $this->clamp($confidence),
            $match->method(),
            $match->type === MatchType::PATTERN ? [] : [$match->matchedText],
            $match->type === MatchType::PATTERN ? [$match->ruleId] : [],
            $this->extract($message->normalized, [$match]),
            $context,
            // DID_NOT_ORDER always escalates (§10). OPT_OUT does not: it is
            // acted on immediately by design, and waiting for a human would be
            // the compliance failure.
            $match->intent === Intent::DID_NOT_ORDER,
            sprintf('Layer 0 safety override matched rule %s', $match->ruleId),
        );
    }

    // ------------------------------------------------------------- layers 1-2

    /** @return list<IntentMatch> */
    private function matchOrdinary(string $normalized): array
    {
        $matches = [];
        foreach ($this->dictionary->ordinaryRules() as $rule) {
            $matched = $rule->match($normalized);
            if ($matched !== null) {
                $matches[] = IntentMatch::from($rule, $matched, $this->isWholeMessage($matched, $normalized));
            }
        }

        return $matches;
    }

    // --------------------------------------------------------------- resolve

    /** @param list<IntentMatch> $matches */
    private function resolve(
        NormalizedMessage $message,
        array $matches,
        ClassificationContext $context,
    ): Classification {
        $notes = [];

        // Register row 3: a negator within three tokens before a cancel term
        // suppresses the cancellation. "WAG MO I-CANCEL" asks us NOT to cancel,
        // and acting on it as a cancellation would do the opposite of what the
        // customer said.
        if ($this->hasNegatedCancel($message->normalized)) {
            $matches = array_values(array_filter(
                $matches,
                static fn (IntentMatch $m): bool => $m->intent !== Intent::CANCELLATION_REQUEST,
            ));
            if ($matches === []) {
                return $this->result(
                    $message,
                    [Intent::NEEDS_HUMAN_REVIEW],
                    Intent::NEEDS_HUMAN_REVIEW,
                    0.60,
                    ClassificationMethod::PATTERN,
                    [],
                    ['guard_negated_cancel'],
                    new ExtractedEntities(),
                    $context,
                    true,
                    'a negation precedes the cancel term - the customer may be asking us NOT to cancel',
                );
            }
            $notes[] = 'cancellation suppressed by a preceding negation';
        }

        if ($matches === []) {
            return $this->unmatched($message, $context);
        }

        $matches = $this->keepLongestPerIntent($matches);
        $matches = $this->resolveContextDependent($matches, $context, $notes);

        if ($matches === []) {
            return $this->unmatched($message, $context);
        }

        // §6.1: on conflict the correction intent wins over the confirmation
        // intent (register row 10). "TAMA PO PERO MALI ADDRESS" confirms and
        // corrects in one breath, and the correction is the half that matters.
        $conflicting = false;
        if ($this->hasHigherRankedThan($matches, Intent::ORDER_INFORMATION_CORRECT)) {
            $before = count($matches);
            $matches = array_values(array_filter(
                $matches,
                static fn (IntentMatch $m): bool => $m->intent !== Intent::ORDER_INFORMATION_CORRECT,
            ));
            if (count($matches) !== $before) {
                $conflicting = true;
                $notes[] = 'a confirmation was dropped in favour of a higher-ranked intent';
            }
        }

        usort($matches, function (IntentMatch $a, IntentMatch $b): int {
            return [$a->intent->rank(), -strlen($a->matchedText)]
                <=> [$b->intent->rank(), -strlen($b->matchedText)];
        });

        $primary = $matches[0];
        $intents = [];
        foreach ($matches as $m) {
            if (!in_array($m->intent, $intents, true)) {
                $intents[] = $m->intent;
            }
        }

        $escalate = false;

        // Register row 7: quantity or partial modifiers force human review.
        // "CANCEL NA LANG YUNG ISA" cancels *part* of an order, and no
        // automated path knows which part.
        if ($primary->intent === Intent::CANCELLATION_REQUEST
            && $this->hasPartialModifier($message->normalized)
        ) {
            $escalate = true;
            $notes[] = 'a partial or quantity modifier is present - which items is not determinable';
        }

        // §4.1.3: multiple intents are **normal** - "wala ako bukas, pwede ba
        // Saturday?" is two of them and both are real. Only a conflict that had
        // to be resolved by dropping one costs confidence (§8), which is why
        // this passes $conflicting rather than a count.
        $confidence = $this->score($primary, $message, $context, $conflicting);
        [$primaryIntent, $confidence, $escalate, $notes] =
            $this->applyBands($primary->intent, $confidence, $escalate, $notes);

        if (!in_array($primaryIntent, $intents, true)) {
            array_unshift($intents, $primaryIntent);
        }

        return $this->result(
            $message,
            $intents,
            $primaryIntent,
            $confidence,
            $primary->method(),
            $this->keywordsOf($matches),
            $this->patternsOf($matches),
            $this->extract($message->normalized, $matches),
            $context,
            $escalate || $primaryIntent->isHighStakes() || $primaryIntent->isMeta(),
            implode('; ', array_merge([sprintf('matched rule %s', $primary->ruleId)], $notes)),
        );
    }

    /**
     * Layer 3 (§7): resolve matches that only mean something in context.
     *
     * @param list<IntentMatch> $matches
     * @param list<string> $notes
     * @return list<IntentMatch>
     */
    private function resolveContextDependent(array $matches, ClassificationContext $context, array &$notes): array
    {
        $resolved = [];
        foreach ($matches as $match) {
            if (!$match->contextDependent) {
                $resolved[] = $match;
                continue;
            }

            if ($context->hasStaleContext()) {
                // §7.3 staleness rule. A YES five days after a confirmation
                // request is not a confirmation; the customer may have been
                // answering something else, or nothing.
                $notes[] = sprintf('rule %s needed context, and the context had expired', $match->ruleId);
                $resolved[] = $this->retarget($match, Intent::NEEDS_HUMAN_REVIEW);
                continue;
            }

            if (!$context->hasFreshContext()) {
                $target = $match->intent === Intent::NEEDS_HUMAN_REVIEW
                    ? Intent::NEEDS_HUMAN_REVIEW
                    // Register row 11: weak positives without a confirmation
                    // context are OTHER. A customer may thank us for a delivery
                    // notice without confirming anything.
                    : ($match->weak ? Intent::OTHER : Intent::NEEDS_HUMAN_REVIEW);
                $notes[] = sprintf('rule %s needed context and there was none', $match->ruleId);
                $resolved[] = $this->retarget($match, $target);
                continue;
            }

            $target = $match->intent === Intent::NEEDS_HUMAN_REVIEW
                ? $this->resolveNegative($context->expectedReplyContext)
                : $this->resolveAffirmative($context->expectedReplyContext);

            $notes[] = sprintf(
                'rule %s resolved against %s',
                $match->ruleId,
                $context->expectedReplyContext->value,
            );
            $resolved[] = $this->retarget($match, $target);
        }

        return $resolved;
    }

    /**
     * What an affirmative means, per the context it answers (§7.3).
     *
     * `AVAILABILITY_QUERY` resolves to `NEEDS_HUMAN_REVIEW` rather than to an
     * "I will be available" intent, because **there is no such intent**:
     * `READY_TO_RECEIVE` was removed from the catalogue (§2.3) and its
     * reinstatement is open question Q1. Routing it to a person records the
     * answer honestly instead of inventing a category to file it under.
     */
    private function resolveAffirmative(ExpectedReplyContext $context): Intent
    {
        return match ($context) {
            ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION,
            ExpectedReplyContext::CORRECTION_CONFIRMATION => Intent::ORDER_INFORMATION_CORRECT,
            ExpectedReplyContext::RESCHEDULE_PROPOSAL => Intent::DELIVERY_SCHEDULING,
            ExpectedReplyContext::CANCELLATION_CONFIRMATION => Intent::CANCELLATION_REQUEST,
            ExpectedReplyContext::AVAILABILITY_QUERY => Intent::NEEDS_HUMAN_REVIEW,
            ExpectedReplyContext::NONE => Intent::OTHER,
        };
    }

    /** What a negative means, per the context it answers (§7.3). */
    private function resolveNegative(ExpectedReplyContext $context): Intent
    {
        return match ($context) {
            ExpectedReplyContext::AVAILABILITY_QUERY => Intent::CUSTOMER_UNAVAILABLE,
            ExpectedReplyContext::RESCHEDULE_PROPOSAL => Intent::DELIVERY_SCHEDULING,
            // "Something is wrong" without saying what, a withdrawn
            // cancellation, and a rejected correction all need a person.
            default => Intent::NEEDS_HUMAN_REVIEW,
        };
    }

    /**
     * Re-points a context-dependent match at what it actually meant.
     *
     * The weak flag survives only when the reading survived. `SALAMAT`
     * resolving to `OTHER` has already paid for its weakness - that weakness is
     * precisely why it is `OTHER` - and charging the confidence modifier again
     * would push a correctly-resolved message below the understanding
     * threshold, turning register row 11's answer into `UNKNOWN`.
     */
    private function retarget(IntentMatch $match, Intent $intent): IntentMatch
    {
        return new IntentMatch(
            $intent,
            $match->ruleId,
            $match->type,
            $match->matchedText,
            3,
            false,
            $match->weak && $intent === $match->intent,
            $match->wholeMessage,
        );
    }

    // -------------------------------------------------------------- scoring

    private function score(
        IntentMatch $primary,
        NormalizedMessage $message,
        ClassificationContext $context,
        bool $conflicting,
    ): float {
        // A context-resolved affirmative or negative has its own base (§8): it
        // is a sound reading, but it rests on a second fact - what we last
        // asked - and so cannot be as certain as the word alone.
        $confidence = $primary->layer === 3 ? 0.80 : $primary->baseConfidence();

        if ($conflicting) {
            $confidence -= 0.20;
        }
        if ($context->hasStaleContext()) {
            $confidence -= 0.30;
        }
        if ($primary->weak) {
            $confidence -= 0.15;
        }
        if ($message->length() > 320) {
            $confidence -= 0.10;
        }
        if ($context->hasAmbiguousOrder()) {
            $confidence -= 0.20;
        }

        return $this->clamp($confidence);
    }

    /**
     * The §8 confidence bands.
     *
     * Below 0.50 the platform did not understand; between 0.50 and 0.69 it
     * understood but not well enough to be trusted. Those are different
     * outcomes with different operator queues and different tuning meanings,
     * which is why §2.2 keeps `UNKNOWN` and `NEEDS_HUMAN_REVIEW` apart.
     *
     * @param list<string> $notes
     * @return array{0:Intent,1:float,2:bool,3:list<string>}
     */
    private function applyBands(Intent $intent, float $confidence, bool $escalate, array $notes): array
    {
        if ($intent->isLayerZero()) {
            return [$intent, $confidence, $escalate, $notes];
        }

        // §8: "High-stakes intents ignore the bands." A correction or a
        // cancellation routes to a human whatever the confidence - so low
        // confidence must not erase it. Demoting an ADDRESS_CORRECTION to
        // NEEDS_HUMAN_REVIEW would lose the risk signal that says a parcel is
        // heading for an address the customer already told us was wrong, which
        // is the exact error §6.1 orders the resolution to avoid.
        if ($intent->isHighStakes()) {
            $notes[] = 'high-stakes intent - routed to a human regardless of confidence';

            return [$intent, $confidence, true, $notes];
        }

        if ($confidence < self::THRESHOLD_HUMAN_REVIEW) {
            $notes[] = sprintf('confidence %.2f is below the understanding threshold', $confidence);

            return [Intent::UNKNOWN, $confidence, true, $notes];
        }

        if ($confidence < self::THRESHOLD_LOW_RISK && !$intent->isMeta()) {
            $notes[] = sprintf('confidence %.2f is too low to act on', $confidence);

            return [Intent::NEEDS_HUMAN_REVIEW, $confidence, true, $notes];
        }

        return [$intent, $confidence, $escalate, $notes];
    }

    // --------------------------------------------------------------- guards

    private function hasNegatedCancel(string $normalized): bool
    {
        $tokens = explode(' ', $normalized);
        foreach ($tokens as $i => $token) {
            if (preg_match('/(?<![\p{L}\p{N}])(PA\s?)?CANCEL/u', $token) !== 1) {
                continue;
            }
            for ($back = 1; $back <= 3; $back++) {
                $j = $i - $back;
                if ($j < 0) {
                    break;
                }
                if (in_array(rtrim($tokens[$j], ".,!?"), self::NEGATORS, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasPartialModifier(string $normalized): bool
    {
        foreach (self::PARTIAL_MODIFIERS as $modifier) {
            $quoted = preg_quote($modifier, '/');
            if (preg_match('/(?<![\p{L}\p{N}])' . $quoted . '(?![\p{L}\p{N}])/u', $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    // -------------------------------------------------------------- helpers

    /**
     * Entity extraction (§5.2-5.8). **Proposals, never applied values.**
     *
     * @param list<IntentMatch> $matches
     */
    private function extract(string $normalized, array $matches): ExtractedEntities
    {
        $intents = array_map(static fn (IntentMatch $m): Intent => $m->intent, $matches);

        $phone = null;
        if (in_array(Intent::PHONE_CORRECTION, $intents, true)) {
            // Tried against a space- and dash-free copy as well as the
            // normalized text. Customers write "0917 123 4567", and a proposal
            // the operator never sees is the same as no proposal at all.
            // Normalization itself is left alone: reformatting a number in the
            // stored normalized form would hide what the customer actually
            // typed.
            $compact = (string) preg_replace('/[\s\-]/u', '', $normalized);
            foreach ([$normalized, $compact] as $candidate) {
                if (preg_match('/(?:\+?63|0)9\d{9}/u', $candidate, $m) === 1) {
                    $phone = $m[0];
                    break;
                }
            }
        }

        $address = null;
        if (in_array(Intent::ADDRESS_CORRECTION, $intents, true)
            && preg_match('/(?:ADDRESS IS|NEW ADDRESS|ADDRESS KO(?: AY)?|LIPAT SA)\s+(.{3,120})$/u', $normalized, $m) === 1
        ) {
            $address = trim($m[1]);
        }

        $scheduling = null;
        if (in_array(Intent::DELIVERY_SCHEDULING, $intents, true)) {
            foreach ($matches as $match) {
                if ($match->intent === Intent::DELIVERY_SCHEDULING) {
                    $scheduling = $match->matchedText;
                    break;
                }
            }
        }

        return new ExtractedEntities($phone, $address, $scheduling);
    }

    /**
     * Longest match wins within an intent (§4.1.2).
     *
     * @param list<IntentMatch> $matches
     * @return list<IntentMatch>
     */
    private function keepLongestPerIntent(array $matches): array
    {
        $best = [];
        foreach ($matches as $match) {
            $key = $match->intent->value;
            if (!isset($best[$key]) || strlen($match->matchedText) > strlen($best[$key]->matchedText)) {
                $best[$key] = $match;
            }
        }

        return array_values($best);
    }

    /** @param list<IntentMatch> $matches */
    private function hasHigherRankedThan(array $matches, Intent $intent): bool
    {
        foreach ($matches as $match) {
            if ($match->intent !== $intent
                && !$match->intent->isMeta()
                && $match->intent->rank() < $intent->rank()
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<IntentMatch> $matches
     * @return list<string>
     */
    private function keywordsOf(array $matches): array
    {
        $out = [];
        foreach ($matches as $match) {
            if ($match->type !== MatchType::PATTERN && !in_array($match->matchedText, $out, true)) {
                $out[] = $match->matchedText;
            }
        }

        return $out;
    }

    /**
     * Pattern **identifiers**, never the raw regex (§9). A pattern rewritten
     * during tuning would otherwise make every record citing it unreadable.
     *
     * @param list<IntentMatch> $matches
     * @return list<string>
     */
    private function patternsOf(array $matches): array
    {
        $out = [];
        foreach ($matches as $match) {
            if ($match->type === MatchType::PATTERN && !in_array($match->ruleId, $out, true)) {
                $out[] = $match->ruleId;
            }
        }

        return $out;
    }

    private function unmatched(NormalizedMessage $message, ClassificationContext $context): Classification
    {
        // A question mark or an interrogative with nothing else matched is a
        // GENERAL_QUESTION (§5.12). Everything else understood-but-unmatched is
        // OTHER; nothing here triggers an automated action either way.
        $isQuestion = str_contains($message->normalized, '?')
            || preg_match(
                '/(?<![\p{L}\p{N}])(ANO|BAKIT|PAANO|MAGKANO|SINO|HOW|WHY|WHAT|HOW MUCH)(?![\p{L}\p{N}])/u',
                $message->normalized,
            ) === 1;

        $intent = $isQuestion ? Intent::GENERAL_QUESTION : Intent::OTHER;

        return $this->result(
            $message,
            [$intent],
            $intent,
            $isQuestion ? 0.75 : 0.70,
            ClassificationMethod::KEYWORD,
            [],
            [],
            new ExtractedEntities(),
            $context,
            true,
            $isQuestion
                ? 'no dictionary entry matched, but the message reads as a question'
                : 'no dictionary entry matched',
        );
    }

    /**
     * @param list<Intent> $intents
     * @param list<string> $keywords
     * @param list<string> $patterns
     */
    private function result(
        NormalizedMessage $message,
        array $intents,
        Intent $primary,
        float $confidence,
        ClassificationMethod $method,
        array $keywords,
        array $patterns,
        ExtractedEntities $entities,
        ClassificationContext $context,
        bool $escalated,
        string $reasoning,
    ): Classification {
        return new Classification(
            rawBody: $message->raw,
            normalizedBody: $message->normalized,
            intents: $intents,
            primaryIntent: $primary,
            confidence: $this->clamp($confidence),
            method: $method,
            matchedKeywords: $keywords,
            matchedPatterns: $patterns,
            entities: $entities,
            expectedReplyContext: $context->expectedReplyContext,
            orderStateAtClassification: $context->orderState,
            riskLevelAtClassification: $context->riskLevel,
            classifierVersion: $this->dictionary->version,
            classifiedAtMillis: $context->nowMillis,
            escalatedToHuman: $escalated,
            reasoning: $reasoning,
            contextEvaluated: $context->toArray(),
        );
    }

    private function isWholeMessage(string $matched, string $normalized): bool
    {
        return rtrim($normalized, ' .!?,') === $matched;
    }

    private function clamp(float $value): float
    {
        return round(max(0.0, min(1.0, $value)), 2);
    }
}
