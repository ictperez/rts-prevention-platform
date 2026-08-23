<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Order\Transition;
use Rts\Domain\Order\TransitionOutcome;
use Rts\Domain\Order\TransitionSource;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Risk\Signal;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * A whole order journey, with no Android device anywhere in it.
 *
 * This is the test that proves the point of the slice: the RTS application can
 * be built and exercised end to end - lifecycle, risk, messaging, customer
 * reply - without a phone, a SIM, or a single real SMS.
 */
final class OrderJourneyTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App($db, Gates::allClosed(), new FakeSmsTransport(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+63000000101'));
    }

    private function newOrder(LifecycleState $state = LifecycleState::ORDER_CREATED): Order
    {
        $order = new Order(
            orderId: 'ord_1',
            customerId: 'cus_1',
            lifecycleState: $state,
            riskLevel: RiskLevel::NONE,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: 'Unit 1, 123 Sample Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
        );
        $this->app->orders->save($order);

        return $order;
    }

    #[Test]
    public function an_order_moves_through_the_lifecycle_and_is_rescored_at_each_step(): void
    {
        $order = $this->newOrder();

        // Risk is recalculated on every relevant event, not on a schedule: a
        // failure that raises an order to CRITICAL six hours before a nightly
        // batch runs is a prevention opportunity already lost.
        $this->app->orderService->rescore($order, [new Signal(ReasonCode::NOT_CONFIRMED, self::NOW)], self::NOW);
        self::assertSame(RiskLevel::LOW, $this->app->orders->find('ord_1')->riskLevel);

        foreach ([
            LifecycleState::ORDER_PROCESSING,
            LifecycleState::COURIER_HANDOVER,
            LifecycleState::IN_TRANSIT,
            LifecycleState::OUT_FOR_DELIVERY,
        ] as $i => $state) {
            $decision = $this->app->orderService->applyTransition($order, new Transition(
                $state,
                TransitionSource::JNT,
                'jnt_' . $i,
                'courier',
                self::NOW + $i,
            ));
            self::assertSame(TransitionOutcome::APPLIED, $decision->outcome, $state->value);
        }

        self::assertSame(LifecycleState::OUT_FOR_DELIVERY, $this->app->orders->find('ord_1')->lifecycleState);
    }

    #[Test]
    public function a_failed_delivery_raises_risk_to_where_it_warrants_intervention(): void
    {
        $order = $this->newOrder(LifecycleState::OUT_FOR_DELIVERY);

        $this->app->orderService->applyTransition($order, new Transition(
            LifecycleState::DELIVERY_FAILED,
            TransitionSource::JNT,
            'jnt_fail_1',
            'courier',
            self::NOW,
        ));
        $assessment = $this->app->orderService->rescore(
            $order,
            [new Signal(ReasonCode::DELIVERY_FAILED_ONCE, self::NOW)],
            self::NOW,
        );

        self::assertTrue($assessment->level->warrantsIntervention());
        self::assertSame(['One delivery attempt did not succeed'], $assessment->explanations());
    }

    #[Test]
    public function a_customer_reply_is_captured_and_available_to_the_platform(): void
    {
        // An inbound message is the richest RTS signal there is: a customer who
        // says they will not be home has told us the parcel will fail, hours
        // before it does.
        $this->newOrder(LifecycleState::IN_TRANSIT);
        $this->app->transport->simulateInbound('+63000000101', 'wala ako sa bahay bukas');

        $this->app->sms->drain();

        $inbound = $this->app->messages->recentInbound();
        self::assertCount(1, $inbound);
        self::assertSame('+63000000101', $inbound[0]['from_e164']);
    }

    #[Test]
    public function the_whole_journey_runs_with_no_sms_leaving_the_process(): void
    {
        $order = $this->newOrder();
        $this->app->orderService->rescore($order, [new Signal(ReasonCode::NOT_CONFIRMED, self::NOW)], self::NOW);
        $this->app->orderService->applyTransition($order, new Transition(
            LifecycleState::IN_TRANSIT,
            TransitionSource::JNT,
            'jnt_1',
            'courier',
            self::NOW,
        ));

        // Gates closed throughout. Not one message was transmitted, and the
        // application is nonetheless fully exercised.
        self::assertSame([], $this->app->transport->sentMessages());
        self::assertFalse($this->app->gates->smsAllowSend);
    }

    #[Test]
    public function every_score_is_appended_so_history_stays_reconstructable(): void
    {
        $order = $this->newOrder();

        $this->app->orderService->rescore($order, [new Signal(ReasonCode::NOT_CONFIRMED, self::NOW)], self::NOW);
        $this->app->orderService->rescore(
            $order,
            [new Signal(ReasonCode::DELIVERY_FAILED_REPEAT, self::NOW)],
            self::NOW + 1000,
        );

        $latest = $this->app->orders->latestRiskAssessment('ord_1');
        self::assertSame(RiskLevel::CRITICAL, $latest->level);

        $rows = $this->app->db->pdo->query('SELECT COUNT(*) AS n FROM rts_risk_scores')->fetch();
        self::assertSame(2, (int) $rows['n'], 'scores are appended, never overwritten');
    }

    #[Test]
    public function a_rejected_transition_is_still_recorded_on_the_timeline(): void
    {
        // A courier event that changed nothing is exactly what someone needs to
        // see when an order looks wrong.
        $order = $this->newOrder(LifecycleState::DELIVERED);

        $this->app->orderService->applyTransition($order, new Transition(
            LifecycleState::IN_TRANSIT,
            TransitionSource::JNT,
            'jnt_late',
            'courier',
            self::NOW,
        ));

        $events = $this->app->orders->events('ord_1');
        self::assertCount(1, $events);
        self::assertSame(TransitionOutcome::REJECTED_REGRESSION->value, $events[0]->type);
        self::assertSame(LifecycleState::DELIVERED, $this->app->orders->find('ord_1')->lifecycleState);
    }

    #[Test]
    public function a_redelivered_event_is_recorded_as_well_as_skipped(): void
    {
        // Regression guard. The row's identity and the vendor's event id are
        // different things: reusing one for the other made the second arrival
        // of a redelivered event collide with the row recording the first.
        $order = $this->newOrder();
        $transition = new Transition(
            LifecycleState::IN_TRANSIT,
            TransitionSource::JNT,
            'jnt_redelivered',
            'courier',
            self::NOW,
        );

        $this->app->orderService->applyTransition($order, $transition);
        $this->app->orderService->applyTransition($order, $transition);

        $events = $this->app->orders->events('ord_1');
        self::assertCount(2, $events, 'both arrivals are on the timeline');
        self::assertSame(TransitionOutcome::SKIPPED_DUPLICATE->value, $events[0]->type);
        self::assertSame(TransitionOutcome::APPLIED->value, $events[1]->type);
        self::assertSame('jnt_redelivered', $events[0]->sourceEventId);
    }

    #[Test]
    public function a_redelivered_courier_event_does_not_advance_the_order_twice(): void
    {
        $order = $this->newOrder();

        $transition = new Transition(
            LifecycleState::IN_TRANSIT,
            TransitionSource::JNT,
            'jnt_same_event',
            'courier',
            self::NOW,
        );

        self::assertSame(TransitionOutcome::APPLIED, $this->app->orderService->applyTransition($order, $transition)->outcome);
        self::assertSame(
            TransitionOutcome::SKIPPED_DUPLICATE,
            $this->app->orderService->applyTransition($order, $transition)->outcome,
        );
    }
}
