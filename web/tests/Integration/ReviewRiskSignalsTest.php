<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Risk\ReasonCode;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The two signals slice 6 unlocks (CLAUDE.md §10.3, §6.6).
 *
 * `CORRECTION_APPLIED` only when a correction actually landed, and
 * `ACTIVE_REVIEW_UNANSWERED` only where the platform genuinely asked a
 * question - never as a general penalty for silence.
 */
final class ReviewRiskSignalsTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;
    private const DAY = 24 * self::HOUR;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App($db, Gates::allClosed(), new FakeSmsTransport(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
    }

    private function order(
        string $orderId = 'ord_1',
        LifecycleState $state = LifecycleState::ORDER_CREATED,
    ): Order {
        $order = new Order(
            orderId: $orderId,
            customerId: 'cus_1',
            lifecycleState: $state,
            riskLevel: RiskLevel::NONE,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: 'Unit 1',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        );
        $this->app->orders->save($order);

        return $order;
    }

    /** @param array<string,string> $fields */
    private function correct(string $orderId, array $fields, int $atMillis): string
    {
        $mint = $this->app->reviewTokenService->mint($orderId, self::NOW, 'corr');
        $outcome = $this->app->review->submit(
            $mint->rawToken,
            ['action' => 'CORRECTION_REQUESTED'] + $fields,
            $atMillis,
        );

        return $outcome->requestIds[0];
    }

    // ------------------------------------------------------ CORRECTION_APPLIED

    #[Test]
    public function a_submitted_correction_raises_risk_and_does_not_claim_to_be_applied(): void
    {
        $order = $this->order();
        $this->correct('ord_1', [ChangeField::BARANGAY->value => 'San Antonio'], self::NOW + self::HOUR);

        $assessment = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (2 * self::HOUR));

        self::assertTrue($assessment->hasReason(ReasonCode::ADDRESS_CORRECTION_PENDING));
        self::assertNotContains(ReasonCode::ADDRESS_CORRECTION_PENDING->value, $assessment->clearedCodes);
    }

    #[Test]
    public function an_approved_but_unapplied_correction_still_does_not_produce_correction_applied(): void
    {
        // Approving says a person agreed. It does not say the parcel is now
        // going to the right place.
        $this->order();
        $requestId = $this->correct('ord_1', [ChangeField::BARANGAY->value => 'San Antonio'], self::NOW + self::HOUR);
        $this->app->changes->approve($requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));

        $assessment = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (3 * self::HOUR));

        self::assertTrue($assessment->hasReason(ReasonCode::ADDRESS_CORRECTION_PENDING));
        self::assertSame([], $assessment->clearedCodes);
    }

    #[Test]
    public function applying_the_correction_clears_the_pending_signal(): void
    {
        $this->order();
        $requestId = $this->correct('ord_1', [ChangeField::BARANGAY->value => 'San Antonio'], self::NOW + self::HOUR);
        $before = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (2 * self::HOUR));

        $this->app->changes->approve($requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));
        $this->app->changes->apply($requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        $after = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (4 * self::HOUR));

        // Resolved, not offset (§10.5.6): the pending signal is gone, not
        // cancelled out by a negative one.
        self::assertFalse($after->hasReason(ReasonCode::ADDRESS_CORRECTION_PENDING));
        self::assertContains(ReasonCode::ADDRESS_CORRECTION_PENDING->value, $after->clearedCodes);
        self::assertLessThan($before->score, $after->score);
    }

    #[Test]
    public function a_rejected_correction_produces_no_applied_signal_and_no_pending_one(): void
    {
        $this->order();
        $requestId = $this->correct('ord_1', [ChangeField::BARANGAY->value => 'San Antonio'], self::NOW + self::HOUR);
        $this->app->changes->reject($requestId, 'agent_1', self::NOW + (2 * self::HOUR), 'could not verify');

        $assessment = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (3 * self::HOUR));

        self::assertFalse($assessment->hasReason(ReasonCode::ADDRESS_CORRECTION_PENDING));
        self::assertSame([], $assessment->clearedCodes);
    }

    #[Test]
    public function one_applied_correction_does_not_clear_another_that_is_still_pending(): void
    {
        // §10.3 says CORRECTION_APPLIED clears "the matching" pending signal.
        // An applied barangay change must not make an outstanding phone
        // correction look resolved.
        $this->order();
        $mint = $this->app->reviewTokenService->mint('ord_1', self::NOW, 'corr');
        $this->app->review->submit($mint->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::CONTACT_NUMBER->value => '0917 123 4567',
        ], self::NOW + self::HOUR);

        $barangay = null;
        foreach ($this->app->changeRequests->forOrder('ord_1') as $request) {
            if ($request->field === ChangeField::BARANGAY) {
                $barangay = $request;
            }
        }

        $this->app->changes->approve($barangay->requestId, 'supervisor_1', self::NOW + (2 * self::HOUR));
        $this->app->changes->apply($barangay->requestId, 'agent_1', self::NOW + (3 * self::HOUR));

        $assessment = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (4 * self::HOUR));

        self::assertFalse($assessment->hasReason(ReasonCode::ADDRESS_CORRECTION_PENDING));
        self::assertTrue($assessment->hasReason(ReasonCode::CONTACT_CORRECTION_PENDING));
        self::assertSame([], $assessment->clearedCodes);
    }

    #[Test]
    public function an_order_with_no_change_requests_has_no_correction_signals(): void
    {
        $order = $this->order();
        $assessment = $this->app->risk->assess($order, self::NOW + self::HOUR);

        foreach ([
            ReasonCode::ADDRESS_CORRECTION_PENDING,
            ReasonCode::CONTACT_CORRECTION_PENDING,
            ReasonCode::RECIPIENT_CORRECTION_PENDING,
            ReasonCode::CORRECTION_APPLIED,
        ] as $code) {
            self::assertFalse($assessment->hasReason($code), $code->value);
        }
        self::assertSame([], $assessment->clearedCodes);
    }

    #[Test]
    public function a_pending_address_correction_is_critical_once_dispatched(): void
    {
        // §10.3: high before dispatch, critical after. The parcel is moving to
        // an address the customer has already told us is wrong.
        $this->order('ord_moving', LifecycleState::IN_TRANSIT);
        $this->correct('ord_moving', [ChangeField::BARANGAY->value => 'San Antonio'], self::NOW + self::HOUR);

        $assessment = $this->app->risk->assess(
            $this->app->orders->find('ord_moving'),
            self::NOW + (2 * self::HOUR),
        );

        self::assertSame(RiskLevel::CRITICAL, $assessment->level);
    }

    // ------------------------------------------- ACTIVE_REVIEW_UNANSWERED

    #[Test]
    public function silence_on_an_ordinary_order_is_never_a_signal(): void
    {
        // §6.6: the awareness SMS tells the customer no action is needed.
        // Scoring them for taking none would be incoherent and unfair, and
        // would bury genuinely at-risk orders under satisfied ones.
        $this->order('ord_quiet', LifecycleState::ORDER_CREATED);
        $this->app->reviewTokenService->mint('ord_quiet', self::NOW, 'corr');

        $assessment = $this->app->risk->assess(
            $this->app->orders->find('ord_quiet'),
            self::NOW + (30 * self::DAY),
        );

        self::assertFalse($assessment->hasReason(ReasonCode::ACTIVE_REVIEW_UNANSWERED));
    }

    #[Test]
    public function an_unanswered_active_review_raises_the_signal_once_the_window_passes(): void
    {
        $this->order('ord_asked', LifecycleState::ORDER_REVIEW_REQUIRED);
        $this->app->reviewTokenService->mint('ord_asked', self::NOW, 'corr');

        $assessment = $this->app->risk->assess(
            $this->app->orders->find('ord_asked'),
            self::NOW + (2 * self::DAY),
        );

        self::assertTrue($assessment->hasReason(ReasonCode::ACTIVE_REVIEW_UNANSWERED));
    }

    #[Test]
    public function the_signal_does_not_fire_before_the_window_elapses(): void
    {
        $this->order('ord_asked', LifecycleState::ORDER_REVIEW_REQUIRED);
        $this->app->reviewTokenService->mint('ord_asked', self::NOW, 'corr');

        $assessment = $this->app->risk->assess(
            $this->app->orders->find('ord_asked'),
            self::NOW + (2 * self::HOUR),
        );

        self::assertFalse($assessment->hasReason(ReasonCode::ACTIVE_REVIEW_UNANSWERED));
    }

    #[Test]
    public function the_signal_needs_a_token_to_have_been_issued(): void
    {
        // No token means no question was actually asked, whatever the state
        // says.
        $this->order('ord_asked', LifecycleState::ORDER_REVIEW_REQUIRED);

        $assessment = $this->app->risk->assess(
            $this->app->orders->find('ord_asked'),
            self::NOW + (5 * self::DAY),
        );

        self::assertFalse($assessment->hasReason(ReasonCode::ACTIVE_REVIEW_UNANSWERED));
    }

    #[Test]
    public function any_submission_answers_the_question(): void
    {
        $this->order('ord_asked', LifecycleState::ORDER_REVIEW_REQUIRED);
        $mint = $this->app->reviewTokenService->mint('ord_asked', self::NOW, 'corr');
        $this->app->review->submit($mint->rawToken, ['action' => 'CONFIRMED'], self::NOW + self::HOUR);

        $assessment = $this->app->risk->assess(
            $this->app->orders->find('ord_asked'),
            self::NOW + (5 * self::DAY),
        );

        self::assertFalse($assessment->hasReason(ReasonCode::ACTIVE_REVIEW_UNANSWERED));
    }

    #[Test]
    public function a_confirmation_clears_the_signal_outright(): void
    {
        // ORDER_REVIEWED clears both NOT_CONFIRMED and
        // ACTIVE_REVIEW_UNANSWERED (§10.3).
        $this->order('ord_asked', LifecycleState::ORDER_REVIEW_REQUIRED);
        $mint = $this->app->reviewTokenService->mint('ord_asked', self::NOW, 'corr');

        // 36 hours: past the 24-hour review window, inside the 48-hour token
        // life. The two are close together by design - §17.3 wants a short
        // expiry - and a customer who answers later still has the SMS route,
        // which §7.4 makes a first-class way to confirm.
        $late = self::NOW + (36 * self::HOUR);

        $before = $this->app->risk->assess($this->app->orders->find('ord_asked'), $late);
        self::assertTrue($before->hasReason(ReasonCode::ACTIVE_REVIEW_UNANSWERED));

        $this->app->review->submit($mint->rawToken, ['action' => 'CONFIRMED'], $late);

        $after = $this->app->risk->assess($this->app->orders->find('ord_asked'), $late);

        self::assertFalse($after->hasReason(ReasonCode::ACTIVE_REVIEW_UNANSWERED));
        self::assertContains(ReasonCode::ACTIVE_REVIEW_UNANSWERED->value, $after->clearedCodes);
        self::assertLessThan($before->score, $after->score);
    }

    #[Test]
    public function viewing_the_form_without_submitting_is_not_an_answer(): void
    {
        // Opening the page is not responding to the question. The platform
        // asked for an action and has not had one.
        $this->order('ord_asked', LifecycleState::ORDER_REVIEW_REQUIRED);
        $mint = $this->app->reviewTokenService->mint('ord_asked', self::NOW, 'corr');
        $this->app->review->view($mint->rawToken, self::NOW + self::HOUR);

        $assessment = $this->app->risk->assess(
            $this->app->orders->find('ord_asked'),
            self::NOW + (5 * self::DAY),
        );

        self::assertTrue($assessment->hasReason(ReasonCode::ACTIVE_REVIEW_UNANSWERED));
    }

    // ------------------------------------------------ existing signals still work

    #[Test]
    public function the_stored_data_signals_are_unaffected(): void
    {
        $order = new Order(
            orderId: 'ord_gap',
            customerId: 'cus_1',
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: '100.00',
            currency: 'PHP',
            addressLine: 'Unit 1',
            barangay: '',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [],
        );
        $this->app->orders->save($order);

        $assessment = $this->app->risk->assess($order, self::NOW);

        self::assertTrue($assessment->hasReason(ReasonCode::INCOMPLETE_ADDRESS));
        self::assertTrue($assessment->hasReason(ReasonCode::NOT_CONFIRMED));
    }

    #[Test]
    public function the_inbound_signals_are_unaffected(): void
    {
        $this->order();
        $this->app->inbound->process(
            new \Rts\Domain\Messaging\InboundMessage('d1', '+639000000101', 'wala ako sa bahay bukas', self::NOW),
            self::NOW,
        );

        $assessment = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + self::HOUR);

        self::assertTrue($assessment->hasReason(ReasonCode::CUSTOMER_UNAVAILABLE));
    }

    #[Test]
    public function a_correction_by_sms_and_one_by_form_do_not_double_count(): void
    {
        // Both routes raise ADDRESS_CORRECTION_PENDING. An order should read as
        // "an address correction is waiting", not as twice the risk because the
        // customer said it in two places.
        $this->order();
        $this->app->inbound->process(
            new \Rts\Domain\Messaging\InboundMessage('d1', '+639000000101', 'mali ang address', self::NOW),
            self::NOW,
        );
        $this->correct('ord_1', [ChangeField::BARANGAY->value => 'San Antonio'], self::NOW + self::HOUR);

        $assessment = $this->app->risk->assess($this->app->orders->find('ord_1'), self::NOW + (2 * self::HOUR));

        $pending = array_filter(
            $assessment->reasons,
            static fn (array $r): bool => $r['code'] === ReasonCode::ADDRESS_CORRECTION_PENDING->value,
        );

        self::assertCount(1, $pending, 'the same signal must not be counted twice');
    }
}
