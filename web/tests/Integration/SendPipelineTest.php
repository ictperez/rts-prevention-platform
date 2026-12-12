<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The send path, end to end, against a real database and the fake transport.
 */
final class SendPipelineTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private function app(Gates $gates): App
    {
        $db = Database::inMemory();
        $db->migrate();

        return new App($db, $gates, new FakeSmsTransport(self::NOW));
    }

    private function message(string $id = 'msg_1'): OutboundMessage
    {
        return new OutboundMessage($id, '+63000000101', 'VELOTIX: your order is on its way', self::NOW, self::NOW + 3600_000);
    }

    #[Test]
    public function with_the_gate_closed_the_message_is_stored_and_never_transmitted(): void
    {
        // This is what development looks like: complete records, zero SMS.
        $app = $this->app(Gates::allClosed());

        $result = $app->sms->dispatch($this->message(), 'ord_1', 'cus_1');

        self::assertSame(SendOutcome::BLOCKED_BY_GATE, $result->outcome);
        self::assertSame([], $app->transport->sentMessages());

        $outbox = $app->messages->outboxForOrder('ord_1');
        self::assertCount(1, $outbox, 'the message is recorded, not discarded');
        self::assertSame(MessageStatus::QUEUED->value, $outbox[0]['status']);
    }

    #[Test]
    public function with_the_gate_open_the_message_reaches_the_transport(): void
    {
        $app = $this->app(Gates::withSmsSendingOpenForTests());

        $result = $app->sms->dispatch($this->message(), 'ord_1', 'cus_1');

        self::assertTrue($result->isAccepted());
        self::assertCount(1, $app->transport->sentMessages());
        self::assertSame(MessageStatus::SENT->value, $app->messages->outboxForOrder('ord_1')[0]['status']);
    }

    #[Test]
    public function dispatching_the_same_message_twice_produces_one_sms_and_one_outbox_row(): void
    {
        $app = $this->app(Gates::withSmsSendingOpenForTests());

        $app->sms->dispatch($this->message('msg_same'), 'ord_1', 'cus_1');
        $second = $app->sms->dispatch($this->message('msg_same'), 'ord_1', 'cus_1');

        self::assertSame(SendOutcome::DUPLICATE_IGNORED, $second->outcome);
        self::assertSame(1, $app->transport->sentCountTo('+63000000101'));
        self::assertCount(1, $app->messages->outboxForOrder('ord_1'));
    }

    #[Test]
    public function an_unavailable_transport_leaves_the_message_queued_for_retry(): void
    {
        $app = $this->app(Gates::withSmsSendingOpenForTests());
        $app->transport->setAvailable(false);

        $app->sms->dispatch($this->message(), 'ord_1', 'cus_1');

        self::assertSame(MessageStatus::QUEUED->value, $app->messages->outboxForOrder('ord_1')[0]['status']);
    }

    #[Test]
    public function draining_records_delivery_and_inbound_then_acknowledges(): void
    {
        $app = $this->app(Gates::withSmsSendingOpenForTests());
        $app->sms->dispatch($this->message('msg_1'), 'ord_1', 'cus_1');
        $app->transport->simulateDelivery('msg_1', MessageStatus::DELIVERED);
        $app->transport->simulateInbound('+63000000102', 'wala ako sa bahay bukas');

        $counts = $app->sms->drain();

        self::assertSame(['delivery' => 1, 'inbound' => 1], $counts);
        self::assertSame(MessageStatus::DELIVERED->value, $app->messages->outboxForOrder('ord_1')[0]['status']);
        self::assertSame('wala ako sa bahay bukas', $app->messages->recentInbound()[0]['body']);

        // Acknowledged, so a second drain does not re-record the same events.
        self::assertSame(['delivery' => 0, 'inbound' => 0], $app->sms->drain());
    }

    #[Test]
    public function the_same_inbound_message_is_stored_once(): void
    {
        $app = $this->app(Gates::withSmsSendingOpenForTests());
        $app->transport->simulateInbound('+63000000102', 'TAMA PO', 'dmsg_fixed');
        $app->sms->drain();

        $app->transport->simulateInbound('+63000000102', 'TAMA PO', 'dmsg_fixed');
        $app->sms->drain();

        self::assertCount(1, $app->messages->recentInbound());
    }

    #[Test]
    public function with_the_gate_open_to_staff_only_a_customer_message_stays_in_the_outbox(): void
    {
        // The live-test configuration. A message addressed to anyone not on
        // the staff list is recorded and not transmitted, exactly as if the
        // gate were closed.
        $app = $this->app(Gates::withSmsSendingOpenToAllowlistForTests(['+639000000901']));

        $customer = new OutboundMessage('msg_c', '+639000000101', 'VELOTIX: test', self::NOW, self::NOW + 3600_000);
        $staff = new OutboundMessage('msg_s', '+639000000901', 'VELOTIX: test', self::NOW, self::NOW + 3600_000);

        self::assertSame(SendOutcome::BLOCKED_BY_GATE, $app->sms->dispatch($customer, 'ord_1', 'cus_1')->outcome);
        self::assertTrue($app->sms->dispatch($staff, 'ord_2', 'cus_2')->isAccepted());

        $sent = array_map(static fn ($m) => $m->toE164, $app->transport->sentMessages());
        self::assertSame(['+639000000901'], $sent);
    }
}
