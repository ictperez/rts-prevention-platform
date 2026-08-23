<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The transport that replaces the phone.
 *
 * It is a fake, not a mock: it implements the semantics that are easy to get
 * wrong and expensive to discover on hardware, so they are exercised on every
 * test run instead of once on a handset.
 */
final class FakeSmsTransportTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private FakeSmsTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeSmsTransport(self::NOW);
    }

    private function message(string $id = 'msg_1', string $to = '+63000000101', string $body = 'hello'): OutboundMessage
    {
        return new OutboundMessage($id, $to, $body, self::NOW, self::NOW + 3600_000);
    }

    #[Test]
    public function it_accepts_a_valid_message_and_records_what_would_have_been_sent(): void
    {
        $result = $this->transport->send($this->message());

        self::assertSame(SendOutcome::ACCEPTED, $result->outcome);
        self::assertCount(1, $this->transport->sentMessages());
        self::assertSame('hello', $this->transport->sentMessages()[0]->body);
    }

    #[Test]
    public function the_same_message_id_never_sends_twice(): void
    {
        // THE CRITICAL ASSERTION. A lost acknowledgement is routine; a customer
        // receiving the same message twice is the failure this prevents.
        $this->transport->send($this->message('msg_dup'));
        $second = $this->transport->send($this->message('msg_dup'));

        self::assertSame(SendOutcome::DUPLICATE_IGNORED, $second->outcome);
        self::assertSame(1, $this->transport->sentCountTo('+63000000101'));
        self::assertStringContainsString('NOT re-sent', $second->detail);
    }

    #[Test]
    public function an_expired_message_is_refused(): void
    {
        $stale = new OutboundMessage('msg_old', '+63000000101', 'arriving today', self::NOW, self::NOW);
        $this->transport->setNow(self::NOW + 1000);

        $result = $this->transport->send($stale);

        self::assertSame(SendOutcome::REJECTED_EXPIRED, $result->outcome);
        self::assertSame([], $this->transport->sentMessages());
    }

    #[Test]
    public function malformed_destinations_and_empty_bodies_are_refused(): void
    {
        self::assertSame(
            SendOutcome::REJECTED_INVALID,
            $this->transport->send($this->message('m1', '09171234567'))->outcome,
        );
        self::assertSame(
            SendOutcome::REJECTED_INVALID,
            $this->transport->send($this->message('m2', '+63000000101', ''))->outcome,
        );
        self::assertSame([], $this->transport->sentMessages());
    }

    #[Test]
    public function an_offline_transport_loses_nothing(): void
    {
        $this->transport->setAvailable(false);

        $result = $this->transport->send($this->message('msg_offline'));

        self::assertSame(SendOutcome::TRANSPORT_UNAVAILABLE, $result->outcome);
        self::assertSame([], $this->transport->sentMessages());

        // And it sends once the transport returns.
        $this->transport->setAvailable(true);
        self::assertSame(SendOutcome::ACCEPTED, $this->transport->send($this->message('msg_offline'))->outcome);
    }

    #[Test]
    public function a_sent_message_produces_a_delivery_event(): void
    {
        $this->transport->send($this->message('msg_1'));

        $events = $this->transport->pollDeliveryEvents();

        self::assertCount(1, $events);
        self::assertSame(MessageStatus::SENT, $events[0]->status);
    }

    #[Test]
    public function events_are_offered_until_they_are_acknowledged(): void
    {
        // Acknowledging before the platform has committed is how an inbound
        // message gets lost between two systems that each think the other has it.
        $this->transport->send($this->message('msg_1'));

        self::assertCount(1, $this->transport->pollDeliveryEvents());
        self::assertCount(1, $this->transport->pollDeliveryEvents(), 'polling must not consume');

        $this->transport->acknowledge(['msg_1'], []);

        self::assertCount(0, $this->transport->pollDeliveryEvents());
    }

    #[Test]
    public function delivery_status_can_advance_as_a_carrier_would(): void
    {
        $this->transport->send($this->message('msg_1'));
        $this->transport->simulateDelivery('msg_1', MessageStatus::DELIVERED);

        $events = $this->transport->pollDeliveryEvents();

        self::assertSame(MessageStatus::DELIVERED, $events[0]->status);
    }

    #[Test]
    public function delivery_unknown_is_terminal_but_not_a_failure(): void
    {
        // Whether the carrier reports delivery at all is unverified (V1).
        // Silence must never be read as "unreachable".
        self::assertTrue(MessageStatus::DELIVERY_UNKNOWN->isTerminal());
        self::assertFalse(MessageStatus::DELIVERY_UNKNOWN->indicatesUnreachable());
        self::assertTrue(MessageStatus::DELIVERY_FAILED->indicatesUnreachable());
    }

    #[Test]
    public function a_customer_reply_is_preserved_verbatim(): void
    {
        $raw = 'wala ako sa bahay bukas, pwede ba sabado?';
        $this->transport->simulateInbound('+63000000102', $raw);

        $inbound = $this->transport->pollInbound();

        self::assertCount(1, $inbound);
        self::assertSame($raw, $inbound[0]->body, 'the raw message is never edited');
    }

    #[Test]
    public function inbound_is_offered_until_acknowledged(): void
    {
        $message = $this->transport->simulateInbound('+63000000102', 'TAMA PO');

        self::assertCount(1, $this->transport->pollInbound());
        $this->transport->acknowledge([], [$message->deviceMessageId]);
        self::assertCount(0, $this->transport->pollInbound());
    }

    #[Test]
    public function segments_are_counted_for_cost_and_length_limits(): void
    {
        self::assertSame(1, $this->message('m', '+63000000101', str_repeat('a', 160))->segmentCount());
        self::assertSame(2, $this->message('m', '+63000000101', str_repeat('a', 161))->segmentCount());
        self::assertSame(4, $this->message('m', '+63000000101', str_repeat('a', 500))->segmentCount());
    }
}
