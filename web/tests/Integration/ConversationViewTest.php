<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Conversation\ConversationState;
use Rts\Domain\Conversation\MessageDirection;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The conversation view (CLAUDE.md §9.5, INBOUND_SMS.md §9).
 *
 * Staff see the thread beside the order timeline, risk score and reasons.
 * Context is what makes an operator's reply effective; a message read without
 * the order's state behind it is a guess.
 */
final class ConversationViewTest extends TestCase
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
    }

    private function order(string $orderId = 'ord_1'): Order
    {
        $order = new Order(
            orderId: $orderId,
            customerId: 'cus_1',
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

    private function send(string $body, int $atMillis, string $id = ''): \Rts\Application\InboundResult
    {
        return $this->app->inbound->process(
            new InboundMessage(
                $id !== '' ? $id : 'dmsg_' . bin2hex(random_bytes(6)),
                '+639000000101',
                $body,
                $atMillis,
            ),
            $atMillis,
        );
    }

    #[Test]
    public function an_inbound_message_opens_a_thread_scoped_to_the_order(): void
    {
        $this->order();
        $result = $this->send('nasaan na', self::NOW + self::HOUR);

        $conversation = $this->app->conversations->find($result->conversationId);

        self::assertNotNull($conversation);
        self::assertSame('cus_1', $conversation->customerId);
        self::assertSame('ord_1', $conversation->orderId);
    }

    #[Test]
    public function a_customer_message_leaves_the_thread_waiting_on_staff(): void
    {
        // A customer who has just said something is waiting on a person, not
        // the other way round.
        $this->order();
        $result = $this->send('nasaan na', self::NOW + self::HOUR);

        self::assertSame(
            ConversationState::PENDING_STAFF,
            $this->app->conversations->find($result->conversationId)->state,
        );
    }

    #[Test]
    public function messages_are_returned_oldest_first(): void
    {
        // Chronological, not newest-first: an operator needs to see what was
        // asked before what was answered, or the replies make no sense.
        $this->order();
        $result = $this->send('nasaan na', self::NOW + self::HOUR, 'dmsg_1');
        $this->send('salamat po', self::NOW + (2 * self::HOUR), 'dmsg_2');
        $this->send('paki tawag po', self::NOW + (3 * self::HOUR), 'dmsg_3');

        $messages = $this->app->conversations->messages($result->conversationId);
        $bodies = array_map(static fn ($m): string => $m->body, $messages);

        self::assertSame(['nasaan na', 'salamat po', 'paki tawag po'], $bodies);
        for ($i = 1; $i < count($messages); $i++) {
            self::assertGreaterThanOrEqual(
                $messages[$i - 1]->createdAtMillis,
                $messages[$i]->createdAtMillis,
            );
        }
    }

    #[Test]
    public function each_message_is_marked_with_its_direction(): void
    {
        $this->order();
        $result = $this->send('nasaan na', self::NOW + self::HOUR);

        foreach ($this->app->conversations->messages($result->conversationId) as $message) {
            self::assertSame(MessageDirection::INBOUND, $message->direction);
        }
    }

    #[Test]
    public function the_classification_is_visible_on_the_message(): void
    {
        $this->order();
        $result = $this->send('wala ako sa bahay bukas', self::NOW + self::HOUR);

        $message = $this->app->conversations->messages($result->conversationId)[0];
        $classification = $message->classification;

        self::assertNotNull($classification);
        self::assertSame('CUSTOMER_UNAVAILABLE', $classification->primaryIntent->value);
        self::assertGreaterThan(0.0, $classification->confidence);
        self::assertNotSame('', $classification->method->value);
        self::assertNotSame([], $classification->matchedKeywords);
        self::assertNotSame('', $classification->classifierVersion);
        self::assertNotSame('', $classification->reasoning);
    }

    #[Test]
    public function a_proposed_value_is_visible_and_labelled_as_a_proposal(): void
    {
        $this->order();
        $result = $this->send('new number 09171234567', self::NOW + self::HOUR);

        $classification = $this->app->conversations->messages($result->conversationId)[0]->classification;

        self::assertSame('09171234567', $classification->entities->proposedPhone);
        // And the customer record is untouched.
        self::assertSame('+639000000101', $this->app->customers->find('cus_1')->phoneE164);
    }

    #[Test]
    public function the_intervention_is_visible_from_the_thread(): void
    {
        $this->order();
        $result = $this->send('cancel po', self::NOW + self::HOUR);

        $message = $this->app->conversations->messages($result->conversationId)[0];

        self::assertNotNull($message->interventionId);
        self::assertSame($result->interventionId, $message->interventionId);
        self::assertNotNull($this->app->interventions->find($message->interventionId));
    }

    #[Test]
    public function the_thread_links_to_the_intervention_it_raised(): void
    {
        $this->order();
        $result = $this->send('cancel po', self::NOW + self::HOUR);

        self::assertSame(
            $result->interventionId,
            $this->app->conversations->find($result->conversationId)->interventionId,
        );
    }

    #[Test]
    public function what_was_refused_is_visible_beside_what_was_done(): void
    {
        // "We classified this as a cancellation and did *not* cancel, because
        // the order was already in transit" is what an auditor needs to read.
        $this->order();
        $result = $this->send('cancel po', self::NOW + self::HOUR);

        $message = $this->app->conversations->messages($result->conversationId)[0];

        self::assertStringContainsString('CREATE_INTERVENTION', $message->actionTaken);
        self::assertNotSame([], $message->refusals);
        self::assertStringContainsString('NOT cancelled', implode(' ', $message->refusals));
    }

    #[Test]
    public function the_resulting_risk_is_recorded_on_the_message(): void
    {
        $this->order();
        $result = $this->send('wala akong order', self::NOW + self::HOUR);

        $message = $this->app->conversations->messages($result->conversationId)[0];

        self::assertSame('CRITICAL', $message->resultingRiskLevel);
        self::assertGreaterThan(0.0, $message->resultingRiskScore);
    }

    #[Test]
    public function two_orders_for_one_customer_get_two_threads(): void
    {
        // A reply about one order filed under the other is exactly the
        // confusion §6.4 refuses to create by guessing.
        $this->order('ord_1');
        $this->order('ord_2');

        $a = $this->send('cancel ord_1', self::NOW + self::HOUR, 'dmsg_a');
        $b = $this->send('cancel ord_2', self::NOW + (2 * self::HOUR), 'dmsg_b');

        self::assertNotSame($a->conversationId, $b->conversationId);
        self::assertSame('ord_1', $this->app->conversations->find($a->conversationId)->orderId);
        self::assertSame('ord_2', $this->app->conversations->find($b->conversationId)->orderId);
    }

    #[Test]
    public function further_messages_join_the_existing_thread(): void
    {
        $this->order();
        $first = $this->send('nasaan na', self::NOW + self::HOUR, 'dmsg_1');
        $second = $this->send('salamat po', self::NOW + (2 * self::HOUR), 'dmsg_2');

        self::assertSame($first->conversationId, $second->conversationId);
        self::assertCount(2, $this->app->conversations->messages($first->conversationId));
    }

    #[Test]
    public function a_thread_can_be_resolved_by_a_person(): void
    {
        $this->order();
        $result = $this->send('nasaan na', self::NOW + self::HOUR);

        $conversation = $this->app->conversations->find($result->conversationId);
        $conversation->resolve('agent_1', self::NOW + (2 * self::HOUR), 'told them it is in transit');
        $this->app->conversations->save($conversation);

        $reloaded = $this->app->conversations->find($result->conversationId);
        self::assertSame(ConversationState::RESOLVED, $reloaded->state);
        self::assertSame('agent_1', $reloaded->assignee);
        self::assertSame('told them it is in transit', $reloaded->summary);
    }
}
