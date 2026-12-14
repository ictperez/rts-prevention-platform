<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Risk\RiskScorer;
use Rts\Domain\Risk\RiskWeights;
use Rts\Domain\Risk\Signal;

/**
 * The risk model, which must be explainable before it is anything else.
 */
final class RiskScorerTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private RiskScorer $scorer;

    protected function setUp(): void
    {
        $this->scorer = new RiskScorer(RiskWeights::placeholder());
    }

    #[Test]
    public function no_signals_means_no_risk(): void
    {
        $assessment = $this->scorer->score([], LifecycleState::ORDER_CREATED, self::NOW);

        self::assertSame(0.0, $assessment->score);
        self::assertSame(RiskLevel::NONE, $assessment->level);
        self::assertSame([], $assessment->reasons);
    }

    #[Test]
    public function every_score_carries_the_reasons_that_produced_it(): void
    {
        // §10.1: a score with no reasons cannot be acted on, tuned, or defended.
        $assessment = $this->scorer->score(
            [new Signal(ReasonCode::INCOMPLETE_ADDRESS, self::NOW)],
            LifecycleState::ORDER_CREATED,
            self::NOW,
        );

        self::assertCount(1, $assessment->reasons);
        self::assertTrue($assessment->hasReason(ReasonCode::INCOMPLETE_ADDRESS));
        self::assertSame(
            ['The delivery address is missing details'],
            $assessment->explanations(),
        );
        self::assertNotSame('', $assessment->modelVersion);
    }

    #[Test]
    public function an_unconfirmed_order_alone_is_only_low_risk(): void
    {
        // Most orders are never confirmed. If that alone were HIGH, the queue
        // would be every order and the flag would mean nothing.
        $assessment = $this->scorer->score(
            [new Signal(ReasonCode::NOT_CONFIRMED, self::NOW)],
            LifecycleState::ORDER_CREATED,
            self::NOW,
        );

        self::assertSame(RiskLevel::LOW, $assessment->level);
    }

    #[Test]
    public function a_cancellation_request_is_critical_on_its_own(): void
    {
        $assessment = $this->scorer->score(
            [new Signal(ReasonCode::CANCELLATION_REQUESTED, self::NOW)],
            LifecycleState::ORDER_CREATED,
            self::NOW,
        );

        self::assertSame(RiskLevel::CRITICAL, $assessment->level);
        self::assertTrue($assessment->level->warrantsIntervention());
    }

    #[Test]
    public function denying_the_order_is_critical_on_its_own(): void
    {
        $assessment = $this->scorer->score(
            [new Signal(ReasonCode::DID_NOT_ORDER, self::NOW)],
            LifecycleState::IN_TRANSIT,
            self::NOW,
        );

        self::assertSame(RiskLevel::CRITICAL, $assessment->level);
    }

    #[Test]
    public function a_pending_address_correction_becomes_critical_once_dispatched(): void
    {
        $signals = [new Signal(ReasonCode::ADDRESS_CORRECTION_PENDING, self::NOW)];

        $before = $this->scorer->score($signals, LifecycleState::ORDER_PACKED, self::NOW);
        $after = $this->scorer->score($signals, LifecycleState::IN_TRANSIT, self::NOW);

        // Same signal, different consequence: the parcel is now moving toward
        // the address the customer told us was wrong.
        self::assertSame(RiskLevel::MEDIUM, $before->level);
        self::assertSame(RiskLevel::CRITICAL, $after->level);
    }

    #[Test]
    public function a_resolving_signal_removes_the_signal_it_resolves(): void
    {
        // §10.5.6: removed, not offset. An operator must not read "correction
        // pending" on an order whose correction was applied an hour ago.
        $assessment = $this->scorer->score(
            [
                new Signal(ReasonCode::ADDRESS_CORRECTION_PENDING, self::NOW),
                new Signal(ReasonCode::CORRECTION_APPLIED, self::NOW),
            ],
            LifecycleState::IN_TRANSIT,
            self::NOW,
        );

        self::assertFalse($assessment->hasReason(ReasonCode::ADDRESS_CORRECTION_PENDING));
        self::assertSame(RiskLevel::NONE, $assessment->level);
        self::assertContains(ReasonCode::ADDRESS_CORRECTION_PENDING->value, $assessment->clearedCodes);
    }

    #[Test]
    public function a_confirmed_delivery_clears_the_unreachable_signal(): void
    {
        $assessment = $this->scorer->score(
            [
                new Signal(ReasonCode::INVALID_PHONE, self::NOW),
                new Signal(ReasonCode::SMS_DELIVERED, self::NOW),
            ],
            LifecycleState::ORDER_CREATED,
            self::NOW,
        );

        self::assertFalse($assessment->hasReason(ReasonCode::INVALID_PHONE));
    }

    #[Test]
    public function customer_confirmation_clears_the_unconfirmed_signal(): void
    {
        $assessment = $this->scorer->score(
            [
                new Signal(ReasonCode::NOT_CONFIRMED, self::NOW),
                new Signal(ReasonCode::CUSTOMER_CONFIRMED_DETAILS, self::NOW),
            ],
            LifecycleState::ORDER_CREATED,
            self::NOW,
        );

        self::assertSame(RiskLevel::NONE, $assessment->level);
    }

    #[Test]
    public function old_signals_lose_weight(): void
    {
        // §10.5.5: a failed attempt three weeks ago on a since-rescheduled
        // order should not still be dominating the score.
        $fresh = $this->scorer->score(
            [new Signal(ReasonCode::DELIVERY_FAILED_ONCE, self::NOW)],
            LifecycleState::DELIVERY_FAILED,
            self::NOW,
        );
        $stale = $this->scorer->score(
            [new Signal(ReasonCode::DELIVERY_FAILED_ONCE, self::NOW - 14 * 86_400_000)],
            LifecycleState::DELIVERY_FAILED,
            self::NOW,
        );

        self::assertGreaterThan($stale->score, $fresh->score);
        // One half-life is exactly half the weight.
        self::assertEqualsWithDelta($fresh->score / 2, $stale->score, 0.5);
    }

    #[Test]
    public function a_future_timestamp_is_clamped_rather_than_amplified(): void
    {
        // Device clock skew must not be able to inflate a score.
        $skewed = $this->scorer->score(
            [new Signal(ReasonCode::DELIVERY_FAILED_ONCE, self::NOW + 86_400_000)],
            LifecycleState::DELIVERY_FAILED,
            self::NOW,
        );
        $now = $this->scorer->score(
            [new Signal(ReasonCode::DELIVERY_FAILED_ONCE, self::NOW)],
            LifecycleState::DELIVERY_FAILED,
            self::NOW,
        );

        self::assertSame($now->score, $skewed->score);
    }

    #[Test]
    public function reasons_are_ordered_by_contribution(): void
    {
        // The operator reads the top line first, so it must be the biggest one.
        $assessment = $this->scorer->score(
            [
                new Signal(ReasonCode::NOT_CONFIRMED, self::NOW),
                new Signal(ReasonCode::DELIVERY_FAILED_REPEAT, self::NOW),
                new Signal(ReasonCode::ACTIVE_REVIEW_UNANSWERED, self::NOW),
            ],
            LifecycleState::DELIVERY_FAILED,
            self::NOW,
        );

        $points = array_column($assessment->reasons, 'points');
        $sorted = $points;
        rsort($sorted);
        self::assertSame($sorted, $points);
    }

    #[Test]
    public function scoring_is_pure(): void
    {
        // Same inputs, same output - so a score can be recomputed identically
        // months later while investigating why an order was flagged.
        $signals = [
            new Signal(ReasonCode::CUSTOMER_UNAVAILABLE, self::NOW - 3600_000),
            new Signal(ReasonCode::DELIVERY_FAILED_ONCE, self::NOW - 7200_000),
        ];

        $first = $this->scorer->score($signals, LifecycleState::DELIVERY_FAILED, self::NOW);
        $second = $this->scorer->score($signals, LifecycleState::DELIVERY_FAILED, self::NOW);

        self::assertEquals($first, $second);
    }

    #[Test]
    public function every_signal_the_specification_calls_critical_actually_reaches_critical(): void
    {
        // Found by a real test: DELIVERY_FAILED_REPEAT was weighted at exactly
        // the CRITICAL threshold, so two hours of decay presented it as HIGH. A
        // weight equal to its threshold is a level that can never be reached.
        $criticalSignals = [
            ReasonCode::CANCELLATION_REQUESTED,
            ReasonCode::DID_NOT_ORDER,
            ReasonCode::DELIVERY_FAILED_REPEAT,
        ];

        foreach ($criticalSignals as $code) {
            $fresh = $this->scorer->score(
                [new Signal($code, self::NOW)],
                LifecycleState::DELIVERY_FAILED,
                self::NOW,
            );
            self::assertSame(RiskLevel::CRITICAL, $fresh->level, $code->value . ' when fresh');

            // And still critical after a few hours, which is how long a real
            // order sits between events.
            $aged = $this->scorer->score(
                [new Signal($code, self::NOW - 6 * 3600_000)],
                LifecycleState::DELIVERY_FAILED,
                self::NOW,
            );
            self::assertSame(RiskLevel::CRITICAL, $aged->level, $code->value . ' six hours later');
        }
    }

    #[Test]
    public function no_signal_describes_where_the_customer_lives(): void
    {
        // §10.3 fairness constraint: signals describe this order and this
        // customer's own behaviour. The defence is having no such signal to
        // reach for, so this test guards the catalogue itself.
        $forbidden = ['BARANGAY', 'POSTCODE', 'ZIP', 'AREA', 'ZONE', 'CITY', 'PROVINCE', 'INCOME', 'AGE', 'GENDER'];

        foreach (ReasonCode::cases() as $code) {
            foreach ($forbidden as $word) {
                self::assertStringNotContainsString(
                    $word,
                    $code->value,
                    "reason code {$code->value} looks like a demographic or area proxy",
                );
            }
        }
    }

    #[Test]
    public function operator_text_is_never_accusatory(): void
    {
        // §10.5.4: reason text must be safe to disclose accidentally.
        foreach (ReasonCode::cases() as $code) {
            $text = strtolower($code->explain());
            foreach (['fraud', 'liar', 'suspicious', 'blacklist', 'unreliable', 'bad customer'] as $word) {
                self::assertStringNotContainsString($word, $text, $code->value);
            }
            self::assertNotSame('', $code->explain());
        }
    }

    #[Test]
    public function a_confirmation_clears_what_was_observed_before_it(): void
    {
        $hour = 3_600_000;
        $assessment = $this->scorer->score([
            new Signal(ReasonCode::NOT_CONFIRMED, self::NOW - 5 * $hour),
            new Signal(ReasonCode::ADDRESS_UNCLEAR, self::NOW - 5 * $hour),
            new Signal(ReasonCode::DELIVERY_FAILED_ONCE, self::NOW - 3 * $hour),
            new Signal(ReasonCode::CUSTOMER_UNAVAILABLE, self::NOW - 2 * $hour),
            new Signal(ReasonCode::CUSTOMER_CONFIRMED_DETAILS, self::NOW - $hour),
        ], LifecycleState::IN_TRANSIT, self::NOW);

        self::assertSame(RiskLevel::NONE, $assessment->level);
        self::assertSame([], $assessment->reasons);
    }

    #[Test]
    public function news_after_a_confirmation_raises_the_risk_again(): void
    {
        $hour = 3_600_000;
        $assessment = $this->scorer->score([
            new Signal(ReasonCode::CUSTOMER_CONFIRMED_DETAILS, self::NOW - 3 * $hour),
            new Signal(ReasonCode::DELIVERY_FAILED_ONCE, self::NOW - $hour),
        ], LifecycleState::DELIVERY_FAILED, self::NOW);

        self::assertSame(['DELIVERY_FAILED_ONCE'], array_column($assessment->reasons, 'code'));
    }

    #[Test]
    public function a_yes_never_overrides_a_denial_or_a_cancellation(): void
    {
        $hour = 3_600_000;
        $assessment = $this->scorer->score([
            new Signal(ReasonCode::DID_NOT_ORDER, self::NOW - 3 * $hour),
            new Signal(ReasonCode::CANCELLATION_REQUESTED, self::NOW - 3 * $hour),
            new Signal(ReasonCode::INCOMPLETE_ADDRESS, self::NOW - 3 * $hour),
            new Signal(ReasonCode::CUSTOMER_CONFIRMED_DETAILS, self::NOW - $hour),
        ], LifecycleState::ORDER_CREATED, self::NOW);

        self::assertEqualsCanonicalizing(
            ['DID_NOT_ORDER', 'CANCELLATION_REQUESTED', 'INCOMPLETE_ADDRESS'],
            array_column($assessment->reasons, 'code'),
        );
    }
}
