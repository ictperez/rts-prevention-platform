<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Application\InboundOutcome;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Inbound\Intent;
use Rts\Domain\Inbound\OrderMatchMethod;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The inbound pipeline end to end (INBOUND_SMS.md §5).
 */
final class InboundPipelineTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private App $app;
    private FakeSmsTransport $transport;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->transport = new FakeSmsTransport(self::NOW);
        $this->app = new App($db, Gates::allClosed(), $this->transport);
        $this->app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $this->app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
    }

    private function order(
        string $orderId = 'ord_1',
        LifecycleState $state = LifecycleState::ORDER_CREATED,
        string $customerId = 'cus_1',
    ): Order {
        $order = new Order(
            orderId: $orderId,
            customerId: $customerId,
            lifecycleState: $state,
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
        $this->app->orders->save($order);

        return $order;
    }

    private function withAwareness(string $orderId = 'ord_1'): Order
    {
        $order = $this->order($orderId);
        $this->app->orderService->recordNewOrder($order, self::NOW, 'intake_' . $orderId);

        return $order;
    }

    private function inbound(string $body, string $from = '+639000000101', string $id = ''): InboundMessage
    {
        return new InboundMessage(
            $id !== '' ? $id : 'dmsg_' . bin2hex(random_bytes(6)),
            $from,
            $body,
            self::NOW + self::HOUR,
        );
    }

    // ------------------------------------------------------------ stage 1: store

    #[Test]
    public function every_inbound_message_is_stored_before_anything_else_happens(): void
    {
        $this->withAwareness();
        $this->app->inbound->process($this->inbound('wala ako sa bahay'), self::NOW + self::HOUR);

        self::assertCount(1, $this->app->inboundMessages->recent());
    }

    #[Test]
    public function the_stored_body_is_the_raw_message_untouched(): void
    {
        $this->withAwareness();
        $raw = '  Wala   ako sa BAHAY bukas 😊  ';
        $this->app->inbound->process($this->inbound($raw), self::NOW + self::HOUR);

        self::assertSame($raw, (string) $this->app->inboundMessages->recent()[0]['body']);
    }

    // ------------------------------------------------- stage 3: identify customer

    #[Test]
    public function a_sender_is_matched_however_the_number_is_formatted(): void
    {
        $this->withAwareness();

        foreach (['09000000101', '+639000000101', '639000000101', '0900 000 0101'] as $i => $from) {
            $result = $this->app->inbound->process(
                $this->inbound('nasaan na', $from, 'dmsg_fmt_' . $i),
                self::NOW + self::HOUR,
            );
            self::assertSame(InboundOutcome::PROCESSED, $result->outcome, "for: $from");
            self::assertSame('cus_1', $result->customer?->customerId, "for: $from");
        }
    }

    #[Test]
    public function an_unmatched_sender_is_quarantined_and_never_discarded(): void
    {
        $result = $this->app->inbound->process(
            $this->inbound('hello, sino to?', '+639999999999'),
            self::NOW + self::HOUR,
        );

        self::assertSame(InboundOutcome::QUARANTINED, $result->outcome);
        // Stored, flagged, and visible to staff. An unmatched message is still
        // a live person trying to reach the seller.
        self::assertCount(1, $this->app->inboundMessages->quarantined());
        self::assertCount(1, $this->app->inboundMessages->recent());
    }

    #[Test]
    public function a_quarantined_message_produces_no_intervention_and_no_risk_change(): void
    {
        $order = $this->withAwareness();
        $before = $this->app->orders->find($order->orderId)->riskLevel;

        $this->app->inbound->process($this->inbound('CANCEL', '+639999999999'), self::NOW + self::HOUR);

        self::assertSame([], $this->app->interventions->all());
        self::assertSame($before, $this->app->orders->find($order->orderId)->riskLevel);
    }

    // ---------------------------------------------------- stage 4: identify order

    #[Test]
    public function an_explicit_order_reference_wins(): void
    {
        $this->withAwareness('ord_1');
        $this->withAwareness('ord_2');

        $result = $this->app->inbound->process(
            $this->inbound('cancel ord_1 please'),
            self::NOW + self::HOUR,
        );

        self::assertSame(OrderMatchMethod::EXPLICIT_REF, $result->orderMatch);
        self::assertSame('ord_1', $result->order?->orderId);
    }

    #[Test]
    public function the_order_of_the_most_recent_outbound_message_is_used_next(): void
    {
        $this->withAwareness('ord_1');
        $this->withAwareness('ord_2');

        $result = $this->app->inbound->process($this->inbound('nasaan na'), self::NOW + self::HOUR);

        self::assertSame(OrderMatchMethod::RECENT_OUTBOUND, $result->orderMatch);
        self::assertSame('ord_2', $result->order?->orderId);
    }

    #[Test]
    public function a_single_active_order_is_used_when_nothing_was_sent(): void
    {
        $this->order('ord_solo');

        $result = $this->app->inbound->process($this->inbound('nasaan na'), self::NOW + self::HOUR);

        self::assertSame(OrderMatchMethod::SINGLE_ACTIVE, $result->orderMatch);
        self::assertSame('ord_solo', $result->order?->orderId);
    }

    #[Test]
    public function two_plausible_orders_are_recorded_as_ambiguous_and_never_guessed(): void
    {
        // Attaching a cancellation to the wrong order is worse than asking a
        // human, so the platform asks.
        $this->order('ord_a');
        $this->order('ord_b');

        $result = $this->app->inbound->process($this->inbound('cancel po'), self::NOW + self::HOUR);

        self::assertSame(OrderMatchMethod::AMBIGUOUS, $result->orderMatch);
        self::assertNull($result->order);
        self::assertNull($result->interventionId);
    }

    #[Test]
    public function no_order_at_all_is_recorded_as_none(): void
    {
        $result = $this->app->inbound->process($this->inbound('nasaan na'), self::NOW + self::HOUR);

        self::assertSame(OrderMatchMethod::NONE, $result->orderMatch);
        self::assertSame(InboundOutcome::PROCESSED, $result->outcome);
    }

    // ---------------------------------------------------------- deduplication

    #[Test]
    public function a_redelivered_message_is_stored_once_and_processed_once(): void
    {
        $this->withAwareness();
        $message = $this->inbound('wala ako sa bahay bukas', '+639000000101', 'dmsg_fixed');

        $first = $this->app->inbound->process($message, self::NOW + self::HOUR);
        $second = $this->app->inbound->process($message, self::NOW + (2 * self::HOUR));

        self::assertSame(InboundOutcome::PROCESSED, $first->outcome);
        self::assertSame(InboundOutcome::DUPLICATE, $second->outcome);
        self::assertCount(1, $this->app->inboundMessages->recent());
        self::assertCount(1, $this->app->interventions->all());
    }

    #[Test]
    public function a_redelivered_message_cannot_produce_a_second_conversation_entry(): void
    {
        $this->withAwareness();
        $message = $this->inbound('cancel po', '+639000000101', 'dmsg_fixed');

        $result = $this->app->inbound->process($message, self::NOW + self::HOUR);
        $this->app->inbound->process($message, self::NOW + (2 * self::HOUR));

        $messages = $this->app->conversations->messages($result->conversationId);
        $inbound = array_filter($messages, static fn ($m): bool => $m->isInbound());

        self::assertCount(1, $inbound);
    }

    // ------------------------------------------------------------ the full path

    #[Test]
    public function a_customer_saying_they_will_be_out_raises_a_reschedule_case(): void
    {
        $order = $this->withAwareness();

        $result = $this->app->inbound->process(
            $this->inbound('wala ako sa bahay bukas, pwede ba sa Sabado?'),
            self::NOW + self::HOUR,
        );

        self::assertSame(Intent::CUSTOMER_UNAVAILABLE, $result->classification?->primaryIntent);
        self::assertTrue($result->classification->has(Intent::DELIVERY_SCHEDULING));
        self::assertNotNull($result->interventionId);

        $intervention = $this->app->interventions->find($result->interventionId);
        self::assertSame('RESCHEDULE_DELIVERY', $intervention->type->value);
        self::assertSame($order->orderId, $intervention->orderId);
        // The case links back to the message, so an operator reads the
        // customer's actual words rather than the platform's summary.
        self::assertSame($result->message->deviceMessageId, $intervention->sourceRef);
    }

    #[Test]
    public function the_refusals_are_recorded_alongside_what_was_done(): void
    {
        $this->withAwareness();

        $result = $this->app->inbound->process($this->inbound('cancel po'), self::NOW + self::HOUR);

        self::assertNotSame([], $result->refusals);
        self::assertStringContainsString('NOT cancelled', implode(' ', $result->refusals));

        $stored = $this->app->conversations->messages($result->conversationId);
        $inbound = array_values(array_filter($stored, static fn ($m): bool => $m->isInbound()));
        self::assertStringContainsString('NOT cancelled', implode(' ', $inbound[0]->refusals));
    }

    #[Test]
    public function a_status_request_sends_nothing_because_no_template_exists(): void
    {
        // The policy permits a reply; the pipeline refuses to invent one. §7.1:
        // templates are data, and there is no ORDER_STATUS record.
        $this->withAwareness();
        $before = count($this->transport->sentMessages());

        $result = $this->app->inbound->process($this->inbound('nasaan na'), self::NOW + self::HOUR);

        self::assertCount($before, $this->transport->sentMessages());
        self::assertStringContainsString('no status reply was sent', implode(' ', $result->refusals));
    }

    #[Test]
    public function a_call_request_creates_a_task(): void
    {
        $this->withAwareness();

        $result = $this->app->inbound->process($this->inbound('paki tawag po'), self::NOW + self::HOUR);

        self::assertTrue($result->performed('CREATE_TASK'));
        self::assertCount(1, $this->app->tasks->open());
    }

    #[Test]
    public function classification_is_recorded_with_full_provenance(): void
    {
        $this->withAwareness();

        $result = $this->app->inbound->process($this->inbound('wala ako sa bahay'), self::NOW + self::HOUR);
        $stored = $this->app->conversations->messages($result->conversationId);
        $inbound = array_values(array_filter($stored, static fn ($m): bool => $m->isInbound()))[0];

        self::assertSame('CUSTOMER_UNAVAILABLE', $inbound->classification?->primaryIntent->value);
        self::assertNotSame('', $inbound->classification->classifierVersion);
        self::assertNotSame([], $inbound->classification->matchedKeywords);
        self::assertSame('wala ako sa bahay', $inbound->classification->rawBody);
        self::assertSame('WALA AKO SA BAHAY', $inbound->classification->normalizedBody);
        // Frozen at classification time - the order will have moved on.
        self::assertSame('ORDER_CREATED', $inbound->classification->orderStateAtClassification->value);
    }
}
