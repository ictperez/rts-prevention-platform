<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Application\TestOrders;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\ExpectedReplyContext;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Domain\Template\TemplateCategory;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * ORDER_CREATED fires the awareness SMS, through the real pipeline.
 */
final class AwarenessMessageTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private function app(?Gates $gates = null): App
    {
        $db = Database::inMemory();
        $db->migrate();
        $app = new App($db, $gates ?? Gates::allClosed(), new FakeSmsTransport(self::NOW));
        $app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        // Since slice 4 the awareness SMS is fired by an automation record, not
        // by a call in OrderService. Storing it here is what makes these tests
        // a regression guard: the same message, now through the engine.
        $app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));

        return $app;
    }

    private function order(string $orderId = 'ord_1'): Order
    {
        return new Order(
            orderId: $orderId,
            customerId: 'cus_1',
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: 'Unit 1, 123 Sample Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [['sku' => 'SKU-1', 'name' => 'Wireless earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        );
    }

    #[Test]
    public function recording_a_new_order_produces_the_awareness_message(): void
    {
        $app = $this->app();

        $app->orderService->recordNewOrder($this->order(), self::NOW);

        $outbox = $app->messages->outboxForOrder('ord_1');
        self::assertCount(1, $outbox);
        self::assertStringStartsWith('VELOTIX', $outbox[0]['body']);
    }

    #[Test]
    public function the_message_carries_everything_the_customer_needs_to_recognise_the_order(): void
    {
        // §6.3: the customer must be able to recognise the order without
        // clicking anything.
        $app = $this->app();
        $app->orderService->recordNewOrder($this->order(), self::NOW);

        $body = $app->messages->outboxForOrder('ord_1')[0]['body'];

        self::assertStringContainsString('Maria Santos', $body, 'the customer name');
        self::assertStringContainsString('ord_1', $body, 'the order number');
        // What was ordered left the first text on 2026-12-21 (owner's feedback):
        // the store, the amount and the address identify it.
        self::assertStringNotContainsString('Wireless earbuds', $body, 'the item summary is no longer in it');
        self::assertStringContainsString('PHP 1250.00', $body, 'the amount payable on delivery');
        self::assertStringContainsString('Makati', $body, 'the abbreviated address');
        self::assertStringContainsString('no action is needed', $body, 'silence is a valid response');
        self::assertStringContainsString('reply with the complete address', $body, 'an invitation to reply, about the address alone');
    }

    #[Test]
    public function the_message_does_not_advertise_cancellation(): void
    {
        // §7.4. The platform acts on a customer who asks to cancel; it does
        // not suggest the idea to one who has not.
        $app = $this->app();
        $app->orderService->recordNewOrder($this->order(), self::NOW);

        $body = strtolower($app->messages->outboxForOrder('ord_1')[0]['body']);

        self::assertStringNotContainsString('cancel', $body);
    }

    #[Test]
    public function the_message_depends_on_no_link(): void
    {
        // §7.4: a link is never a critical dependency, and slice 3 has no
        // review form to link to. An empty URL would be worse than none.
        $app = $this->app();
        $app->orderService->recordNewOrder($this->order(), self::NOW);

        $body = $app->messages->outboxForOrder('ord_1')[0]['body'];

        self::assertStringNotContainsString('http', $body);
    }

    #[Test]
    public function the_outbox_records_which_template_and_version_produced_the_body(): void
    {
        $app = $this->app();
        $app->orderService->recordNewOrder($this->order(), self::NOW);

        $row = $app->messages->outboxForOrder('ord_1')[0];

        self::assertSame(OrderConfirmationTemplate::TEMPLATE_ID, $row['template_id']);
        self::assertSame(1, (int) $row['template_version']);
        // What makes a later "tama po" resolvable to a confirmation.
        self::assertSame(
            ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION->value,
            $row['expected_reply_context'],
        );
    }

    #[Test]
    public function the_segment_count_is_recorded_because_carriers_bill_by_segment(): void
    {
        $app = $this->app();
        $app->orderService->recordNewOrder($this->order(), self::NOW);

        self::assertGreaterThanOrEqual(1, (int) $app->messages->outboxForOrder('ord_1')[0]['segments']);
    }

    // ---- gates ----

    #[Test]
    public function with_the_gate_closed_the_message_is_written_and_never_transmitted(): void
    {
        $app = $this->app(Gates::allClosed());

        $result = $app->awareness->sendOrderConfirmation($this->order(), self::NOW);

        self::assertTrue($result->rendered, 'rendering happens regardless of the gate');
        self::assertTrue($result->blockedByGate());
        self::assertSame([], $app->transport->sentMessages(), 'nothing left the process');
        self::assertSame(MessageStatus::QUEUED->value, $app->messages->outboxForOrder('ord_1')[0]['status']);
    }

    #[Test]
    public function the_template_system_does_not_decide_whether_sending_is_authorised(): void
    {
        // The same render, two gate states. Only the pipeline's answer changes.
        $closed = $this->app(Gates::allClosed());
        $open = $this->app(Gates::withSmsSendingOpenForTests());

        $blocked = $closed->awareness->sendOrderConfirmation($this->order(), self::NOW);
        $sent = $open->awareness->sendOrderConfirmation($this->order(), self::NOW);

        self::assertSame($blocked->body, $sent->body, 'the rendered body is identical');
        self::assertTrue($blocked->blockedByGate());
        self::assertSame(SendOutcome::ACCEPTED, $sent->send->outcome);
    }

    #[Test]
    public function sending_twice_produces_one_message(): void
    {
        // An order confirmation sent twice is a customer wondering whether they
        // ordered twice.
        $app = $this->app(Gates::withSmsSendingOpenForTests());

        $app->awareness->sendOrderConfirmation($this->order(), self::NOW);
        $second = $app->awareness->sendOrderConfirmation($this->order(), self::NOW);

        self::assertSame(SendOutcome::DUPLICATE_IGNORED, $second->send->outcome);
        self::assertSame(1, $app->transport->sentCountTo('+639000000101'));
        self::assertCount(1, $app->messages->outboxForOrder('ord_1'));
    }

    // ---- failing closed ----

    #[Test]
    public function a_missing_value_stops_the_send_entirely(): void
    {
        // §7.4: a missing required variable fails the render AND the send.
        $app = $this->app(Gates::withSmsSendingOpenForTests());
        $app->customers->save(new Customer('cus_1', '', '+639000000101'));

        $result = $app->awareness->sendOrderConfirmation($this->order(), self::NOW);

        self::assertFalse($result->rendered);
        self::assertStringContainsString('customer_name', $result->reason);
        self::assertSame([], $app->transport->sentMessages());
        self::assertSame([], $app->messages->outboxForOrder('ord_1'), 'nothing is queued either');
    }

    #[Test]
    public function a_disabled_template_stops_the_message(): void
    {
        $app = $this->app(Gates::withSmsSendingOpenForTests());
        $template = $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID);
        $app->templates->save($template->withEnabled(false, 'operator', self::NOW));

        $result = $app->awareness->sendOrderConfirmation($this->order(), self::NOW);

        self::assertFalse($result->rendered);
        self::assertSame([], $app->transport->sentMessages());
    }

    #[Test]
    public function no_template_means_no_message_rather_than_an_improvised_one(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $app = new App($db, Gates::allClosed(), new FakeSmsTransport(self::NOW));
        $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));

        $result = $app->awareness->sendOrderConfirmation($this->order(), self::NOW);

        self::assertFalse($result->rendered);
        self::assertStringContainsString('no enabled ORDER_CONFIRMATION template', $result->reason);
    }

    // ---- wording ----

    #[Test]
    public function the_first_text_says_received_not_confirmed(): void
    {
        $app = $this->app();
        $app->orderService->recordNewOrder($this->order(), self::NOW);
        $body = $app->messages->outboxForOrder('ord_1')[0]['body'];

        self::assertStringContainsString('we have received your order ord_1', $body);
        self::assertStringNotContainsString('confirmed', $body);
    }

    #[Test]
    public function install_upgrades_an_unedited_confirmed_wording_to_received(): void
    {
        $app = $this->app();
        $old = OrderConfirmationTemplate::default(self::NOW);
        $app->templates->save(new \Rts\Domain\Template\SmsTemplate(
            $old->templateId, $old->category, $old->name, $old->description, $old->language,
            OrderConfirmationTemplate::BODY_V1, $old->variables, $old->messageClass,
            $old->expectedReplyContext, $old->enabled, $old->maxLength, 1,
            self::NOW, self::NOW, 'system',
        ));

        (new TestOrders($app))->installDefaults(self::NOW + 1000);
        $upgraded = $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID);

        self::assertSame(OrderConfirmationTemplate::BODY, $upgraded->body);
        self::assertSame(2, $upgraded->version);

        (new TestOrders($app))->installDefaults(self::NOW + 2000);
        self::assertSame(2, $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID)->version, 'idempotent');
    }

    #[Test]
    public function install_upgrades_the_first_received_wording_to_the_politer_one(): void
    {
        $app = $this->app();
        $app->templates->save(OrderConfirmationTemplate::default(self::NOW)->withBody(OrderConfirmationTemplate::BODY_V2, 'system', self::NOW));

        (new TestOrders($app))->installDefaults(self::NOW + 1000);

        self::assertSame(OrderConfirmationTemplate::BODY, $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID)->body);
    }

    #[Test]
    public function install_makes_every_first_text_ask_about_the_address_alone_once(): void
    {
        // Owner's feedback, 2026-12-21: no item summary, and the closing asks
        // about the address alone, in every wording, edited ones included.
        $app = $this->app();
        $app->templates->save(OrderConfirmationTemplate::default(self::NOW)->withBody(OrderConfirmationTemplate::BODY_V3, 'system', self::NOW));
        $app->templates->save(OrderConfirmationTemplate::tagalog(self::NOW)->withBody(
            '{{store_name}}: Hello {{customer_name}}, natanggap na po namin ang order {{order_number}} . '
            . 'Pakihanda po ang {{total_payable}}. Kung may babaguhin sa address, mag-reply lang po. Para sa tanong, {{support_contact}}.',
            'operator',
            self::NOW,
        ));

        (new TestOrders($app))->installDefaults(self::NOW + 1000);

        self::assertSame(OrderConfirmationTemplate::BODY, $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID)->body);
        $tagalog = $app->templates->find(OrderConfirmationTemplate::TAGALOG_ID);
        self::assertSame(
            '{{store_name}}: Hello {{customer_name}}, natanggap na po namin ang order {{order_number}}. '
            . 'Pakihanda po ang {{total_payable}}. Kung may itatama sa address, i-reply lang po ang kumpletong address. Para sa tanong, {{support_contact}}.',
            $tagalog->body,
        );
        self::assertSame('system', $tagalog->updatedBy);

        // Once only: a wording staff write afterwards is theirs.
        $app->templates->save($tagalog->withBody(OrderConfirmationTemplate::BODY_TAGALOG_V1, 'operator', self::NOW + 2000));
        (new TestOrders($app))->installDefaults(self::NOW + 3000);
        self::assertSame(OrderConfirmationTemplate::BODY_TAGALOG_V1, $app->templates->find(OrderConfirmationTemplate::TAGALOG_ID)->body);
    }

    #[Test]
    public function install_leaves_an_edited_first_text_alone(): void
    {
        $app = $this->app();
        $edited = OrderConfirmationTemplate::default(self::NOW)->withBody(
            '{{store_name}}: {{customer_name}} {{order_number}} {{item_summary}} {{total_payable}} '
            . '{{delivery_address}} {{support_contact}}',
            'operator',
            self::NOW,
        );
        $app->templates->save($edited);

        (new TestOrders($app))->installDefaults(self::NOW + 1000);

        self::assertSame($edited->body, $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID)->body);
    }

    // ---- editing ----

    #[Test]
    public function a_template_can_be_edited_and_the_new_version_is_used(): void
    {
        // §7.1: administrators edit templates, not source.
        $app = $this->app();
        $original = $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID);

        $edited = $original->withBody(
            '{{store_name}}: {{customer_name}}, order {{order_number}} - {{item_summary}}, '
            . 'pay {{total_payable}} at {{delivery_address}}. No action needed if correct, '
            . 'or reply here. Help: {{support_contact}}',
            'operator@velotix',
            self::NOW + 1000,
        );
        $app->templates->save($edited);

        $app->orderService->recordNewOrder($this->order(), self::NOW);
        $row = $app->messages->outboxForOrder('ord_1')[0];

        self::assertStringContainsString('order ord_1 - Wireless earbuds', $row['body']);
        self::assertSame(2, (int) $row['template_version'], 'the new version is recorded');
        self::assertSame('operator@velotix', $app->templates->find($original->templateId)->updatedBy);
    }

    #[Test]
    public function a_stored_template_round_trips_with_every_specified_field(): void
    {
        $app = $this->app();

        $stored = $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID);
        $expected = OrderConfirmationTemplate::default(self::NOW);

        self::assertSame($expected->category, $stored->category);
        self::assertSame($expected->language, $stored->language);
        self::assertSame($expected->body, $stored->body);
        self::assertSame($expected->messageClass, $stored->messageClass);
        self::assertSame($expected->expectedReplyContext, $stored->expectedReplyContext);
        self::assertSame($expected->maxLength, $stored->maxLength);
        self::assertSame($expected->version, $stored->version);
        self::assertSame($expected->updatedBy, $stored->updatedBy);
        self::assertSame(
            $expected->requiredVariableNames(),
            $stored->requiredVariableNames(),
            'declared variables survive persistence',
        );
    }

    #[Test]
    public function the_active_template_lookup_ignores_disabled_ones(): void
    {
        $app = $this->app();
        $template = $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID);
        $app->templates->save($template->withEnabled(false, 'operator', self::NOW));

        self::assertNull($app->templates->activeFor(TemplateCategory::ORDER_CONFIRMATION));
    }

    #[Test]
    public function sms_allow_send_is_closed_by_default_in_this_application(): void
    {
        // The standing rule, asserted where it would be noticed if it changed.
        $app = $this->app();

        self::assertFalse($app->gates->smsAllowSend);
        self::assertNotNull($app->gates->blocksSending());
    }
}
