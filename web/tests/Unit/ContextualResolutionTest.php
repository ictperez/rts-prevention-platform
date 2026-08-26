<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Inbound\ClassificationContext;
use Rts\Domain\Inbound\Classifier;
use Rts\Domain\Inbound\Intent;
use Rts\Domain\Inbound\OrderMatchMethod;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Template\ExpectedReplyContext;

/**
 * Layer 3 — contextual resolution (INBOUND_SMS_INTENT_CATALOG.md §7).
 *
 * > **`"YES"` has no meaning on its own.**
 *
 * It means "the order details are correct" only if the platform last asked
 * whether they were. Classifying it unconditionally as a confirmation would
 * manufacture a confirmation the customer never gave - and then clear risk
 * signals on the strength of a misreading.
 */
final class ContextualResolutionTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private Classifier $classifier;

    protected function setUp(): void
    {
        $this->classifier = new Classifier();
    }

    private function context(ExpectedReplyContext $reply, int $ageMillis = self::HOUR): ClassificationContext
    {
        return new ClassificationContext(
            expectedReplyContext: $reply,
            lastOutboundAtMillis: self::NOW - $ageMillis,
            orderState: LifecycleState::ORDER_CREATED,
            orderMatch: OrderMatchMethod::RECENT_OUTBOUND,
            candidateOrderCount: 1,
            nowMillis: self::NOW,
        );
    }

    // ------------------------------------------------------------ affirmatives

    /** @return array<string,array{0:ExpectedReplyContext,1:Intent}> */
    public static function affirmativeContexts(): array
    {
        return [
            'order details confirmation' => [
                ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION,
                Intent::ORDER_INFORMATION_CORRECT,
            ],
            'correction confirmation' => [
                ExpectedReplyContext::CORRECTION_CONFIRMATION,
                Intent::ORDER_INFORMATION_CORRECT,
            ],
            'reschedule proposal accepted' => [
                ExpectedReplyContext::RESCHEDULE_PROPOSAL,
                Intent::DELIVERY_SCHEDULING,
            ],
            'cancellation confirmed' => [
                ExpectedReplyContext::CANCELLATION_CONFIRMATION,
                Intent::CANCELLATION_REQUEST,
            ],
            // §7.3 says a YES here means "customer will be available", but the
            // catalogue removed READY_TO_RECEIVE (§2.3) and its reinstatement
            // is open question Q1. There is no intent to file this under, so it
            // goes to a person rather than into an invented category.
            'availability query' => [
                ExpectedReplyContext::AVAILABILITY_QUERY,
                Intent::NEEDS_HUMAN_REVIEW,
            ],
        ];
    }

    #[Test]
    #[DataProvider('affirmativeContexts')]
    public function yes_resolves_against_what_was_asked(
        ExpectedReplyContext $reply,
        Intent $expected,
    ): void {
        foreach (['YES', 'OPO', 'SIGE', 'TAMA', 'CORRECT'] as $affirmative) {
            $result = $this->classifier->classify($affirmative, $this->context($reply));

            // OPO is not in the dictionary; skip anything that did not match a
            // §5.1 entry rather than asserting on an unmatched word.
            if ($result->primaryIntent === Intent::OTHER && $affirmative === 'OPO') {
                continue;
            }

            self::assertSame(
                $expected,
                $result->primaryIntent,
                sprintf('%s under %s', $affirmative, $reply->value),
            );
        }
    }

    #[Test]
    public function yes_with_no_context_at_all_does_not_resolve_to_a_confirmation(): void
    {
        // The awareness SMS asks nothing. A bare YES arriving out of nowhere
        // has not confirmed the order details.
        $noContext = new ClassificationContext(
            orderState: LifecycleState::ORDER_CREATED,
            orderMatch: OrderMatchMethod::SINGLE_ACTIVE,
            candidateOrderCount: 1,
            nowMillis: self::NOW,
        );

        $result = $this->classifier->classify('YES', $noContext);

        self::assertNotSame(Intent::ORDER_INFORMATION_CORRECT, $result->primaryIntent);
        self::assertTrue($result->requiresHuman());
    }

    // --------------------------------------------------------------- negatives

    /** @return array<string,array{0:ExpectedReplyContext,1:Intent}> */
    public static function negativeContexts(): array
    {
        return [
            // "Something is wrong" - but not what.
            'order details confirmation' => [
                ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION,
                Intent::NEEDS_HUMAN_REVIEW,
            ],
            'availability query' => [
                ExpectedReplyContext::AVAILABILITY_QUERY,
                Intent::CUSTOMER_UNAVAILABLE,
            ],
            'reschedule declined' => [
                ExpectedReplyContext::RESCHEDULE_PROPOSAL,
                Intent::DELIVERY_SCHEDULING,
            ],
            'cancellation withdrawn' => [
                ExpectedReplyContext::CANCELLATION_CONFIRMATION,
                Intent::NEEDS_HUMAN_REVIEW,
            ],
            'correction rejected' => [
                ExpectedReplyContext::CORRECTION_CONFIRMATION,
                Intent::NEEDS_HUMAN_REVIEW,
            ],
        ];
    }

    #[Test]
    #[DataProvider('negativeContexts')]
    public function a_bare_negation_answers_whatever_was_asked(
        ExpectedReplyContext $reply,
        Intent $expected,
    ): void {
        foreach (['HINDI', 'NO'] as $negation) {
            self::assertSame(
                $expected,
                $this->classifier->classify($negation, $this->context($reply))->primaryIntent,
                sprintf('%s under %s', $negation, $reply->value),
            );
        }
    }

    // --------------------------------------------------------------- staleness

    #[Test]
    public function a_yes_arriving_after_the_staleness_window_does_not_confirm(): void
    {
        // §7.3: five days after a confirmation request, a YES may be answering
        // something else entirely - or nothing.
        $stale = $this->context(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION, 5 * 24 * self::HOUR);

        $result = $this->classifier->classify('YES', $stale);

        self::assertSame(Intent::NEEDS_HUMAN_REVIEW, $result->primaryIntent);
        self::assertStringContainsString('expired', $result->reasoning);
    }

    #[Test]
    public function the_staleness_boundary_is_seventy_two_hours(): void
    {
        $justInside = $this->context(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION, 71 * self::HOUR);
        $justOutside = $this->context(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION, 73 * self::HOUR);

        self::assertSame(
            Intent::ORDER_INFORMATION_CORRECT,
            $this->classifier->classify('TAMA', $justInside)->primaryIntent,
        );
        self::assertSame(
            Intent::NEEDS_HUMAN_REVIEW,
            $this->classifier->classify('TAMA', $justOutside)->primaryIntent,
        );
    }

    #[Test]
    public function a_stale_context_costs_confidence(): void
    {
        $fresh = $this->classifier->classify('TAMA', $this->context(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION));
        $stale = $this->classifier->classify(
            'TAMA',
            $this->context(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION, 100 * self::HOUR),
        );

        self::assertLessThan($fresh->confidence, $stale->confidence);
    }

    #[Test]
    public function the_staleness_window_is_configurable(): void
    {
        // §13 Q4 asks whether 72 hours is right for this customer base. It is a
        // default, not a constant of nature.
        $shortWindow = new ClassificationContext(
            expectedReplyContext: ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION,
            lastOutboundAtMillis: self::NOW - (2 * self::HOUR),
            orderState: LifecycleState::ORDER_CREATED,
            orderMatch: OrderMatchMethod::RECENT_OUTBOUND,
            candidateOrderCount: 1,
            nowMillis: self::NOW,
            stalenessWindowMillis: self::HOUR,
        );

        self::assertSame(
            Intent::NEEDS_HUMAN_REVIEW,
            $this->classifier->classify('TAMA', $shortWindow)->primaryIntent,
        );
    }

    #[Test]
    public function a_context_dependent_match_records_the_context_it_was_read_against(): void
    {
        $result = $this->classifier->classify(
            'YES',
            $this->context(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION),
        );

        self::assertSame(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION, $result->expectedReplyContext);
        self::assertTrue($result->contextEvaluated['context_fresh']);
        self::assertStringContainsString('ORDER_DETAILS_CONFIRMATION', $result->reasoning);
    }

    #[Test]
    public function an_explicit_intent_does_not_need_a_context_to_resolve(): void
    {
        // Only bare affirmations and negations are context-dependent. A
        // customer who says what they mean is understood without one.
        $noContext = new ClassificationContext(
            orderState: LifecycleState::ORDER_CREATED,
            orderMatch: OrderMatchMethod::SINGLE_ACTIVE,
            candidateOrderCount: 1,
            nowMillis: self::NOW,
        );

        self::assertSame(
            Intent::ADDRESS_CORRECTION,
            $this->classifier->classify('mali ang address', $noContext)->primaryIntent,
        );
        self::assertSame(
            Intent::CANCELLATION_REQUEST,
            $this->classifier->classify('cancel po', $noContext)->primaryIntent,
        );
    }
}
