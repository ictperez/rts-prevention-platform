<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Risk signals derived from classified replies (catalogue §11).
 *
 * A customer who texts "wala ako sa bahay bukas" has told the platform the
 * parcel will fail, hours before it does. That is what these signals capture -
 * and what the six stored-data signals from slice 2 could never see.
 */
final class InboundRiskSignalsTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private App $app;

    protected function setUp(): void
    {
        $this->useGates(Gates::allClosed());
    }

    private function useGates(Gates $gates): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App($db, $gates, new FakeSmsTransport(self::NOW));
        $this->app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $this->app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
    }

    private function order(
        string $orderId = 'ord_1',
        LifecycleState $state = LifecycleState::ORDER_CREATED,
        string $barangay = 'Poblacion',
    ): Order {
        $order = new Order(
            orderId: $orderId,
            customerId: 'cus_1',
            lifecycleState: $state,
            riskLevel: RiskLevel::NONE,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: 'Unit 1',
            barangay: $barangay,
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        );
        $this->app->orderService->recordNewOrder($order, self::NOW, 'intake_' . $orderId);

        return $order;
    }

    private function send(string $body): \Rts\Application\InboundResult
    {
        return $this->app->inbound->process(
            new InboundMessage('dmsg_' . bin2hex(random_bytes(6)), '+639000000101', $body, self::NOW + self::HOUR),
            self::NOW + self::HOUR,
        );
    }

    private function assessmentAfter(string $body): \Rts\Domain\Risk\RiskAssessment
    {
        $this->order();
        $this->send($body);

        return $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (2 * self::HOUR));
    }

    // ------------------------------------------- the newly supported signals

    #[Test]
    public function a_denial_of_the_order_produces_did_not_order(): void
    {
        $assessment = $this->assessmentAfter('wala akong order');

        self::assertTrue($assessment->hasReason(ReasonCode::DID_NOT_ORDER));
        self::assertSame(RiskLevel::CRITICAL, $assessment->level);
    }

    #[Test]
    public function a_cancellation_request_produces_cancellation_requested(): void
    {
        $assessment = $this->assessmentAfter('cancel po');

        self::assertTrue($assessment->hasReason(ReasonCode::CANCELLATION_REQUESTED));
        self::assertSame(RiskLevel::CRITICAL, $assessment->level);
    }

    #[Test]
    public function stated_unavailability_produces_customer_unavailable(): void
    {
        $assessment = $this->assessmentAfter('wala ako sa bahay bukas');

        self::assertTrue($assessment->hasReason(ReasonCode::CUSTOMER_UNAVAILABLE));
        self::assertTrue($assessment->level->warrantsIntervention());
    }

    #[Test]
    public function a_confirmation_produces_customer_confirmed_details_and_clears_not_confirmed(): void
    {
        // The one risk-*reducing* inbound signal. A model that only ever adds
        // risk flags everything. The awareness message has to have actually
        // gone out (to the fake transport here) for the reply to answer it.
        $this->useGates(Gates::withSmsSendingOpenForTests());
        $order = $this->order();
        $before = $this->app->risk->assess($order, self::NOW);
        self::assertTrue($before->hasReason(ReasonCode::NOT_CONFIRMED));

        $this->send('TAMA PO');

        $after = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (2 * self::HOUR));

        // A resolving signal scores no points and therefore appears in
        // clearedCodes rather than in reasons - §10.5.6 wants the signal
        // *removed*, not offset, so an operator never reads "no confirmation
        // yet" on an order the customer confirmed an hour ago.
        self::assertContains(ReasonCode::NOT_CONFIRMED->value, $after->clearedCodes);
        self::assertFalse($after->hasReason(ReasonCode::NOT_CONFIRMED));
        self::assertLessThan($before->score, $after->score);

        // And the signal itself is derivable - the confirmation is on the
        // record, not merely implied by an absence.
        self::assertContains(
            ReasonCode::CUSTOMER_CONFIRMED_DETAILS->value,
            array_column($this->app->conversations->riskSignalsForOrder('ord_1'), 'code'),
        );
    }

    #[Test]
    public function an_address_correction_produces_address_correction_pending(): void
    {
        $assessment = $this->assessmentAfter('mali ang address ko');

        self::assertTrue($assessment->hasReason(ReasonCode::ADDRESS_CORRECTION_PENDING));
    }

    #[Test]
    public function a_phone_correction_produces_contact_correction_pending(): void
    {
        $assessment = $this->assessmentAfter('wrong number po');

        self::assertTrue($assessment->hasReason(ReasonCode::CONTACT_CORRECTION_PENDING));
    }

    #[Test]
    public function a_recipient_correction_produces_recipient_correction_pending(): void
    {
        $assessment = $this->assessmentAfter('iba ang tatanggap');

        self::assertTrue($assessment->hasReason(ReasonCode::RECIPIENT_CORRECTION_PENDING));
    }

    // ----------------------------------------------- no signal without evidence

    #[Test]
    public function an_opt_out_contributes_no_risk_signal_at_all(): void
    {
        // Withdrawing consent to messaging says nothing about willingness to
        // accept the parcel. Treating it as risk would penalise a customer for
        // exercising a right.
        $order = $this->order();
        $before = $this->app->risk->assess($order, self::NOW);

        $this->send('STOP');

        $after = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW);

        self::assertSame($before->level, $after->level);
        foreach ($after->reasons as $reason) {
            self::assertNotSame('OPT_OUT', $reason['code']);
        }
    }

    #[Test]
    public function neutral_intents_contribute_nothing(): void
    {
        foreach (['nasaan na', 'pa track po', 'paki tawag po'] as $body) {
            $db = Database::inMemory();
            $db->migrate();
            $app = new App($db, Gates::allClosed(), new FakeSmsTransport(self::NOW));
            $app->templates->save(OrderConfirmationTemplate::default(self::NOW));
            $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
            $order = new Order(
                orderId: 'ord_1', customerId: 'cus_1', lifecycleState: LifecycleState::ORDER_CREATED,
                riskLevel: RiskLevel::NONE, codAmount: '1250.00', currency: 'PHP',
                addressLine: 'Unit 1', barangay: 'Poblacion', cityMunicipality: 'Makati',
                province: 'Metro Manila', createdAtMillis: self::NOW,
                items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
            );
            $app->orders->save($order);
            $before = $app->risk->assess($order, self::NOW);

            $app->inbound->process(
                new InboundMessage('d_' . bin2hex(random_bytes(4)), '+639000000101', $body, self::NOW),
                self::NOW,
            );
            $after = $app->risk->assess($app->orders->find('ord_1'), self::NOW);

            self::assertSame($before->score, $after->score, "for: $body");
        }
    }

    #[Test]
    public function an_unclassifiable_message_contributes_nothing(): void
    {
        $order = $this->order();
        $before = $this->app->risk->assess($order, self::NOW);

        $this->send('?!?!');

        $after = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW);

        self::assertSame($before->score, $after->score);
    }

    #[Test]
    public function the_five_undeliverable_signals_are_still_not_derived(): void
    {
        // Honest absence. Each needs something the specification does not yet
        // define, and inventing a rule for any of them would be inventing a
        // business rule nobody approved.
        $assessment = $this->assessmentAfter('magkano po ang shipping? ang hirap pumunta dito');

        foreach ([
            ReasonCode::COMMS_INDICATE_DIFFICULTY,
            ReasonCode::RESCHEDULE_CONFIRMED,
            ReasonCode::NO_RESPONSE_TO_CRITICAL,
            ReasonCode::CORRECTION_APPLIED,
            ReasonCode::ACTIVE_REVIEW_UNANSWERED,
        ] as $code) {
            self::assertFalse($assessment->hasReason($code), $code->value . ' must not be guessed at');
        }
    }

    #[Test]
    public function a_scheduling_proposal_alone_does_not_claim_a_reschedule_was_agreed(): void
    {
        // §11 attaches RESCHEDULE_CONFIRMED to an *agreed* reschedule. Nothing
        // has been agreed - the courier has not been asked, and what J&T
        // supports is UNKNOWN.
        $assessment = $this->assessmentAfter('pwede ba sa Sabado');

        self::assertFalse($assessment->hasReason(ReasonCode::RESCHEDULE_CONFIRMED));
    }

    // ------------------------------------- regression: the six stored-data signals

    #[Test]
    public function not_confirmed_still_derives_from_the_lifecycle_state(): void
    {
        $order = $this->order();

        self::assertTrue($this->app->risk->assess($order, self::NOW)->hasReason(ReasonCode::NOT_CONFIRMED));
    }

    #[Test]
    public function incomplete_address_still_derives_from_the_order(): void
    {
        $order = $this->order('ord_gap', LifecycleState::ORDER_CREATED, '');

        self::assertTrue($this->app->risk->assess($order, self::NOW)->hasReason(ReasonCode::INCOMPLETE_ADDRESS));
    }

    #[Test]
    public function invalid_phone_still_derives_from_the_stored_number(): void
    {
        $this->app->customers->save(new Customer('cus_bad', 'Pedro Ramos', '0917'));
        $order = new Order(
            orderId: 'ord_bad', customerId: 'cus_bad', lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE, codAmount: '100.00', currency: 'PHP',
            addressLine: 'Unit 1', barangay: 'Poblacion', cityMunicipality: 'Makati',
            province: 'Metro Manila', createdAtMillis: self::NOW,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '100.00']],
        );
        $this->app->orders->save($order);

        self::assertTrue($this->app->risk->assess($order, self::NOW)->hasReason(ReasonCode::INVALID_PHONE));
    }

    #[Test]
    public function repeated_delivery_failure_still_derives_from_the_timeline(): void
    {
        $order = $this->order('ord_fail');

        foreach ([0, 1] as $attempt) {
            $order->lifecycleState = LifecycleState::DELIVERY_ATTEMPT;
            $this->app->orders->save($order);
            $this->app->orderService->applyTransition($order, new \Rts\Domain\Order\Transition(
                LifecycleState::DELIVERY_FAILED,
                \Rts\Domain\Order\TransitionSource::JNT,
                'fail_' . $attempt,
                'courier',
                self::NOW + ($attempt * self::HOUR),
            ));
        }

        $assessment = $this->app->risk->assess($order, self::NOW + (3 * self::HOUR));

        self::assertTrue($assessment->hasReason(ReasonCode::DELIVERY_FAILED_REPEAT));
        self::assertSame(RiskLevel::CRITICAL, $assessment->level);
    }

    #[Test]
    public function stored_and_inbound_signals_combine_in_one_score(): void
    {
        // The two families are not separate models. An order with a gap in its
        // address AND a customer saying they will be out is worse than either.
        $order = $this->order('ord_both', LifecycleState::ORDER_CREATED, '');
        $addressOnly = $this->app->risk->assess($order, self::NOW);

        $this->app->inbound->process(
            new InboundMessage('dmsg_x', '+639000000101', 'wala ako sa bahay bukas', self::NOW + self::HOUR),
            self::NOW + self::HOUR,
        );
        $both = $this->app->risk->assess($this->app->orders->find('ord_both'), self::NOW + self::HOUR);

        self::assertTrue($both->hasReason(ReasonCode::INCOMPLETE_ADDRESS));
        self::assertTrue($both->hasReason(ReasonCode::CUSTOMER_UNAVAILABLE));
        self::assertGreaterThan($addressOnly->score, $both->score);
    }

    #[Test]
    public function a_signal_is_not_double_counted_on_repeated_assessment(): void
    {
        $this->order();
        $this->send('wala ako sa bahay bukas');

        $first = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (2 * self::HOUR));
        $second = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (2 * self::HOUR));

        self::assertSame($first->score, $second->score);
        self::assertCount(count($first->reasons), $second->reasons);
    }

    #[Test]
    public function a_confirmation_cannot_answer_a_message_that_was_never_sent(): void
    {
        // Gate closed: the awareness message sits in the outbox and the
        // customer never saw it. "TAMA PO" can therefore not be confirming
        // it, and must not clear NOT_CONFIRMED (§9.3: a keyword means what the
        // platform last *asked*, and an unsent message asked nothing).
        $order = $this->order();

        $result = $this->send('TAMA PO');
        $after = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (2 * self::HOUR));

        self::assertSame('ord_1', $result->order?->orderId, 'the reply is still matched to the order');
        self::assertTrue($after->hasReason(ReasonCode::NOT_CONFIRMED));
        self::assertNotContains(
            ReasonCode::CUSTOMER_CONFIRMED_DETAILS->value,
            array_column($this->app->conversations->riskSignalsForOrder('ord_1'), 'code'),
        );
    }
}
