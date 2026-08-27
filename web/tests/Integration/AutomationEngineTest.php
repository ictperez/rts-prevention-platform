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
use Rts\Domain\Automation\Condition;
use Rts\Domain\Automation\ConditionOperator;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Automation\RunOutcome;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Domain\Template\TemplateCategory;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The engine: triggers, conditions, actions, idempotency, logging, dry-run.
 */
final class AutomationEngineTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App($db, Gates::allClosed(), new FakeSmsTransport(self::NOW));
        $this->app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
    }

    private function order(string $orderId = 'ord_1', string $cod = '1250.00'): Order
    {
        return new Order(
            orderId: $orderId,
            customerId: 'cus_1',
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: $cod,
            currency: 'PHP',
            addressLine: 'Unit 1, 123 Sample Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [['sku' => 'SKU-1', 'name' => 'Wireless earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        );
    }

    /** @param list<Condition> $conditions */
    private function automation(
        string $id,
        array $conditions = [],
        array $actions = [],
        int $priority = 100,
        bool $enabled = true,
        AutomationTrigger $trigger = AutomationTrigger::ORDER_CREATED,
    ): Automation {
        return new Automation(
            automationId: $id,
            name: $id,
            description: '',
            enabled: $enabled,
            trigger: $trigger,
            conditions: $conditions,
            actions: $actions,
            delay: 'PT0S',
            priority: $priority,
            maxRetries: 3,
            retryBackoff: 'PT1M',
            rateLimit: [],
            idempotencyKeyTemplate: Automation::DEFAULT_IDEMPOTENCY_TEMPLATE,
            version: 1,
            createdAtMillis: self::NOW,
            updatedAtMillis: self::NOW,
            updatedBy: 'test',
        );
    }

    private function logAction(string $detail): Action
    {
        return new Action(ActionType::LOG_EVENT, ['type' => 'AUTOMATION_NOTE', 'detail' => $detail]);
    }

    // ---- triggers ----

    #[Test]
    public function a_lifecycle_event_fires_the_automation_bound_to_it(): void
    {
        $this->app->automations->save($this->automation('auto_1', actions: [$this->logAction('fired')]));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertCount(1, $runs);
        self::assertSame(RunOutcome::SUCCESS, $runs[0]->outcome);
    }

    #[Test]
    public function an_automation_bound_to_another_trigger_does_not_fire(): void
    {
        $this->app->automations->save($this->automation(
            'auto_delivery',
            actions: [$this->logAction('x')],
            trigger: AutomationTrigger::DELIVERY_FAILED,
        ));

        self::assertSame([], $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW));
    }

    #[Test]
    public function a_disabled_automation_never_runs(): void
    {
        $this->app->automations->save(
            $this->automation('auto_off', actions: [$this->logAction('x')], enabled: false),
        );

        self::assertSame([], $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW));
        self::assertSame([], $this->app->automations->recentRuns());
    }

    // ---- conditions ----

    #[Test]
    public function a_passing_condition_lets_the_actions_run(): void
    {
        $this->app->automations->save($this->automation(
            'auto_1',
            conditions: [new Condition('order.total_amount', ConditionOperator::GTE, 1000, 'gte')],
            actions: [$this->logAction('high value')],
        ));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(RunOutcome::SUCCESS, $runs[0]->outcome);
        self::assertTrue($runs[0]->conditionsPassed);
        self::assertCount(1, $runs[0]->actionResults);
    }

    #[Test]
    public function a_failing_condition_skips_the_actions_and_is_recorded(): void
    {
        $this->app->automations->save($this->automation(
            'auto_1',
            conditions: [new Condition('order.total_amount', ConditionOperator::GTE, 99999, 'gte')],
            actions: [$this->logAction('should not happen')],
        ));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(RunOutcome::SKIPPED_CONDITIONS, $runs[0]->outcome);
        self::assertSame([], $runs[0]->actionResults);
        // But the evaluation is on the record: why it did NOT fire is as
        // important as why it did.
        self::assertCount(1, $runs[0]->conditionResults);
        self::assertFalse($runs[0]->conditionResults[0]->passed);
    }

    #[Test]
    public function multiple_conditions_are_all_required_and_all_recorded(): void
    {
        $this->app->automations->save($this->automation(
            'auto_1',
            conditions: [
                new Condition('order.total_amount', ConditionOperator::GTE, 1000, 'gte'),
                new Condition('customer.suppressed', ConditionOperator::EQ, false, 'eq'),
                new Condition('order.item_count', ConditionOperator::GT, 5, 'gt'),
            ],
            actions: [$this->logAction('x')],
        ));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(RunOutcome::SKIPPED_CONDITIONS, $runs[0]->outcome);
        self::assertCount(3, $runs[0]->conditionResults, 'every condition is evaluated and stored');
        self::assertSame([true, true, false], array_map(
            static fn ($r): bool => $r->passed,
            $runs[0]->conditionResults,
        ));
    }

    // ---- actions ----

    #[Test]
    public function actions_execute_in_configured_order(): void
    {
        $this->app->automations->save($this->automation('auto_1', actions: [
            $this->logAction('first'),
            $this->logAction('second'),
            new Action(ActionType::CREATE_TASK, ['summary' => 'third']),
        ]));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(
            ['LOG_EVENT', 'LOG_EVENT', 'CREATE_TASK'],
            array_map(static fn ($r): string => $r->type, $runs[0]->actionResults),
        );
        self::assertSame('first', $runs[0]->actionResults[0]->parameters['detail']);
        self::assertSame('second', $runs[0]->actionResults[1]->parameters['detail']);
    }

    #[Test]
    public function create_task_produces_a_task_a_person_can_see(): void
    {
        $this->app->automations->save($this->automation('auto_1', actions: [
            new Action(ActionType::CREATE_TASK, ['summary' => 'Call the customer', 'priority' => 'HIGH']),
        ]));

        $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        $tasks = $this->app->tasks->forOrder('ord_1');
        self::assertCount(1, $tasks);
        self::assertSame('Call the customer', $tasks[0]->summary);
        self::assertSame('HIGH', $tasks[0]->priority);
    }

    #[Test]
    public function log_event_appends_to_the_order_timeline(): void
    {
        $this->app->orders->save($this->order());
        $this->app->automations->save($this->automation('auto_1', actions: [$this->logAction('noted')]));

        $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        $events = $this->app->orders->events('ord_1');
        self::assertSame('AUTOMATION_NOTE', $events[0]->type);
        self::assertSame('noted', $events[0]->detail);
    }

    #[Test]
    public function an_action_that_is_not_available_yet_is_refused_rather_than_ignored(): void
    {
        // An administrator who configures an intervention that never happens
        // must be told, not left to discover it from an RTS that was not
        // prevented.
        $this->app->automations->save($this->automation('auto_1', actions: [
            new Action(ActionType::CREATE_RTS_INTERVENTION, []),
        ]));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(RunOutcome::FAILED, $runs[0]->outcome);
        self::assertFalse($runs[0]->actionResults[0]->ok);
        self::assertStringContainsString(
            'no automation may open an intervention',
            $runs[0]->actionResults[0]->detail,
        );
    }

    #[Test]
    public function one_failing_action_makes_the_run_partial_and_the_others_still_run(): void
    {
        $this->app->automations->save($this->automation('auto_1', actions: [
            new Action(ActionType::CREATE_TASK, []),          // no summary - fails
            $this->logAction('still runs'),
        ]));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(RunOutcome::PARTIAL, $runs[0]->outcome);
        self::assertFalse($runs[0]->actionResults[0]->ok);
        self::assertTrue($runs[0]->actionResults[1]->ok);
    }

    // ---- ordering and isolation ----

    #[Test]
    public function automations_run_in_priority_order(): void
    {
        $this->app->automations->save($this->automation('auto_z', actions: [$this->logAction('z')], priority: 5));
        $this->app->automations->save($this->automation('auto_a', actions: [$this->logAction('a')], priority: 50));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(['auto_z', 'auto_a'], array_map(static fn ($r): string => $r->automationId, $runs));
    }

    #[Test]
    public function equal_priority_falls_back_to_automation_id_so_order_is_reproducible(): void
    {
        $this->app->automations->save($this->automation('auto_b', actions: [$this->logAction('b')], priority: 10));
        $this->app->automations->save($this->automation('auto_a', actions: [$this->logAction('a')], priority: 10));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(['auto_a', 'auto_b'], array_map(static fn ($r): string => $r->automationId, $runs));
    }

    // ---- idempotency ----

    #[Test]
    public function the_same_source_event_runs_once_and_the_duplicate_is_recorded(): void
    {
        // A redelivered courier webhook must not become a second SMS.
        $this->app->automations->save($this->automation('auto_1', actions: [
            new Action(ActionType::CREATE_TASK, ['summary' => 'once only']),
        ]));

        $first = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'jnt_evt_88');
        $second = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'jnt_evt_88');

        self::assertSame(RunOutcome::SUCCESS, $first[0]->outcome);
        self::assertSame(RunOutcome::SKIPPED_DUPLICATE, $second[0]->outcome);
        self::assertCount(1, $this->app->tasks->forOrder('ord_1'), 'the action ran exactly once');
    }

    #[Test]
    public function the_skipped_duplicate_is_persisted_not_silently_dropped(): void
    {
        $this->app->automations->save($this->automation('auto_1', actions: [$this->logAction('x')]));

        $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');
        $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        $outcomes = array_map(
            static fn ($r): string => $r->outcome->value,
            $this->app->automations->runsForOrder('ord_1'),
        );

        self::assertContains(RunOutcome::SKIPPED_DUPLICATE->value, $outcomes);
        self::assertCount(2, $outcomes, 'both the run and the duplicate are on the record');
    }

    #[Test]
    public function a_different_source_event_is_not_a_duplicate(): void
    {
        $this->app->automations->save($this->automation('auto_1', actions: [
            new Action(ActionType::CREATE_TASK, ['summary' => 'per event']),
        ]));

        $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');
        $second = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_2');

        self::assertSame(RunOutcome::SUCCESS, $second[0]->outcome);
        self::assertCount(2, $this->app->tasks->forOrder('ord_1'));
    }

    #[Test]
    public function the_idempotency_key_follows_the_specified_shape(): void
    {
        $automation = $this->automation('auto_1');

        self::assertSame(
            'auto_1:ord_1:ORDER_CREATED:jnt_evt_88',
            $automation->idempotencyKeyFor('ord_1', 'jnt_evt_88'),
        );
    }

    // ---- the execution log ----

    #[Test]
    public function every_run_records_what_the_specification_requires(): void
    {
        $this->app->automations->save($this->automation(
            'auto_1',
            conditions: [new Condition('order.total_amount', ConditionOperator::GTE, 1000, 'gte')],
            actions: [$this->logAction('x')],
        ));

        $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1', 'corr_abc');

        $run = $this->app->automations->runsForOrder('ord_1')[0];

        self::assertSame('auto_1', $run->automationId);
        self::assertSame(1, $run->automationVersion);
        self::assertSame(AutomationTrigger::ORDER_CREATED, $run->trigger);
        self::assertSame('ord_1', $run->orderId);
        self::assertSame('evt_1', $run->sourceEventId);
        self::assertSame('auto_1:ord_1:ORDER_CREATED:evt_1', $run->idempotencyKey);
        self::assertSame('corr_abc', $run->correlationId);
        self::assertSame(RunOutcome::SUCCESS, $run->outcome);
        self::assertGreaterThanOrEqual(0, $run->durationMillis());
    }

    #[Test]
    public function the_log_stores_each_condition_with_what_it_compared(): void
    {
        // DATA_MODEL §4.18: without this, "why did this customer get this
        // message?" is unanswerable.
        $this->app->automations->save($this->automation(
            'auto_1',
            conditions: [new Condition('order.total_amount', ConditionOperator::GTE, 1000, 'gte')],
            actions: [$this->logAction('x')],
        ));

        $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        $stored = $this->app->automations->runsForOrder('ord_1')[0]->conditionResults[0];

        self::assertSame('order.total_amount', $stored->field);
        self::assertSame('gte', $stored->operator);
        self::assertSame(1000, $stored->expected);
        self::assertSame(1250.0, $stored->actual);
        self::assertTrue($stored->passed);
    }

    #[Test]
    public function an_unknown_field_is_recorded_with_its_reason(): void
    {
        $this->app->automations->save($this->automation(
            'auto_1',
            conditions: [new Condition('customer.is_new', ConditionOperator::EQ, true, 'eq')],
            actions: [$this->logAction('x')],
        ));

        $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        $stored = $this->app->automations->runsForOrder('ord_1')[0];

        self::assertSame(RunOutcome::SKIPPED_CONDITIONS, $stored->outcome);
        self::assertStringContainsString('unknown field', $stored->conditionResults[0]->note);
    }

    // ---- SMS through the gates ----

    #[Test]
    public function send_sms_goes_through_the_dispatcher_and_the_gate_holds_it(): void
    {
        $this->app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(RunOutcome::SUCCESS, $runs[0]->outcome);
        self::assertStringContainsString('BLOCKED_BY_GATE', $runs[0]->actionResults[0]->detail);
        self::assertSame([], $this->app->transport->sentMessages(), 'nothing left the process');
        self::assertCount(1, $this->app->messages->outboxForOrder('ord_1'), 'but it is recorded');
    }

    #[Test]
    public function with_the_gate_open_the_same_automation_reaches_the_transport(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $app = new App($db, Gates::withSmsSendingOpenForTests(), new FakeSmsTransport(self::NOW));
        $app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));

        $app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertCount(1, $app->transport->sentMessages());
        self::assertStringContainsString('ACCEPTED', $app->automations->runsForOrder('ord_1')[0]
            ->actionResults[0]->detail);
    }

    #[Test]
    public function an_unknown_template_category_fails_the_action_rather_than_improvising(): void
    {
        $this->app->automations->save($this->automation('auto_1', actions: [
            new Action(ActionType::SEND_SMS, ['template_category' => 'NOT_A_CATEGORY']),
        ]));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(RunOutcome::FAILED, $runs[0]->outcome);
        self::assertSame([], $this->app->messages->outboxForOrder('ord_1'));
    }

    #[Test]
    public function a_category_with_no_stored_template_sends_nothing(): void
    {
        $this->app->automations->save($this->automation('auto_1', actions: [
            new Action(ActionType::SEND_SMS, ['template_category' => TemplateCategory::OUT_FOR_DELIVERY->value]),
        ]));

        $runs = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $this->order(), self::NOW, 'evt_1');

        self::assertSame(RunOutcome::FAILED, $runs[0]->outcome);
        self::assertStringContainsString('no enabled OUT_FOR_DELIVERY template', $runs[0]->actionResults[0]->detail);
    }
}
