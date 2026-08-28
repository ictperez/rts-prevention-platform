<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Gateway\ApiResult;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\QueueState;
use Rts\Domain\Gateway\ReportedStatus;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Tests\Support\GatewayHarness;

/**
 * Delivery status reports (contract §9).
 *
 * Two rules dominate this file, and both are about **not inventing bad news**:
 *
 *  - a duplicate report changes nothing a second time;
 *  - **silence is not failure.** `DELIVERY_UNKNOWN` is a normal terminal state.
 *    Whether SMART returns delivery reports to the handset at all is
 *    unverified (register V1), so if absence of a report were read as
 *    non-delivery the risk model would mark the entire customer base
 *    unreachable on the first day it ran.
 */
final class GatewayDeliveryReportTest extends TestCase
{
    private GatewayHarness $harness;
    private string $messageId = '';

    protected function setUp(): void
    {
        $this->harness = new GatewayHarness();
        $this->harness->enqueue();
        $lease = $this->harness->traffic()->leaseMessages([], $this->harness->headers());
        $this->messageId = $lease->body['messages'][0]['message_id'];
        $this->harness->traffic()->acknowledge([
            'device_id' => $this->harness->deviceId,
            'acks' => [[
                'message_id' => $this->messageId,
                'result' => 'ACCEPTED',
                'accepted_at' => '2026-08-28T10:00:00+08:00',
            ]],
        ], $this->harness->headers());
    }

    private function report(string $status, array $extra = [], ?string $messageId = null): ApiResult
    {
        return $this->harness->traffic()->reportStatus([
            'device_id' => $this->harness->deviceId,
            'statuses' => [$extra + [
                'message_id' => $messageId ?? $this->messageId,
                'correlation_id' => 'cor_test',
                'status' => $status,
                'occurred_at' => '2026-08-28T10:00:20+08:00',
                'attempt' => 1,
            ]],
        ], $this->harness->headers());
    }

    private function outboxStatus(): string
    {
        return (string) $this->harness->db->pdo->query('SELECT status FROM sms_outbox')->fetchColumn();
    }

    #[Test]
    public function a_sent_report_moves_the_outbox_to_sent(): void
    {
        $response = $this->report('SENT', ['segments_sent' => 2]);

        self::assertSame(200, $response->status);
        self::assertSame([['message_id' => $this->messageId, 'status' => 'SENT']], $response->body['accepted']);
        self::assertSame(MessageStatus::SENT->value, $this->outboxStatus());
    }

    #[Test]
    public function carrier_metadata_is_preserved_on_the_report(): void
    {
        $this->report('DELIVERY_FAILED', [
            'segments_sent' => 3,
            'segments_delivered' => 1,
            'platform_result_code' => 4,
            'reason' => 'carrier reported non-delivery for 2 of 3 part(s)',
            'attempt' => 2,
        ]);

        $history = $this->harness->app->gatewayQueue->statusHistory($this->messageId);
        self::assertCount(1, $history);
        self::assertSame(3, (int) $history[0]['segments_sent']);
        self::assertSame(1, (int) $history[0]['segments_delivered']);
        self::assertSame(4, (int) $history[0]['platform_result_code']);
        self::assertSame(2, (int) $history[0]['attempt']);
        self::assertSame('cor_test', $history[0]['correlation_id']);
    }

    #[Test]
    public function the_device_timestamp_is_recorded_and_the_server_time_orders_it(): void
    {
        $this->report('SENT', ['occurred_at' => '2026-08-28T10:00:20+08:00']);

        $history = $this->harness->app->gatewayQueue->statusHistory($this->messageId);
        // What the device observed, kept as reported...
        self::assertSame(
            \Rts\Domain\Gateway\Iso8601::parse('2026-08-28T10:00:20+08:00'),
            (int) $history[0]['occurred_at'],
        );
        // ...and the server's own receipt time beside it, which is what orders
        // events (§11.7). A device with a wrong clock cannot reorder history.
        self::assertSame($this->harness->now, (int) $history[0]['reported_at']);
    }

    #[Test]
    public function an_unreadable_occurred_at_falls_back_rather_than_failing(): void
    {
        $response = $this->report('SENT', ['occurred_at' => 'yesterday-ish']);

        self::assertCount(1, $response->body['accepted']);
        $history = $this->harness->app->gatewayQueue->statusHistory($this->messageId);
        self::assertSame($this->harness->now, (int) $history[0]['occurred_at']);
    }

    #[Test]
    public function a_duplicate_report_creates_no_second_business_event(): void
    {
        $this->report('DELIVERED');
        $second = $this->report('DELIVERED');

        self::assertSame([['message_id' => $this->messageId]], $second->body['duplicates']);
        self::assertSame([], $second->body['accepted']);
        self::assertCount(1, $this->harness->app->gatewayQueue->statusHistory($this->messageId));
    }

    #[Test]
    public function a_terminal_state_is_not_overwritten_by_a_late_earlier_one(): void
    {
        $this->report('DELIVERED');
        $late = $this->report('SENT');

        // Accepted and recorded - the device reported it and the record should
        // show that - but not applied over the delivery that already happened.
        self::assertCount(1, $late->body['accepted']);
        self::assertSame(MessageStatus::DELIVERED->value, $this->outboxStatus());
        self::assertCount(2, $this->harness->app->gatewayQueue->statusHistory($this->messageId));
    }

    #[Test]
    public function a_send_failure_is_not_terminal_so_a_later_success_still_lands(): void
    {
        $this->report('SEND_FAILED', ['reason' => 'radio busy']);
        self::assertSame(MessageStatus::SEND_FAILED->value, $this->outboxStatus());

        // The device retries. Treating SEND_FAILED as terminal would silently
        // discard the outcome of every successful retry.
        $this->report('SENT', ['attempt' => 2]);
        self::assertSame(MessageStatus::SENT->value, $this->outboxStatus());
    }

    #[Test]
    public function retrying_records_the_attempt_and_changes_nothing_else(): void
    {
        $this->report('SENT');
        $response = $this->report('RETRYING', ['attempt' => 2]);

        self::assertCount(1, $response->body['accepted']);
        // "No terminal state yet." Overwriting the outbox with an in-progress
        // marker would erase what the previous attempt established.
        self::assertSame(MessageStatus::SENT->value, $this->outboxStatus());
        self::assertSame(
            QueueState::ACKED,
            $this->harness->app->gatewayQueue->findByGatewayId($this->messageId)->state,
        );
    }

    #[Test]
    public function delivery_unknown_is_a_normal_terminal_state_and_not_a_failure(): void
    {
        $this->report('DELIVERY_UNKNOWN');

        self::assertSame(MessageStatus::DELIVERY_UNKNOWN->value, $this->outboxStatus());
        // The one assertion that matters: it must never feed INVALID_PHONE.
        self::assertFalse(MessageStatus::DELIVERY_UNKNOWN->indicatesUnreachable());
        self::assertSame(
            QueueState::DONE,
            $this->harness->app->gatewayQueue->findByGatewayId($this->messageId)->state,
        );
    }

    #[Test]
    public function absence_of_any_report_is_not_read_as_failure(): void
    {
        // Nothing is reported at all. Time passes.
        $this->harness->advanceSeconds(86_400);

        // The outbox still says what the last known fact was - QUEUED, because
        // the device acknowledged but never reported - and nothing has invented
        // a delivery failure out of the silence.
        self::assertSame(MessageStatus::QUEUED->value, $this->outboxStatus());
        self::assertSame([], $this->harness->app->gatewayQueue->statusHistory($this->messageId));
    }

    #[Test]
    public function only_a_carrier_reported_non_delivery_marks_the_number_unreachable(): void
    {
        $this->report('DELIVERY_FAILED', ['reason' => 'absent subscriber']);

        self::assertSame(MessageStatus::DELIVERY_FAILED->value, $this->outboxStatus());
        self::assertTrue(MessageStatus::DELIVERY_FAILED->indicatesUnreachable());
    }

    #[Test]
    public function an_unknown_message_is_rejected(): void
    {
        $response = $this->report('SENT', messageId: 'msg_nope');

        self::assertSame(
            [['message_id' => 'msg_nope', 'reason' => 'UNKNOWN_MESSAGE']],
            $response->body['rejected'],
        );
    }

    #[Test]
    public function another_devices_message_cannot_be_reported_on(): void
    {
        $other = $this->harness->enrolSecondDevice();

        $response = $this->harness->traffic()->reportStatus([
            'device_id' => $other['deviceId'],
            'statuses' => [[
                'message_id' => $this->messageId,
                'correlation_id' => 'cor_test',
                'status' => 'DELIVERED',
                'occurred_at' => '2026-08-28T10:00:20+08:00',
                'attempt' => 1,
            ]],
        ], $this->harness->headers(token: $other['token']));

        self::assertSame(
            [['message_id' => $this->messageId, 'reason' => 'NOT_LEASED_TO_DEVICE']],
            $response->body['rejected'],
        );
        self::assertSame(MessageStatus::QUEUED->value, $this->outboxStatus());
    }

    #[Test]
    public function an_unrecognised_status_is_refused_not_coerced(): void
    {
        $response = $this->report('PROBABLY_DELIVERED');

        self::assertSame(
            [['message_id' => $this->messageId, 'reason' => 'UNKNOWN_STATUS']],
            $response->body['rejected'],
        );
        self::assertSame(MessageStatus::QUEUED->value, $this->outboxStatus());
    }

    #[Test]
    public function an_invalid_token_refuses_the_whole_report(): void
    {
        $response = $this->harness->traffic()->reportStatus([
            'device_id' => $this->harness->deviceId,
            'statuses' => [],
        ], $this->harness->headers(token: 'nope'));

        self::assertSame(401, $response->status);
        self::assertSame('INVALID_TOKEN', $response->errorCode());
    }

    #[Test]
    public function a_malformed_payload_is_refused(): void
    {
        $missingList = $this->harness->traffic()->reportStatus([
            'device_id' => $this->harness->deviceId,
        ], $this->harness->headers());
        self::assertSame(400, $missingList->status);

        $notObjects = $this->harness->traffic()->reportStatus([
            'device_id' => $this->harness->deviceId,
            'statuses' => ['SENT'],
        ], $this->harness->headers());
        self::assertSame(400, $notObjects->status);

        $noBody = $this->harness->traffic()->reportStatus(null, $this->harness->headers());
        self::assertSame(400, $noBody->status);
    }

    #[Test]
    public function a_revoked_device_cannot_report(): void
    {
        $this->harness->setDeviceStatus(DeviceStatus::REVOKED);

        $response = $this->report('DELIVERED');

        self::assertSame(403, $response->status);
        self::assertSame('DEVICE_REVOKED', $response->errorCode());
    }

    #[Test]
    public function every_contract_status_maps_or_deliberately_does_not(): void
    {
        // A guard against a member being added to the wire enum without a
        // decision being made about what it means to the platform.
        foreach (ReportedStatus::cases() as $status) {
            if ($status === ReportedStatus::RETRYING) {
                self::assertNull($status->toPlatformStatus());
                continue;
            }
            self::assertInstanceOf(MessageStatus::class, $status->toPlatformStatus());
        }
    }
}
