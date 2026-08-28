<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Gateway\AckResult;
use Rts\Domain\Gateway\Iso8601;
use Rts\Domain\Gateway\JsonFields;
use Rts\Domain\Gateway\Priority;
use Rts\Domain\Gateway\QueuedMessage;
use Rts\Domain\Gateway\QueueState;
use Rts\Domain\Gateway\ReportedStatus;

/**
 * The pure types behind the traffic endpoints.
 *
 * Everything here is a total function over its inputs, which is why it is
 * tested without a database: enum mapping, field reading, and one wire
 * projection. A bug in any of them shows up on a handset as a message that is
 * silently never sent, so they are worth pinning down separately from the
 * endpoints that use them.
 */
final class GatewayTrafficTypesTest extends TestCase
{
    // ---- JsonFields: strict about type, never coercing ---------------------

    #[Test]
    public function a_non_string_where_a_string_belongs_is_refused_not_cast(): void
    {
        $body = ['device_id' => 12, 'label' => true, 'name' => null, 'ok' => 'yes'];

        self::assertNull(JsonFields::text($body, 'device_id'));
        self::assertNull(JsonFields::text($body, 'label'));
        self::assertNull(JsonFields::text($body, 'name'));
        self::assertNull(JsonFields::text($body, 'absent'));
        self::assertSame('yes', JsonFields::text($body, 'ok'));
    }

    #[Test]
    public function bounds_are_inclusive_at_both_ends(): void
    {
        $body = ['v' => 'abc'];

        self::assertSame('abc', JsonFields::bounded($body, 'v', 3, 3));
        self::assertNull(JsonFields::bounded($body, 'v', 4, 10));
        self::assertNull(JsonFields::bounded($body, 'v', 1, 2));
    }

    #[Test]
    public function only_a_json_integer_reads_as_an_integer(): void
    {
        $body = ['a' => 4, 'b' => '4', 'c' => 4.0, 'd' => true];

        self::assertSame(4, JsonFields::int($body, 'a'));
        // A numeric string is a payload that is not the one the contract
        // describes, and casting it would hide that.
        self::assertNull(JsonFields::int($body, 'b'));
        self::assertNull(JsonFields::int($body, 'c'));
        self::assertNull(JsonFields::int($body, 'd'));
    }

    #[Test]
    public function only_a_json_boolean_reads_as_a_boolean(): void
    {
        $body = ['a' => false, 'b' => 'false', 'c' => 0];

        self::assertFalse(JsonFields::bool($body, 'a'));
        self::assertNull(JsonFields::bool($body, 'b'));
        self::assertNull(JsonFields::bool($body, 'c'));
    }

    #[Test]
    public function an_object_list_must_be_a_list_of_objects(): void
    {
        self::assertSame([['a' => 1]], JsonFields::objectList(['x' => [['a' => 1]]], 'x'));
        self::assertSame([], JsonFields::objectList(['x' => []], 'x'));

        self::assertNull(JsonFields::objectList(['x' => 'nope'], 'x'));
        self::assertNull(JsonFields::objectList(['x' => ['a' => 1]], 'x'));   // an object, not a list
        self::assertNull(JsonFields::objectList(['x' => ['nope']], 'x'));     // a list of scalars
        self::assertNull(JsonFields::objectList([], 'x'));
    }

    // ---- enum semantics ----------------------------------------------------

    #[Test]
    #[DataProvider('ackTransitions')]
    public function an_acknowledgement_produces_the_right_queue_state(
        AckResult $result,
        QueueState $expected,
    ): void {
        self::assertSame($expected, $result->resultingState());
    }

    /** @return array<string,array{0:AckResult,1:QueueState}> */
    public static function ackTransitions(): array
    {
        return [
            'accepted holds it' => [AckResult::ACCEPTED, QueueState::ACKED],
            'duplicate also holds it' => [AckResult::DUPLICATE_IGNORED, QueueState::ACKED],
            'expired is terminal' => [AckResult::REJECTED_EXPIRED, QueueState::EXPIRED],
            // Backpressure, not a verdict: the message goes back in the queue.
            'queue full returns it' => [AckResult::REJECTED_QUEUE_FULL, QueueState::QUEUED],
            'invalid is abandoned' => [AckResult::REJECTED_INVALID, QueueState::ABANDONED],
        ];
    }

    #[Test]
    public function a_duplicate_acknowledgement_means_the_device_holds_the_message(): void
    {
        self::assertTrue(AckResult::ACCEPTED->deviceHoldsIt());
        // The single mechanism that stops a customer being messaged twice, and
        // it is a success rather than an error.
        self::assertTrue(AckResult::DUPLICATE_IGNORED->deviceHoldsIt());
        self::assertFalse(AckResult::REJECTED_QUEUE_FULL->deviceHoldsIt());
    }

    #[Test]
    public function only_queued_and_leased_rows_may_be_handed_to_a_device(): void
    {
        self::assertTrue(QueueState::QUEUED->isLeasable());
        self::assertTrue(QueueState::LEASED->isLeasable());
        // ACKED is not leasable: the device's own ledger owns exactly-once
        // from the acknowledgement onward.
        self::assertFalse(QueueState::ACKED->isLeasable());
        self::assertFalse(QueueState::DONE->isLeasable());
        self::assertFalse(QueueState::EXPIRED->isLeasable());
        self::assertFalse(QueueState::ABANDONED->isLeasable());
    }

    #[Test]
    public function retrying_reports_no_platform_status_at_all(): void
    {
        // "No terminal state yet." Anything else would overwrite what the
        // previous attempt established.
        self::assertNull(ReportedStatus::RETRYING->toPlatformStatus());
        self::assertFalse(ReportedStatus::RETRYING->isTerminal());
    }

    #[Test]
    public function a_send_failure_is_not_terminal_because_the_device_retries(): void
    {
        self::assertFalse(ReportedStatus::SEND_FAILED->isTerminal());
        self::assertTrue(ReportedStatus::DELIVERY_FAILED->isTerminal());
    }

    #[Test]
    public function delivery_unknown_is_terminal_and_says_nothing_bad(): void
    {
        self::assertTrue(ReportedStatus::DELIVERY_UNKNOWN->isTerminal());
        self::assertFalse(ReportedStatus::DELIVERY_UNKNOWN->toPlatformStatus()->indicatesUnreachable());
    }

    #[Test]
    public function priority_orders_high_before_normal_before_low(): void
    {
        self::assertLessThan(Priority::NORMAL->rank(), Priority::HIGH->rank());
        self::assertLessThan(Priority::LOW->rank(), Priority::NORMAL->rank());
    }

    // ---- the wire projection ----------------------------------------------

    #[Test]
    public function a_message_with_no_lease_still_reports_a_lease_expiry(): void
    {
        $message = $this->message(leaseExpiresAtMillis: null);

        // JsonCodec.millis() turns an absent or unparseable value into 0, which
        // the device reads as "the lease expired in 1970". Falling back to the
        // message's own expiry is the only value that is both present and true.
        self::assertSame(
            Iso8601::format($message->expiresAtMillis),
            $message->toWire()['lease_expires_at'],
        );
    }

    #[Test]
    public function availability_needs_a_leasable_state_an_unexpired_message_and_a_lapsed_lease(): void
    {
        $now = 1_000_000;

        self::assertTrue($this->message(state: QueueState::QUEUED)->isAvailableAt($now));

        // Leased and still held: not available.
        self::assertFalse(
            $this->message(state: QueueState::LEASED, leaseExpiresAtMillis: $now + 1)->isAvailableAt($now),
        );
        // Leased and lapsed: available again, with nothing having run.
        self::assertTrue(
            $this->message(state: QueueState::LEASED, leaseExpiresAtMillis: $now)->isAvailableAt($now),
        );
        // Past its own expiry: never, whatever the lease says.
        self::assertFalse(
            $this->message(state: QueueState::QUEUED, expiresAtMillis: $now)->isAvailableAt($now),
        );
        self::assertFalse($this->message(state: QueueState::ACKED)->isAvailableAt($now));
    }

    private function message(
        QueueState $state = QueueState::QUEUED,
        ?int $leaseExpiresAtMillis = null,
        int $expiresAtMillis = 9_000_000,
    ): QueuedMessage {
        return new QueuedMessage(
            gatewayMessageId: 'msg_abc',
            outboxMessageId: 'msg_ORDER_CONFIRMATION_ord_1',
            deviceId: 'dev_1',
            correlationId: 'cor_1',
            toE164: '+639000000101',
            body: 'hello',
            segmentsExpected: 1,
            priority: Priority::NORMAL,
            requestDeliveryReport: true,
            state: $state,
            createdAtMillis: 500_000,
            expiresAtMillis: $expiresAtMillis,
            leaseExpiresAtMillis: $leaseExpiresAtMillis,
        );
    }
}
