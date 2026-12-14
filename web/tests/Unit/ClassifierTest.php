<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Inbound\ClassificationContext;
use Rts\Domain\Inbound\ClassificationMethod;
use Rts\Domain\Inbound\Classifier;
use Rts\Domain\Inbound\Intent;
use Rts\Domain\Inbound\OrderMatchMethod;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\ExpectedReplyContext;

/**
 * Deterministic classification (INBOUND_SMS_INTENT_CATALOG.md §4-§8).
 *
 * The collision register (§6) is the highest-value test list in the
 * specification: every row is a real misclassification that plausible code
 * would produce, and every one has a cost. `WALA AKONG ORDER` read as "not
 * home" ships a parcel that will be refused.
 */
final class ClassifierTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private Classifier $classifier;

    protected function setUp(): void
    {
        $this->classifier = new Classifier();
    }

    private function noContext(): ClassificationContext
    {
        return new ClassificationContext(
            orderState: LifecycleState::ORDER_CREATED,
            orderMatch: OrderMatchMethod::SINGLE_ACTIVE,
            candidateOrderCount: 1,
            nowMillis: self::NOW,
        );
    }

    private function freshContext(ExpectedReplyContext $context): ClassificationContext
    {
        return new ClassificationContext(
            expectedReplyContext: $context,
            lastOutboundAtMillis: self::NOW - 3_600_000,
            orderState: LifecycleState::ORDER_CREATED,
            orderMatch: OrderMatchMethod::RECENT_OUTBOUND,
            candidateOrderCount: 1,
            nowMillis: self::NOW,
        );
    }

    // ------------------------------------------------------------ every intent

    /**
     * One message per intent.
     *
     * The third field says whether the message needs a reply context to mean
     * anything. Every §5.1 affirmation does - "every entry here is
     * context-dependent" - so `TAMA LAHAT` shouted into silence is correctly
     * `NEEDS_HUMAN_REVIEW`, not a confirmation.
     *
     * @return array<string,array{0:string,1:string,2:bool}>
     */
    public static function everyIntent(): array
    {
        return [
            'ORDER_INFORMATION_CORRECT' => ['TAMA LAHAT', 'ORDER_INFORMATION_CORRECT', true],
            'ADDRESS_CORRECTION' => ['mali po ang address ko', 'ADDRESS_CORRECTION', false],
            'PHONE_CORRECTION' => ['wrong number, use this number', 'PHONE_CORRECTION', false],
            'RECIPIENT_CORRECTION' => ['asawa ko ang tatanggap', 'RECIPIENT_CORRECTION', false],
            'CANCELLATION_REQUEST' => ['paki cancel ang order', 'CANCELLATION_REQUEST', false],
            'ORDER_STATUS' => ['nasaan na ang order ko', 'ORDER_STATUS', false],
            'TRACKING_REQUEST' => ['pa track po', 'TRACKING_REQUEST', false],
            'CUSTOMER_UNAVAILABLE' => ['wala ako sa bahay', 'CUSTOMER_UNAVAILABLE', false],
            'DELIVERY_SCHEDULING' => ['pwede ba sa Sabado', 'DELIVERY_SCHEDULING', false],
            'CALL_REQUEST' => ['paki tawagan po ako', 'CALL_REQUEST', false],
            'DID_NOT_ORDER' => ['hindi ako nag order nito', 'DID_NOT_ORDER', false],
            'OPT_OUT' => ['STOP', 'OPT_OUT', false],
            'GENERAL_QUESTION' => ['magkano po ang shipping?', 'GENERAL_QUESTION', false],
            'OTHER' => ['zzz qqq vvv', 'OTHER', false],
            'UNKNOWN' => ['?!?!', 'UNKNOWN', false],
            'NEEDS_HUMAN_REVIEW' => ['MALI PO', 'NEEDS_HUMAN_REVIEW', false],
        ];
    }

    #[Test]
    #[DataProvider('everyIntent')]
    public function every_specified_intent_is_reachable(
        string $message,
        string $expected,
        bool $needsContext,
    ): void {
        $context = $needsContext
            ? $this->freshContext(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION)
            : $this->noContext();

        self::assertSame($expected, $this->classifier->classify($message, $context)->primaryIntent->value);
    }

    #[Test]
    public function the_catalogue_defines_exactly_sixteen_intents(): void
    {
        // Fourteen customer intents (§2.1) plus two meta-intents (§2.2).
        // READY_TO_RECEIVE and DELIVERY_PROBLEM are deferred in §2.3, not
        // discarded - adding either here would settle an open question by
        // writing code.
        self::assertCount(16, Intent::cases());
        self::assertNull(Intent::parse('READY_TO_RECEIVE'));
        self::assertNull(Intent::parse('DELIVERY_PROBLEM'));
    }

    // ------------------------------------------------------------- layer zero

    #[Test]
    public function opt_out_is_a_layer_zero_override(): void
    {
        foreach (['STOP', 'stop po', 'UNSUBSCRIBE', 'unsub', 'REMOVE ME', 'OPT OUT', 'QUIT', 'END'] as $text) {
            $result = $this->classifier->classify($text, $this->noContext());
            self::assertSame(Intent::OPT_OUT, $result->primaryIntent, "for: $text");
            self::assertSame(1.0, $result->confidence, "layer 0 is certain, for: $text");
        }
    }

    #[Test]
    public function opt_out_wins_even_where_another_intent_would_match(): void
    {
        // §4.1.5: nothing overrides Layer 0. STOP TEXTING contains "STOP" and
        // reads as an instruction about messaging, not about the parcel.
        $result = $this->classifier->classify('please stop texting me', $this->noContext());

        self::assertSame(Intent::OPT_OUT, $result->primaryIntent);
    }

    #[Test]
    public function opt_out_is_never_escalated_to_a_human(): void
    {
        // §9.4: immediate, by design. Waiting for a person is the compliance
        // failure, not the safeguard.
        $result = $this->classifier->classify('STOP', $this->noContext());

        self::assertFalse($result->escalatedToHuman);
    }

    #[Test]
    public function did_not_order_is_a_layer_zero_override(): void
    {
        foreach ([
            'I DID NOT ORDER', 'wala akong order', 'hindi ako umorder',
            'not my order', 'hindi akin yan', 'di ako nag order',
        ] as $text) {
            $result = $this->classifier->classify($text, $this->noContext());
            self::assertSame(Intent::DID_NOT_ORDER, $result->primaryIntent, "for: $text");
        }
    }

    #[Test]
    public function did_not_order_always_routes_to_a_human(): void
    {
        $result = $this->classifier->classify('wala akong order', $this->noContext());

        self::assertTrue($result->escalatedToHuman);
        self::assertTrue($result->requiresHuman());
    }

    #[Test]
    public function layer_zero_resolves_with_no_ai_available(): void
    {
        // There is no AI classifier in this build at all - §4.1.1 requires that
        // these two never depend on one. The assertion is that the method is a
        // dictionary method, never AI.
        foreach (['STOP', 'wala akong order'] as $text) {
            $method = $this->classifier->classify($text, $this->noContext())->method;
            self::assertContains(
                $method,
                [ClassificationMethod::KEYWORD, ClassificationMethod::PATTERN],
                "for: $text",
            );
        }
    }

    // --------------------------------------------------- collision register §6

    #[Test]
    public function register_row_1_wala_akong_order_is_not_customer_unavailable(): void
    {
        $result = $this->classifier->classify('WALA AKONG ORDER', $this->noContext());

        self::assertSame(Intent::DID_NOT_ORDER, $result->primaryIntent);
        self::assertFalse($result->has(Intent::CUSTOMER_UNAVAILABLE));
    }

    #[Test]
    public function register_row_2_stop_the_delivery_is_a_cancellation_not_an_opt_out(): void
    {
        // The single most consequential disambiguation in the catalogue:
        // reading this as an opt-out loses the cancellation AND suppresses a
        // customer who never asked to be suppressed.
        $result = $this->classifier->classify('stop the delivery', $this->noContext());

        self::assertSame(Intent::CANCELLATION_REQUEST, $result->primaryIntent);
        self::assertFalse($result->has(Intent::OPT_OUT));
    }

    #[Test]
    public function register_row_3_a_negated_cancel_is_not_a_cancellation(): void
    {
        foreach (["DON'T CANCEL", 'WAG MO I-CANCEL', 'huwag mo i cancel', 'do not cancel po'] as $text) {
            $result = $this->classifier->classify($text, $this->noContext());
            self::assertFalse(
                $result->has(Intent::CANCELLATION_REQUEST),
                "a negated cancel must not classify as a cancellation, for: $text",
            );
            self::assertTrue($result->requiresHuman(), "for: $text");
        }
    }

    #[Test]
    public function register_row_4_mali_po_alone_does_not_say_what_is_wrong(): void
    {
        $result = $this->classifier->classify('MALI PO', $this->noContext());

        self::assertSame(Intent::NEEDS_HUMAN_REVIEW, $result->primaryIntent);
        self::assertFalse($result->has(Intent::ADDRESS_CORRECTION));
    }

    #[Test]
    public function register_row_7_a_partial_cancellation_forces_human_review(): void
    {
        $result = $this->classifier->classify('CANCEL NA LANG YUNG ISA', $this->noContext());

        self::assertSame(Intent::CANCELLATION_REQUEST, $result->primaryIntent);
        self::assertTrue($result->escalatedToHuman);
        self::assertStringContainsString('partial', $result->reasoning);
    }

    #[Test]
    public function register_row_8_wala_pa_is_a_status_question_not_unavailability(): void
    {
        // Whole-phrase matching, not substring: WALA appears inside it.
        $result = $this->classifier->classify('wala pa po', $this->noContext());

        self::assertSame(Intent::ORDER_STATUS, $result->primaryIntent);
        self::assertFalse($result->has(Intent::CUSTOMER_UNAVAILABLE));
    }

    #[Test]
    public function register_row_10_a_correction_beats_a_confirmation(): void
    {
        $result = $this->classifier->classify(
            'ALL CORRECT pero mali ang address',
            $this->freshContext(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION),
        );

        self::assertSame(Intent::ADDRESS_CORRECTION, $result->primaryIntent);
        self::assertFalse($result->has(Intent::ORDER_INFORMATION_CORRECT));
    }

    #[Test]
    public function oo_and_opo_confirm_only_what_a_sent_text_asked(): void
    {
        // The staff confirmation request asks for "OO o YES" (2026-12-14).
        foreach (['OO', 'oo po', 'Opo', 'OO PO TAMA YAN', 'oo tama'] as $text) {
            $asked = $this->classifier->classify($text, $this->freshContext(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION));
            $unasked = $this->classifier->classify($text, $this->noContext());

            self::assertSame(Intent::ORDER_INFORMATION_CORRECT, $asked->primaryIntent, "asked, for: $text");
            self::assertNotSame(Intent::ORDER_INFORMATION_CORRECT, $unasked->primaryIntent, "unasked, for: $text");
        }
    }

    #[Test]
    public function register_row_11_a_weak_positive_without_context_is_other(): void
    {
        // A customer may thank the platform for a delivery notice without
        // confirming anything at all.
        self::assertSame(
            Intent::OTHER,
            $this->classifier->classify('SALAMAT', $this->noContext())->primaryIntent,
        );
    }

    #[Test]
    public function register_row_12_an_extracted_number_is_a_proposal_only(): void
    {
        $result = $this->classifier->classify('new number 09171234567', $this->noContext());

        self::assertSame(Intent::PHONE_CORRECTION, $result->primaryIntent);
        self::assertSame('09171234567', $result->entities->proposedPhone);
        // The type has no method that could apply it, and the classifier
        // touches nothing - a number lifted from an SMS and written to a
        // customer record would be an account-takeover primitive.
        self::assertTrue($result->requiresHuman());
    }

    #[Test]
    public function register_row_13_multiple_intents_are_normal(): void
    {
        $result = $this->classifier->classify('paki tawag, mali ang address', $this->noContext());

        self::assertTrue($result->has(Intent::ADDRESS_CORRECTION));
        self::assertTrue($result->has(Intent::CALL_REQUEST));
        // Ranked: the correction outranks the call request (§6.1).
        self::assertSame(Intent::ADDRESS_CORRECTION, $result->primaryIntent);
    }

    #[Test]
    public function register_row_15_empty_or_symbols_only_is_unknown(): void
    {
        foreach (['', '   ', '?!?!', '...'] as $text) {
            $result = $this->classifier->classify($text, $this->noContext());
            self::assertSame(Intent::UNKNOWN, $result->primaryIntent, sprintf('for: %s', json_encode($text)));
            self::assertTrue($result->escalatedToHuman);
        }
    }

    // ------------------------------------------------------------- normalization

    #[Test]
    public function classification_is_case_insensitive(): void
    {
        foreach (['cancel', 'CANCEL', 'Cancel', 'CaNcEl'] as $text) {
            self::assertSame(
                Intent::CANCELLATION_REQUEST,
                $this->classifier->classify($text, $this->noContext())->primaryIntent,
                "for: $text",
            );
        }
    }

    #[Test]
    public function classification_ignores_surrounding_whitespace(): void
    {
        foreach (['  cancel  ', "\tcancel\n", 'cancel   po'] as $text) {
            self::assertSame(
                Intent::CANCELLATION_REQUEST,
                $this->classifier->classify($text, $this->noContext())->primaryIntent,
                sprintf('for: %s', json_encode($text)),
            );
        }
    }

    // ---------------------------------------------------------- determinism

    #[Test]
    public function repeated_classification_of_the_same_input_is_identical(): void
    {
        $inputs = ['cancel po', 'wala akong order', 'STOP', 'mali ang address', 'salamat po'];

        foreach ($inputs as $text) {
            $first = $this->classifier->classify($text, $this->noContext());
            for ($i = 0; $i < 5; $i++) {
                $again = $this->classifier->classify($text, $this->noContext());
                self::assertSame($first->primaryIntent, $again->primaryIntent, "for: $text");
                self::assertSame($first->confidence, $again->confidence, "for: $text");
                self::assertSame($first->intentValues(), $again->intentValues(), "for: $text");
                self::assertSame($first->matchedKeywords, $again->matchedKeywords, "for: $text");
                self::assertSame($first->matchedPatterns, $again->matchedPatterns, "for: $text");
            }
        }
    }

    #[Test]
    public function two_classifier_instances_agree(): void
    {
        // Purity, stated as a property: no instance state can accumulate and
        // change an answer.
        $a = new Classifier();
        $b = new Classifier();

        foreach (['cancel', 'wala ako bukas', 'STOP', 'zzz'] as $text) {
            self::assertSame(
                $a->classify($text, $this->noContext())->primaryIntent,
                $b->classify($text, $this->noContext())->primaryIntent,
                "for: $text",
            );
        }
    }

    // ------------------------------------------------------------- provenance

    #[Test]
    public function the_original_message_is_preserved_exactly(): void
    {
        $raw = '  Wala   ako sa BAHAY bukas 😊  ';
        $result = $this->classifier->classify($raw, $this->noContext());

        self::assertSame($raw, $result->rawBody);
        self::assertNotSame($raw, $result->normalizedBody);
    }

    #[Test]
    public function a_keyword_match_records_the_entry_that_fired(): void
    {
        $result = $this->classifier->classify('wala ako sa bahay', $this->noContext());

        self::assertSame(ClassificationMethod::KEYWORD, $result->method);
        self::assertContains('WALA AKO SA BAHAY', $result->matchedKeywords);
    }

    #[Test]
    public function a_pattern_match_records_an_identifier_never_the_raw_regex(): void
    {
        // §9: pattern identifiers, not raw regex. A pattern rewritten during
        // tuning would otherwise make every record citing it unreadable.
        $result = $this->classifier->classify('pacancel na po yung order ko', $this->noContext());

        self::assertSame(ClassificationMethod::PATTERN, $result->method);
        self::assertNotSame([], $result->matchedPatterns);
        foreach ($result->matchedPatterns as $pattern) {
            self::assertStringNotContainsString('/', $pattern, 'a raw regex leaked into the record');
        }
    }

    #[Test]
    public function every_classification_records_the_dictionary_version(): void
    {
        $result = $this->classifier->classify('cancel', $this->noContext());

        self::assertNotSame('', $result->classifierVersion);
    }

    #[Test]
    public function every_classification_freezes_the_order_state_it_was_read_against(): void
    {
        $context = new ClassificationContext(
            orderState: LifecycleState::IN_TRANSIT,
            riskLevel: RiskLevel::HIGH,
            orderMatch: OrderMatchMethod::SINGLE_ACTIVE,
            candidateOrderCount: 1,
            nowMillis: self::NOW,
        );

        $result = $this->classifier->classify('cancel', $context);

        self::assertSame(LifecycleState::IN_TRANSIT, $result->orderStateAtClassification);
        self::assertSame(RiskLevel::HIGH, $result->riskLevelAtClassification);
    }

    #[Test]
    public function a_classification_explains_itself(): void
    {
        $result = $this->classifier->classify('cancel', $this->noContext());

        self::assertStringContainsString('rule', $result->reasoning);
    }

    // -------------------------------------------------------------- confidence

    #[Test]
    public function an_ambiguous_order_reduces_confidence(): void
    {
        $ambiguous = new ClassificationContext(
            orderState: LifecycleState::ORDER_CREATED,
            orderMatch: OrderMatchMethod::AMBIGUOUS,
            candidateOrderCount: 3,
            nowMillis: self::NOW,
        );

        self::assertLessThan(
            $this->classifier->classify('wala ako sa bahay', $this->noContext())->confidence,
            $this->classifier->classify('wala ako sa bahay', $ambiguous)->confidence,
        );
    }

    #[Test]
    public function a_high_stakes_intent_survives_low_confidence(): void
    {
        // §8: "High-stakes intents ignore the bands." Demoting a correction to
        // NEEDS_HUMAN_REVIEW would lose the risk signal saying a parcel is
        // heading somewhere the customer already told us was wrong.
        $ambiguous = new ClassificationContext(
            orderState: LifecycleState::ORDER_CREATED,
            orderMatch: OrderMatchMethod::AMBIGUOUS,
            candidateOrderCount: 4,
            nowMillis: self::NOW,
        );

        $result = $this->classifier->classify('paki change address', $ambiguous);

        self::assertSame(Intent::ADDRESS_CORRECTION, $result->primaryIntent);
        self::assertTrue($result->escalatedToHuman);
    }

    #[Test]
    public function classification_performs_no_side_effects_and_needs_no_collaborators(): void
    {
        // Purity as a structural claim: the classifier holds only its
        // dictionary and its normalizer. A repository or dispatcher in here
        // would make "classification is not authorization" a promise instead of
        // a property.
        $properties = (new \ReflectionClass(Classifier::class))->getProperties();
        $names = array_map(static fn (\ReflectionProperty $p): string => $p->getName(), $properties);

        sort($names);
        self::assertSame(['dictionary', 'normalizer'], $names);
    }
}
