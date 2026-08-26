<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Intervention\InterventionStatus;
use Rts\Domain\Intervention\InterventionType;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Interventions and the queue (CLAUDE.md §11).
 *
 * An intervention is the platform's actual product: a specific, tracked action
 * on a specific at-risk order. Everything else exists to decide which orders
 * belong here.
 */
final class InterventionQueueTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App($db, Gates::allClosed(), new FakeSmsTransport(self::NOW));
        $this->app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $this->app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $this->app->customers->save(new Customer('cus_2', 'Jose Reyes', '+639000000102'));
    }

    private function order(string $orderId, string $customerId = 'cus_1'): Order
    {
        $order = new Order(
            orderId: $orderId,
            customerId: $customerId,
            lifecycleState: LifecycleState::ORDER_CREATED,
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
        $this->app->orderService->recordNewOrder($order, self::NOW, 'intake_' . $orderId);

        return $order;
    }

    private function send(string $body, string $from = '+639000000101', string $id = ''): \Rts\Application\InboundResult
    {
        return $this->app->inbound->process(
            new InboundMessage(
                $id !== '' ? $id : 'dmsg_' . bin2hex(random_bytes(6)),
                $from,
                $body,
                self::NOW + self::HOUR,
            ),
            self::NOW + self::HOUR,
        );
    }

    // ------------------------------------------------------------- creation

    #[Test]
    public function an_inbound_message_can_open_a_case(): void
    {
        $this->order('ord_1');
        $result = $this->send('cancel po');

        $intervention = $this->app->interventions->find($result->interventionId);

        self::assertNotNull($intervention);
        self::assertSame(InterventionType::HOLD_DISPATCH, $intervention->type);
        self::assertSame(InterventionStatus::OPEN, $intervention->status);
    }

    #[Test]
    public function a_case_records_what_caused_it(): void
    {
        $this->order('ord_1');
        $result = $this->send('wala ako sa bahay');
        $intervention = $this->app->interventions->find($result->interventionId);

        self::assertSame('ord_1', $intervention->orderId);
        self::assertSame('cus_1', $intervention->customerId);
        self::assertSame('CUSTOMER_UNAVAILABLE', $intervention->classificationIntent);
        self::assertContains('CUSTOMER_UNAVAILABLE', $intervention->triggerReasons);
        self::assertSame($result->message->deviceMessageId, $intervention->sourceRef);
        self::assertNotSame('', $intervention->correlationId);
    }

    #[Test]
    public function a_case_freezes_the_risk_it_was_raised_at(): void
    {
        // Filed at the level the message **caused**, not the one before it. A
        // reply that pushes an order to HIGH and queues as LOW is a case an
        // operator reaches hours late.
        $this->order('ord_1');
        $result = $this->send('wala akong order');
        $intervention = $this->app->interventions->find($result->interventionId);

        self::assertSame(RiskLevel::CRITICAL, $intervention->riskLevelAtCreation);
        self::assertGreaterThan(0.0, $intervention->riskScoreAtCreation);
        self::assertSame(LifecycleState::ORDER_CREATED, $intervention->orderStateAtCreation);
    }

    #[Test]
    public function a_case_that_would_change_the_order_book_always_needs_approval(): void
    {
        $this->order('ord_1');
        $intervention = $this->app->interventions->find($this->send('cancel po')->interventionId);

        self::assertTrue($intervention->mutatesOrderBook());
        self::assertTrue($intervention->requiresHumanApproval);
    }

    // -------------------------------------------------------- status transitions

    #[Test]
    public function a_case_moves_open_to_in_progress_to_resolved(): void
    {
        $this->order('ord_1');
        $id = $this->send('cancel po')->interventionId;

        $claimed = $this->app->interventionService->claim($id, 'agent_1', self::NOW + self::HOUR);
        self::assertSame(InterventionStatus::IN_PROGRESS, $claimed->status);
        self::assertSame('agent_1', $claimed->assignee);

        $resolved = $this->app->interventionService->resolve(
            $id,
            'agent_1',
            'customer confirmed they still want it',
            self::NOW + (2 * self::HOUR),
        );
        self::assertSame(InterventionStatus::RESOLVED, $resolved->status);
        self::assertSame('customer confirmed they still want it', $resolved->outcome);
        self::assertSame(self::NOW + (2 * self::HOUR), $resolved->resolvedAtMillis);
    }

    #[Test]
    public function every_transition_is_recorded_with_its_actor(): void
    {
        $this->order('ord_1');
        $id = $this->send('cancel po')->interventionId;

        $this->app->interventionService->claim($id, 'agent_1', self::NOW + self::HOUR);
        $resolved = $this->app->interventionService->resolve($id, 'agent_2', 'done', self::NOW + (2 * self::HOUR));

        self::assertCount(2, $resolved->actionsTaken);
        self::assertSame('agent_1', $resolved->actionsTaken[0]['actor']);
        self::assertSame('agent_2', $resolved->actionsTaken[1]['actor']);
    }

    #[Test]
    public function a_resolved_case_cannot_be_reopened(): void
    {
        // Terminal is terminal. Re-opening would make the outcome record - the
        // thing §11.3 exists to feed back into weight calibration - mean two
        // different things at two different times.
        $this->order('ord_1');
        $id = $this->send('cancel po')->interventionId;
        $this->app->interventionService->resolve($id, 'agent_1', 'done', self::NOW + self::HOUR);

        $this->expectException(\DomainException::class);
        $this->app->interventions->find($id)->claim('agent_2', self::NOW + (2 * self::HOUR));
    }

    #[Test]
    public function a_failed_case_records_why(): void
    {
        $this->order('ord_1');
        $id = $this->send('cancel po')->interventionId;

        $failed = $this->app->interventionService->fail($id, 'agent_1', 'customer unreachable', self::NOW + self::HOUR);

        self::assertSame(InterventionStatus::FAILED, $failed->status);
        self::assertSame('customer unreachable', $failed->outcome);
        self::assertTrue($failed->status->isTerminal());
    }

    // -------------------------------------------------------------- the queue

    #[Test]
    public function the_queue_leads_with_the_most_urgent(): void
    {
        // An intervention nobody works is not an intervention, so when there
        // are more than there is time for, the ordering decides which get done.
        $this->order('ord_low', 'cus_1');
        $this->order('ord_high', 'cus_2');

        $this->send('paki tawag po, mali ang address', '+639000000101');
        $this->send('wala akong order', '+639000000102');

        $queue = $this->app->interventionService->queue();

        self::assertNotSame([], $queue);
        self::assertSame(RiskLevel::CRITICAL, $queue[0]->riskLevelAtCreation);
    }

    #[Test]
    public function the_queue_holds_only_open_work(): void
    {
        $this->order('ord_1');
        $id = $this->send('cancel po')->interventionId;

        self::assertCount(1, $this->app->interventionService->queue());

        $this->app->interventionService->resolve($id, 'agent_1', 'done', self::NOW + self::HOUR);

        self::assertCount(0, $this->app->interventionService->queue());
        self::assertCount(1, $this->app->interventions->all());
    }

    #[Test]
    public function an_urgent_case_gets_a_shorter_deadline(): void
    {
        $this->order('ord_1');
        $intervention = $this->app->interventions->find($this->send('wala akong order')->interventionId);

        self::assertNotNull($intervention->dueAtMillis);
        self::assertSame(60, intdiv($intervention->dueAtMillis - (self::NOW + self::HOUR), 60_000));
    }

    #[Test]
    public function an_unworked_case_becomes_overdue(): void
    {
        $this->order('ord_1');
        $intervention = $this->app->interventions->find($this->send('wala akong order')->interventionId);

        self::assertFalse($intervention->isOverdue(self::NOW + self::HOUR));
        self::assertTrue($intervention->isOverdue(self::NOW + (10 * self::HOUR)));
    }

    // ------------------------------------------------------------- idempotency

    #[Test]
    public function the_same_message_twice_produces_one_case(): void
    {
        $this->order('ord_1');

        $first = $this->send('cancel po', '+639000000101', 'dmsg_fixed');
        $this->send('cancel po', '+639000000101', 'dmsg_fixed');

        self::assertCount(1, $this->app->interventions->forOrder('ord_1'));
        self::assertNotNull($first->interventionId);
    }

    #[Test]
    public function two_different_messages_produce_two_cases(): void
    {
        // Deduplication is on the message, not on the intent: a customer who
        // says it twice in two texts has said it twice.
        $this->order('ord_1');

        $this->send('cancel po', '+639000000101', 'dmsg_a');
        $this->send('cancel na po', '+639000000101', 'dmsg_b');

        self::assertCount(2, $this->app->interventions->forOrder('ord_1'));
    }

    #[Test]
    public function a_duplicate_idempotency_key_returns_the_original_case(): void
    {
        $order = $this->order('ord_1');

        $first = $this->app->interventionService->open(
            $order,
            InterventionType::CONFIRM_INTENT,
            ['NOT_CONFIRMED'],
            self::NOW,
            idempotencyKey: 'fixed-key',
        );
        $second = $this->app->interventionService->open(
            $order,
            InterventionType::CONFIRM_INTENT,
            ['NOT_CONFIRMED'],
            self::NOW + self::HOUR,
            idempotencyKey: 'fixed-key',
        );

        self::assertSame($first->interventionId, $second->interventionId);
        self::assertCount(1, $this->app->interventions->forOrder('ord_1'));
    }

    // ----------------------------------------------------------- what it is not

    #[Test]
    public function opening_a_case_changes_nothing_about_the_order(): void
    {
        $order = $this->order('ord_1');
        $stateBefore = $this->app->orders->find('ord_1')->lifecycleState;
        $addressBefore = $this->app->orders->find('ord_1')->addressLine;

        $this->send('cancel po');

        $after = $this->app->orders->find('ord_1');
        self::assertSame($stateBefore, $after->lifecycleState);
        self::assertSame($addressBefore, $after->addressLine);
    }
}
