<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Order\Transition;
use Rts\Domain\Order\TransitionSource;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Risk\RiskScorer;
use Rts\Domain\Risk\RiskWeights;
use Rts\Domain\Risk\Signal;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Slice 2's actual claim: a stored order scores itself.
 *
 * No caller hands in signals. The order, the customer record and the order's
 * own timeline are the input.
 */
final class SignalDerivationFromStoredDataTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App($db, Gates::allClosed(), new FakeSmsTransport(self::NOW));
    }

    private function store(
        string $orderId = 'ord_1',
        LifecycleState $state = LifecycleState::ORDER_CREATED,
        string $phone = '+639000000101',
        string $addressLine = 'Unit 1, 123 Sample Street',
        string $barangay = 'Poblacion',
        string $city = 'Makati',
        string $province = 'Metro Manila',
    ): Order {
        $this->app->customers->save(new Customer('cus_' . $orderId, 'Maria Santos', $phone));
        $order = new Order(
            orderId: $orderId,
            customerId: 'cus_' . $orderId,
            lifecycleState: $state,
            riskLevel: RiskLevel::NONE,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: $addressLine,
            barangay: $barangay,
            cityMunicipality: $city,
            province: $province,
            createdAtMillis: self::NOW - 86_400_000,
        );
        $this->app->orders->save($order);

        return $order;
    }

    /** @return list<string> */
    private function derivedCodes(Order $order): array
    {
        return array_map(
            static fn (Signal $s): string => $s->code->value,
            $this->app->risk->deriveSignals($order, self::NOW),
        );
    }

    #[Test]
    public function a_complete_new_order_scores_low_from_its_own_data(): void
    {
        $order = $this->store();

        $assessment = $this->app->risk->assess($order, self::NOW);

        self::assertSame([ReasonCode::NOT_CONFIRMED->value], $this->derivedCodes($order));
        self::assertSame(RiskLevel::LOW, $assessment->level);
        self::assertFalse($assessment->level->warrantsIntervention());
    }

    #[Test]
    public function an_order_missing_address_components_scores_itself_higher(): void
    {
        $order = $this->store(barangay: '', province: '  ');

        $assessment = $this->app->risk->assess($order, self::NOW);

        self::assertContains(ReasonCode::INCOMPLETE_ADDRESS->value, $this->derivedCodes($order));
        self::assertTrue($assessment->level->warrantsIntervention());
        self::assertStringContainsString('address', strtolower(implode(' ', $assessment->explanations())));
    }

    #[Test]
    public function an_order_whose_customer_has_an_unusable_number_derives_invalid_phone(): void
    {
        $order = $this->store(phone: '+63000000101');

        $assessment = $this->app->risk->assess($order, self::NOW);

        self::assertContains(ReasonCode::INVALID_PHONE->value, $this->derivedCodes($order));
        self::assertTrue($assessment->level->warrantsIntervention());
    }

    #[Test]
    public function a_delivery_receipt_reporting_failure_derives_invalid_phone(): void
    {
        $order = $this->store();
        $this->app->messages->recordOutbound(
            new OutboundMessage('msg_1', '+639000000101', 'hello', self::NOW, self::NOW + 3600_000),
            'ord_1',
            'cus_ord_1',
            MessageStatus::SENT,
        );
        $this->app->messages->updateStatus('msg_1', MessageStatus::DELIVERY_FAILED, 'handset unreachable');

        self::assertContains(ReasonCode::INVALID_PHONE->value, $this->derivedCodes($order));
    }

    #[Test]
    public function a_confirmed_receipt_clears_the_unreachable_signal_end_to_end(): void
    {
        // The clearing rule, exercised through stored data rather than
        // hand-fed signals.
        $order = $this->store(phone: '+63000000101');
        $this->app->messages->recordOutbound(
            new OutboundMessage('msg_1', '+63000000101', 'hello', self::NOW, self::NOW + 3600_000),
            'ord_1',
            'cus_ord_1',
            MessageStatus::SENT,
        );
        $this->app->messages->updateStatus('msg_1', MessageStatus::DELIVERED, '');

        $assessment = $this->app->risk->assess($order, self::NOW);

        self::assertContains(ReasonCode::SMS_DELIVERED->value, $this->derivedCodes($order));
        self::assertFalse(
            $assessment->hasReason(ReasonCode::INVALID_PHONE),
            'a confirmed receipt clears the unreachable signal',
        );
    }

    #[Test]
    public function delivery_unknown_leaves_the_order_exactly_as_it_was(): void
    {
        // DELIVERY_UNKNOWN is a normal terminal state, not evidence of
        // anything. It must neither raise nor lower a score.
        $order = $this->store();
        $before = $this->app->risk->assess($order, self::NOW);

        $this->app->messages->recordOutbound(
            new OutboundMessage('msg_1', '+639000000101', 'hello', self::NOW, self::NOW + 3600_000),
            'ord_1',
            'cus_ord_1',
            MessageStatus::SENT,
        );
        $this->app->messages->updateStatus('msg_1', MessageStatus::DELIVERY_UNKNOWN, '');

        $after = $this->app->risk->assess($order, self::NOW);

        self::assertSame($before->score, $after->score);
        self::assertSame($before->level, $after->level);
    }

    #[Test]
    public function failed_attempts_are_counted_from_the_orders_own_timeline(): void
    {
        $order = $this->store(state: LifecycleState::OUT_FOR_DELIVERY);

        $this->app->orderService->applyTransition($order, new Transition(
            LifecycleState::DELIVERY_FAILED,
            TransitionSource::JNT,
            'jnt_fail_1',
            'courier',
            self::NOW - 7200_000,
        ));

        self::assertContains(ReasonCode::DELIVERY_FAILED_ONCE->value, $this->derivedCodes($order));
        self::assertTrue($this->app->risk->assess($order, self::NOW)->level->warrantsIntervention());
    }

    #[Test]
    public function a_second_failed_attempt_escalates_the_order_to_critical(): void
    {
        $order = $this->store(state: LifecycleState::OUT_FOR_DELIVERY);

        // Two attempts, recorded the way a courier feed records them.
        foreach (['jnt_fail_1', 'jnt_fail_2'] as $i => $eventId) {
            $order->lifecycleState = LifecycleState::DELIVERY_ATTEMPT;
            $this->app->orders->save($order);
            $this->app->orderService->applyTransition($order, new Transition(
                LifecycleState::DELIVERY_FAILED,
                TransitionSource::JNT,
                $eventId,
                'courier',
                self::NOW - (7200_000 * ($i + 1)),
            ));
        }

        $assessment = $this->app->risk->assess($order, self::NOW);

        self::assertContains(ReasonCode::DELIVERY_FAILED_REPEAT->value, $this->derivedCodes($order));
        self::assertSame(RiskLevel::CRITICAL, $assessment->level);
    }

    #[Test]
    public function a_rejected_courier_event_does_not_count_as_an_attempt(): void
    {
        // A redelivered or out-of-order event must not inflate the count that
        // decides whether an order is CRITICAL.
        $order = $this->store(state: LifecycleState::OUT_FOR_DELIVERY);
        $transition = new Transition(
            LifecycleState::DELIVERY_FAILED,
            TransitionSource::JNT,
            'jnt_fail_1',
            'courier',
            self::NOW,
        );

        $this->app->orderService->applyTransition($order, $transition);
        $this->app->orderService->applyTransition($order, $transition);
        $this->app->orderService->applyTransition($order, $transition);

        self::assertContains(ReasonCode::DELIVERY_FAILED_ONCE->value, $this->derivedCodes($order));
        self::assertNotContains(ReasonCode::DELIVERY_FAILED_REPEAT->value, $this->derivedCodes($order));
    }

    #[Test]
    public function a_missing_customer_record_fails_closed(): void
    {
        // Failing open here would mean an order with no contact record looks
        // healthy, which is the opposite of the truth.
        $order = $this->store();
        $this->app->db->pdo->exec("DELETE FROM customers WHERE customer_id = 'cus_ord_1'");

        self::assertContains(ReasonCode::INVALID_PHONE->value, $this->derivedCodes($order));
    }

    #[Test]
    public function assessing_the_book_returns_what_needs_attention(): void
    {
        $this->store('ord_ok', LifecycleState::ORDER_CONFIRMED);
        $this->store('ord_bad', LifecycleState::ORDER_CREATED, barangay: '', province: '');

        $result = $this->app->risk->assessAll(self::NOW);

        self::assertSame(2, $result['assessed']);
        self::assertSame(1, $result['atRisk']);
        self::assertSame(RiskLevel::NONE, $this->app->orders->find('ord_ok')->riskLevel);
    }

    #[Test]
    public function derived_signals_score_identically_to_the_same_signals_supplied_by_hand(): void
    {
        // REGRESSION GUARD. Slice 1's scoring must be untouched: derivation
        // changes where signals come from, never what they are worth.
        $order = $this->store(
            state: LifecycleState::OUT_FOR_DELIVERY,
            phone: '+63000000101',
        );
        $this->app->orderService->applyTransition($order, new Transition(
            LifecycleState::DELIVERY_FAILED,
            TransitionSource::JNT,
            'jnt_fail_1',
            'courier',
            self::NOW,
        ));

        $derived = $this->app->risk->deriveSignals($order, self::NOW);
        $byHand = [
            // A malformed number is observed at evaluation time: it is wrong
            // until corrected, so it does not decay (2026-12-14).
            new Signal(ReasonCode::INVALID_PHONE, self::NOW),
            new Signal(ReasonCode::DELIVERY_FAILED_ONCE, self::NOW),
        ];

        $scorer = new RiskScorer(RiskWeights::placeholder());
        $fromDerived = $scorer->score($derived, $order->lifecycleState, self::NOW);
        $fromHand = $scorer->score($byHand, $order->lifecycleState, self::NOW);

        self::assertSame($fromHand->score, $fromDerived->score);
        self::assertSame($fromHand->level, $fromDerived->level);
        self::assertSame(
            array_column($fromHand->reasons, 'code'),
            array_column($fromDerived->reasons, 'code'),
        );
    }

    #[Test]
    public function an_ageing_signal_loses_weight_between_assessments(): void
    {
        // Decay, through the real path: the same stored order, evaluated later.
        $order = $this->store(state: LifecycleState::OUT_FOR_DELIVERY);
        $this->app->orderService->applyTransition($order, new Transition(
            LifecycleState::DELIVERY_FAILED,
            TransitionSource::JNT,
            'jnt_fail_1',
            'courier',
            self::NOW,
        ));

        $fresh = $this->app->risk->assess($order, self::NOW);
        $later = $this->app->risk->assess($order, self::NOW + 14 * 86_400_000);

        self::assertLessThan($fresh->score, $later->score);
        self::assertEqualsWithDelta($fresh->score / 2, $later->score, 1.0, 'one half-life halves the weight');
    }
}
