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
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Dry-run (CLAUDE.md §8.7).
 *
 * It evaluates a **real** order and reports what would happen. This is how an
 * automation is reviewed before it is enabled, and the only safe way to change
 * automation configuration on a live system - so "performs nothing" has to be
 * true in every direction, not just for SMS.
 */
final class DryRunTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        // Gates OPEN, deliberately. Dry-run must perform nothing because of
        // what it is, not because a gate happened to be shut.
        $this->app = new App($db, Gates::withSmsSendingOpenForTests(), new FakeSmsTransport(self::NOW));
        $this->app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $this->app->orders->save($this->order());
    }

    private function order(): Order
    {
        return new Order(
            orderId: 'ord_1',
            customerId: 'cus_1',
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: '3400.00',
            currency: 'PHP',
            addressLine: 'Unit 1, 123 Sample Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [['sku' => 'SKU-1', 'name' => 'Air fryer', 'qty' => 1, 'unitPrice' => '3400.00']],
        );
    }

    private function everythingAutomation(): Automation
    {
        return new Automation(
            automationId: 'auto_everything',
            name: 'all three actions',
            description: '',
            enabled: true,
            trigger: AutomationTrigger::ORDER_CREATED,
            conditions: [new Condition('order.total_amount', ConditionOperator::GTE, 3000, 'gte')],
            actions: [
                new Action(ActionType::SEND_SMS, ['template_category' => 'ORDER_CONFIRMATION']),
                new Action(ActionType::CREATE_TASK, ['summary' => 'Check this order']),
                new Action(ActionType::LOG_EVENT, ['type' => 'AUTOMATION_NOTE', 'detail' => 'noted']),
            ],
            delay: 'PT0S',
            priority: 10,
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

    #[Test]
    public function a_dry_run_evaluates_the_real_order(): void
    {
        $this->app->automations->save($this->everythingAutomation());

        $runs = $this->app->dryRunEngine()->fire(
            AutomationTrigger::ORDER_CREATED,
            $this->app->orders->find('ord_1'),
            self::NOW,
            'evt_1',
        );

        self::assertCount(1, $runs);
        self::assertTrue($runs[0]->conditionsPassed);
        // The real order's real value was compared, not a stand-in.
        self::assertSame(3400.0, $runs[0]->conditionResults[0]->actual);
    }

    #[Test]
    public function a_dry_run_reports_what_would_happen(): void
    {
        $this->app->automations->save($this->everythingAutomation());

        $runs = $this->app->dryRunEngine()->fire(
            AutomationTrigger::ORDER_CREATED,
            $this->app->orders->find('ord_1'),
            self::NOW,
            'evt_1',
        );

        self::assertSame(RunOutcome::DRY_RUN, $runs[0]->outcome);
        self::assertCount(3, $runs[0]->actionResults);
        foreach ($runs[0]->actionResults as $result) {
            self::assertStringStartsWith('WOULD ', $result->detail);
        }
    }

    #[Test]
    public function a_dry_run_transmits_no_sms(): void
    {
        // Gates are OPEN in this test. Nothing is transmitted anyway.
        $this->app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));

        $this->app->dryRunEngine()->fire(
            AutomationTrigger::ORDER_CREATED,
            $this->app->orders->find('ord_1'),
            self::NOW,
            'evt_1',
        );

        self::assertSame([], $this->app->transport->sentMessages());
    }

    #[Test]
    public function a_dry_run_writes_nothing_at_all(): void
    {
        $this->app->automations->save($this->everythingAutomation());

        $this->app->dryRunEngine()->fire(
            AutomationTrigger::ORDER_CREATED,
            $this->app->orders->find('ord_1'),
            self::NOW,
            'evt_1',
        );

        // No message, no task, no timeline entry - and no run row either: the
        // run table is operational state, and §8.7 says dry-run does not mutate
        // state.
        self::assertSame([], $this->app->messages->outboxForOrder('ord_1'));
        self::assertSame([], $this->app->tasks->forOrder('ord_1'));
        self::assertSame([], $this->app->orders->events('ord_1'));
        self::assertSame([], $this->app->automations->runsForOrder('ord_1'));
    }

    #[Test]
    public function a_dry_run_does_not_consume_the_idempotency_key(): void
    {
        // Reviewing an automation must not stop it running for real afterwards.
        $this->app->automations->save($this->everythingAutomation());
        $order = $this->app->orders->find('ord_1');

        $this->app->dryRunEngine()->fire(AutomationTrigger::ORDER_CREATED, $order, self::NOW, 'evt_1');
        $live = $this->app->engine->fire(AutomationTrigger::ORDER_CREATED, $order, self::NOW, 'evt_1');

        self::assertSame(RunOutcome::SUCCESS, $live[0]->outcome);
        self::assertCount(1, $this->app->transport->sentMessages());
    }

    #[Test]
    public function a_dry_run_reports_failing_conditions_without_acting(): void
    {
        $this->app->automations->save(new Automation(
            automationId: 'auto_high_value',
            name: 'high value only',
            description: '',
            enabled: true,
            trigger: AutomationTrigger::ORDER_CREATED,
            conditions: [new Condition('order.total_amount', ConditionOperator::GTE, 99999, 'gte')],
            actions: [new Action(ActionType::CREATE_TASK, ['summary' => 'never'])],
            delay: 'PT0S',
            priority: 10,
            maxRetries: 0,
            retryBackoff: 'PT0S',
            rateLimit: [],
            idempotencyKeyTemplate: Automation::DEFAULT_IDEMPOTENCY_TEMPLATE,
            version: 1,
            createdAtMillis: self::NOW,
            updatedAtMillis: self::NOW,
            updatedBy: 'test',
        ));

        $runs = $this->app->dryRunEngine()->fire(
            AutomationTrigger::ORDER_CREATED,
            $this->app->orders->find('ord_1'),
            self::NOW,
            'evt_1',
        );

        self::assertSame(RunOutcome::SKIPPED_CONDITIONS, $runs[0]->outcome);
        self::assertSame([], $runs[0]->actionResults);
        self::assertSame([], $this->app->tasks->forOrder('ord_1'));
    }

    #[Test]
    public function a_dry_run_names_an_action_it_could_not_perform(): void
    {
        $this->app->automations->save(new Automation(
            automationId: 'auto_future',
            name: 'not yet available',
            description: '',
            enabled: true,
            trigger: AutomationTrigger::ORDER_CREATED,
            conditions: [],
            actions: [new Action(ActionType::CREATE_AI_TASK, [])],
            delay: 'PT0S',
            priority: 10,
            maxRetries: 0,
            retryBackoff: 'PT0S',
            rateLimit: [],
            idempotencyKeyTemplate: Automation::DEFAULT_IDEMPOTENCY_TEMPLATE,
            version: 1,
            createdAtMillis: self::NOW,
            updatedAtMillis: self::NOW,
            updatedBy: 'test',
        ));

        $runs = $this->app->dryRunEngine()->fire(
            AutomationTrigger::ORDER_CREATED,
            $this->app->orders->find('ord_1'),
            self::NOW,
            'evt_1',
        );

        self::assertFalse($runs[0]->actionResults[0]->ok);
        self::assertStringContainsString('phase 7', $runs[0]->actionResults[0]->detail);
    }

    #[Test]
    public function a_dry_run_mints_no_review_token(): void
    {
        // CREATE_REVIEW_LINK became executable in slice 6, which makes it the
        // sharpest dry-run case in the engine: a real run writes a token row,
        // and a dry run must write nothing. The dry-run executor has no token
        // service to mint with, so it cannot.
        $this->app->automations->save(new Automation(
            automationId: 'auto_link',
            name: 'Issue a review link',
            description: 'Test fixture.',
            enabled: true,
            trigger: AutomationTrigger::ORDER_CREATED,
            conditions: [],
            actions: [new Action(ActionType::CREATE_REVIEW_LINK, [])],
            delay: 'PT0S',
            priority: 10,
            maxRetries: 0,
            retryBackoff: 'PT0S',
            rateLimit: [],
            idempotencyKeyTemplate: Automation::DEFAULT_IDEMPOTENCY_TEMPLATE,
            version: 1,
            createdAtMillis: self::NOW,
            updatedAtMillis: self::NOW,
            updatedBy: 'test',
        ));

        $runs = $this->app->dryRunEngine()->fire(
            AutomationTrigger::ORDER_CREATED,
            $this->app->orders->find('ord_1'),
            self::NOW,
            'evt_link',
        );

        self::assertTrue($runs[0]->actionResults[0]->ok);
        self::assertStringContainsString('WOULD CREATE_REVIEW_LINK', $runs[0]->actionResults[0]->detail);
        self::assertSame([], $this->app->reviewTokens->forOrder('ord_1'));
    }

    #[Test]
    public function the_dry_run_executor_holds_nothing_it_could_act_with(): void
    {
        // The structural guarantee: dry-run is safe because of what the class
        // does not have, not because of a flag someone must remember to check.
        $properties = (new \ReflectionClass(\Rts\Application\Automation\DryRunActionExecutor::class))
            ->getProperties();

        self::assertSame([], $properties, 'a dry-run executor must hold no collaborators');
        self::assertFalse((new \Rts\Application\Automation\DryRunActionExecutor())->performsSideEffects());
    }
}
