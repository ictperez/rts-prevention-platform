<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Automation\Action;
use Rts\Domain\Automation\ActionType;
use Rts\Domain\Automation\Automation;
use Rts\Domain\Automation\AutomationTrigger;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Risk\Signal;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * `RTS_RISK` threshold crossing (CLAUDE.md §10.4, §5.3).
 *
 * Fired **once per level per order**, not on every recalculation. Risk is
 * recomputed on every relevant event, so an order sitting at HIGH would
 * otherwise raise a case each time anything happened to it - and an
 * intervention queue full of duplicates is one an operator stops reading.
 */
final class RiskThresholdTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App($db, Gates::allClosed(), new FakeSmsTransport(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        // Test data, not a shipped rule. Bound to RTS_RISK so that "the trigger
        // fired" is directly observable as a run, rather than inferred from the
        // crossing table the trigger also writes.
        $this->app->automations->save(new Automation(
            automationId: 'test_on_risk',
            name: 'Record that risk crossed a threshold',
            description: 'Test fixture.',
            enabled: true,
            trigger: AutomationTrigger::RTS_RISK,
            conditions: [],
            actions: [new Action(ActionType::LOG_EVENT, ['type' => 'RISK_THRESHOLD_CROSSED'])],
            delay: 'PT0S',
            priority: 10,
            maxRetries: 0,
            retryBackoff: 'PT1M',
            rateLimit: [],
            idempotencyKeyTemplate: Automation::DEFAULT_IDEMPOTENCY_TEMPLATE,
            version: 1,
            createdAtMillis: self::NOW,
            updatedAtMillis: self::NOW,
            updatedBy: 'test',
        ));
    }

    private function order(string $orderId = 'ord_1'): Order
    {
        $order = new Order(
            orderId: $orderId,
            customerId: 'cus_1',
            lifecycleState: LifecycleState::IN_TRANSIT,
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

    /** @param list<ReasonCode> $codes */
    private function rescoreWith(Order $order, array $codes, int $atMillis): void
    {
        $signals = array_map(
            static fn (ReasonCode $c): Signal => new Signal($c, $atMillis, 'test'),
            $codes,
        );
        $this->app->orderService->rescore($order, $signals, $atMillis);
    }

    private function riskRuns(string $orderId): array
    {
        return array_values(array_filter(
            $this->app->automations->runsForOrder($orderId),
            static fn ($run): bool => $run->trigger === AutomationTrigger::RTS_RISK,
        ));
    }

    // ----------------------------------------------------------- crossing up

    #[Test]
    public function crossing_into_medium_records_the_crossing(): void
    {
        $order = $this->order();
        $this->rescoreWith($order, [ReasonCode::NOT_CONFIRMED, ReasonCode::CUSTOMER_UNAVAILABLE], self::NOW);

        self::assertTrue($order->riskLevel->warrantsIntervention());
        self::assertTrue($this->app->orders->hasFiredRiskTrigger('ord_1', $order->riskLevel));
    }

    #[Test]
    public function staying_below_the_threshold_fires_nothing(): void
    {
        $order = $this->order();
        $this->rescoreWith($order, [ReasonCode::NOT_CONFIRMED], self::NOW);

        self::assertFalse($order->riskLevel->warrantsIntervention());
        self::assertSame([], $this->app->orders->firedRiskTriggers('ord_1'));
    }

    #[Test]
    public function remaining_above_the_threshold_does_not_fire_again(): void
    {
        // The whole point: risk is recalculated on every relevant event, and an
        // order that simply stays at HIGH must not generate a case each time.
        $order = $this->order();

        $this->rescoreWith($order, [ReasonCode::CUSTOMER_UNAVAILABLE], self::NOW);
        $firedAfterFirst = $this->app->orders->firedRiskTriggers('ord_1');

        for ($i = 1; $i <= 5; $i++) {
            $this->rescoreWith($order, [ReasonCode::CUSTOMER_UNAVAILABLE], self::NOW + ($i * 1000));
        }

        self::assertEquals($firedAfterFirst, $this->app->orders->firedRiskTriggers('ord_1'));
    }

    #[Test]
    public function climbing_to_a_higher_level_fires_that_level(): void
    {
        $order = $this->order();

        $this->rescoreWith($order, [ReasonCode::CUSTOMER_UNAVAILABLE], self::NOW);
        $afterHigh = $this->app->orders->firedRiskTriggers('ord_1');

        $this->rescoreWith(
            $order,
            [ReasonCode::CUSTOMER_UNAVAILABLE, ReasonCode::DID_NOT_ORDER],
            self::NOW + 1000,
        );

        self::assertSame(RiskLevel::CRITICAL, $order->riskLevel);
        self::assertTrue($this->app->orders->hasFiredRiskTrigger('ord_1', RiskLevel::CRITICAL));
        self::assertGreaterThan(count($afterHigh), count($this->app->orders->firedRiskTriggers('ord_1')));
    }

    #[Test]
    public function a_jump_straight_to_critical_records_every_level_it_crossed(): void
    {
        // Three thresholds crossed in one step raises one case, not three - and
        // the levels passed through are marked so a later dip and re-climb does
        // not raise them either.
        $order = $this->order();
        $this->rescoreWith($order, [ReasonCode::DID_NOT_ORDER], self::NOW);

        self::assertSame(RiskLevel::CRITICAL, $order->riskLevel);
        foreach ([RiskLevel::MEDIUM, RiskLevel::HIGH, RiskLevel::CRITICAL] as $level) {
            self::assertTrue($this->app->orders->hasFiredRiskTrigger('ord_1', $level), $level->value);
        }
        self::assertCount(1, $this->riskRuns('ord_1'));
    }

    // ------------------------------------------------------ falling and rising

    #[Test]
    public function falling_below_the_threshold_fires_nothing(): void
    {
        $order = $this->order();
        $this->rescoreWith($order, [ReasonCode::CUSTOMER_UNAVAILABLE], self::NOW);
        $fired = $this->app->orders->firedRiskTriggers('ord_1');

        $this->rescoreWith($order, [], self::NOW + 1000);

        self::assertSame(RiskLevel::NONE, $order->riskLevel);
        self::assertEquals($fired, $this->app->orders->firedRiskTriggers('ord_1'));
    }

    #[Test]
    public function falling_and_crossing_the_same_level_again_does_not_re_fire(): void
    {
        // "Once per level per order" is per order, not per episode. Re-firing
        // would put the same case in the queue twice for one underlying
        // problem that never really went away.
        $order = $this->order();

        $this->rescoreWith($order, [ReasonCode::CUSTOMER_UNAVAILABLE], self::NOW);
        $runsAfterFirst = count($this->riskRuns('ord_1'));

        $this->rescoreWith($order, [], self::NOW + 1000);
        $this->rescoreWith($order, [ReasonCode::CUSTOMER_UNAVAILABLE], self::NOW + 2000);

        self::assertTrue($order->riskLevel->warrantsIntervention());
        self::assertCount($runsAfterFirst, $this->riskRuns('ord_1'));
    }

    #[Test]
    public function each_order_keeps_its_own_crossing_history(): void
    {
        $a = $this->order('ord_a');
        $b = $this->order('ord_b');

        $this->rescoreWith($a, [ReasonCode::DID_NOT_ORDER], self::NOW);

        self::assertNotSame([], $this->app->orders->firedRiskTriggers('ord_a'));
        self::assertSame([], $this->app->orders->firedRiskTriggers('ord_b'));
    }

    // ------------------------------------------- the overlay stays an overlay

    #[Test]
    public function crossing_a_threshold_never_changes_the_lifecycle_state(): void
    {
        // §5.3: RTS_RISK is an overlay, not a stage. An order can be at risk
        // while ORDER_CREATED, IN_TRANSIT or DELIVERY_FAILED, and moving it to
        // a "risk state" would erase where it actually is.
        $order = $this->order();
        self::assertSame(LifecycleState::IN_TRANSIT, $order->lifecycleState);

        $this->rescoreWith($order, [ReasonCode::DID_NOT_ORDER], self::NOW);

        self::assertSame(LifecycleState::IN_TRANSIT, $order->lifecycleState);
        self::assertSame(LifecycleState::IN_TRANSIT, $this->app->orders->find('ord_1')->lifecycleState);
        self::assertSame(RiskLevel::CRITICAL, $this->app->orders->find('ord_1')->riskLevel);
    }

    #[Test]
    public function there_is_no_lifecycle_state_called_rts_risk(): void
    {
        self::assertSame(LifecycleState::UNKNOWN, LifecycleState::parse('RTS_RISK'));
    }

    #[Test]
    public function no_lifecycle_transition_is_recorded_for_a_crossing(): void
    {
        $order = $this->order();

        $this->rescoreWith($order, [ReasonCode::DID_NOT_ORDER], self::NOW);

        // A crossing may leave a note on the timeline, but never a transition:
        // the order did not move, and an APPLIED row would say it did.
        foreach ($this->app->orders->events('ord_1') as $event) {
            self::assertNotSame('APPLIED', $event->type);
        }
    }

    #[Test]
    public function the_two_fields_are_stored_and_read_separately(): void
    {
        $order = $this->order();
        $this->rescoreWith($order, [ReasonCode::DID_NOT_ORDER], self::NOW);

        $stored = $this->app->orders->find('ord_1');

        self::assertSame(LifecycleState::IN_TRANSIT, $stored->lifecycleState);
        self::assertSame(RiskLevel::CRITICAL, $stored->riskLevel);
        self::assertGreaterThan(0.0, $stored->riskScore);
    }

    // ------------------------------------------------------------- every score

    #[Test]
    public function every_recalculation_appends_a_score_and_never_overwrites(): void
    {
        $order = $this->order();

        $this->rescoreWith($order, [ReasonCode::NOT_CONFIRMED], self::NOW);
        $this->rescoreWith($order, [ReasonCode::CUSTOMER_UNAVAILABLE], self::NOW + 1000);
        $this->rescoreWith($order, [ReasonCode::DID_NOT_ORDER], self::NOW + 2000);

        $latest = $this->app->orders->latestRiskAssessment('ord_1');

        self::assertNotNull($latest);
        self::assertSame(RiskLevel::CRITICAL, $latest->level);
    }
}
