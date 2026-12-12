<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gates;
use Rts\Application\TestOrders;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Test orders for the live-loop test. The guard is the point: a test order
 * can only be addressed to a number the send gate would allow anyway.
 */
final class TestOrdersTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const STAFF = '+639000000901';

    private function app(Gates $gates): App
    {
        $db = Database::inMemory();
        $db->migrate();

        return new App($db, $gates, new FakeSmsTransport(self::NOW), null, Clock::fixedAt(self::NOW));
    }

    #[Test]
    public function a_number_not_on_the_staff_allowlist_is_refused_and_nothing_is_created(): void
    {
        $app = $this->app(Gates::allClosed());

        try {
            (new TestOrders($app))->create('09000000101', 'Somebody', self::NOW);
            self::fail('a number not on the allowlist must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('SMS_RECIPIENT_ALLOWLIST', $e->getMessage());
            self::assertStringNotContainsString('09000000101', $e->getMessage(), 'the refusal masks the number');
        }

        self::assertSame([], $app->orders->all());
        self::assertNull($app->customers->findByPhone('+639000000101'));
    }

    #[Test]
    public function with_the_gate_closed_the_awareness_message_is_written_and_not_sent(): void
    {
        $app = $this->app(Gates::fromEnvironment(['SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));

        $created = (new TestOrders($app))->create('0900 000 0901', 'Ops Phone', self::NOW);

        $outbox = $app->messages->outboxForOrder($created['order']->orderId);
        self::assertCount(1, $outbox, 'ORDER_CREATED fired the awareness automation');
        self::assertSame('QUEUED', $outbox[0]['status']);
        self::assertSame([], $app->transport->sentMessages());
    }

    #[Test]
    public function with_the_gate_open_to_staff_the_message_reaches_the_staff_phone_only(): void
    {
        $app = $this->app(Gates::withSmsSendingOpenToAllowlistForTests([self::STAFF]));

        $created = (new TestOrders($app))->create(self::STAFF, 'Ops Phone', self::NOW);

        $sent = $app->transport->sentMessages();
        self::assertCount(1, $sent);
        self::assertSame(self::STAFF, $sent[0]->toE164);
        self::assertStringStartsWith('VELOTIX:', $sent[0]->body, 'the brand leads the body');
        self::assertStringContainsString($created['order']->orderId, $sent[0]->body);
    }

    #[Test]
    public function a_staff_reply_closes_the_loop_to_an_intervention(): void
    {
        // The live test, minus the radio: reply to the test order, and the
        // reply is matched, classified, scored and acted on.
        $app = $this->app(Gates::fromEnvironment(['SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $created = (new TestOrders($app))->create(self::STAFF, 'Ops Phone', self::NOW);

        $result = $app->inbound->process(
            new InboundMessage('in_1', self::STAFF, 'Wala ako sa bahay bukas', self::NOW + 60_000),
            self::NOW + 60_000,
        );

        self::assertSame($created['order']->orderId, $result->order?->orderId);
        $interventions = $app->interventions->forOrder($created['order']->orderId);
        self::assertNotEmpty($interventions);
        self::assertSame('RESCHEDULE_DELIVERY', $interventions[0]->type->value);
    }

    #[Test]
    public function a_second_test_order_reuses_the_staff_customer(): void
    {
        $app = $this->app(Gates::fromEnvironment(['SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $orders = new TestOrders($app);

        $a = $orders->create(self::STAFF, 'Ops Phone', self::NOW);
        $b = $orders->create(self::STAFF, 'Ops Phone', self::NOW + 1);

        self::assertSame($a['customer']->customerId, $b['customer']->customerId);
        self::assertNotSame($a['order']->orderId, $b['order']->orderId);
    }
}
