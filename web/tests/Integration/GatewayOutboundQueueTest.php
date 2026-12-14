<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\Gates;
use Rts\Application\SmsDispatcher;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\QueueState;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Tests\Support\GatewayHarness;

/**
 * The outbound queue: who may be handed work, and what a lease means.
 *
 * The property under test throughout is that **a message is never lost and
 * never sent twice**. Every failure mode the brief names - a crashed handset, a
 * dropped network, a lapsed lease, a lost acknowledgement - resolves to one of
 * those two outcomes here, and neither of them is "the customer got two
 * messages" or "the customer got none".
 */
final class GatewayOutboundQueueTest extends TestCase
{
    #[Test]
    public function the_send_pipeline_is_the_only_way_into_the_queue(): void
    {
        $harness = new GatewayHarness();

        $result = $harness->enqueue();

        // Queued, not sent. The outbox must not claim an SMS exists before a
        // handset has said it handed one to the network.
        self::assertSame(SendOutcome::QUEUED_FOR_DEVICE, $result->outcome);
        self::assertSame(
            MessageStatus::QUEUED->value,
            $harness->db->pdo->query('SELECT status FROM sms_outbox')->fetchColumn(),
        );
    }

    #[Test]
    public function a_closed_sms_gate_puts_nothing_in_the_queue(): void
    {
        $harness = new GatewayHarness();

        // The application's own dispatcher, with the real gates: closed.
        $gated = new SmsDispatcher(
            new \Rts\Infrastructure\Sms\GatewayQueueTransport(
                $harness->app->gatewayQueue,
                new \Rts\Application\Gateway\HealthiestDeviceRouter(
                    $harness->app->gateway,
                    $harness->app->gatewayQueue,
                ),
                \Rts\Application\Clock::fixedAt($harness->now),
                GatewayHarness::BUSINESS,
            ),
            $harness->app->messages,
            Gates::allClosed(),
            $harness->app->customers,
        );

        $result = $gated->dispatch(
            new \Rts\Domain\Messaging\OutboundMessage(
                'msg_TEST_gated',
                '+639990000001',
                'body',
                $harness->now,
                $harness->now + 3_600_000,
            ),
            null,
            null,
        );

        self::assertSame(SendOutcome::BLOCKED_BY_GATE, $result->outcome);
        // The gate is upstream of the transport, so the device is not merely
        // refused the message - the message never exists for it to be refused.
        self::assertSame([], $harness->app->gatewayQueue->recent());
    }

    #[Test]
    public function an_active_device_leases_an_eligible_message(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue(to: '+639990000001', body: 'Kitchen Co: order 10432 confirmed.');

        $lease = $harness->traffic()->leaseMessages(['max' => '5'], $harness->headers());

        self::assertSame(200, $lease->status);
        self::assertCount(1, $lease->body['messages']);
        self::assertSame('+639990000001', $lease->body['messages'][0]['to']);
        self::assertSame('Kitchen Co: order 10432 confirmed.', $lease->body['messages'][0]['body']);
    }

    #[Test]
    public function switching_sending_off_holds_what_is_already_queued(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue(to: '+639990000001', body: 'Kitchen Co: order 10432 confirmed.');

        // Sending switched off on the Safety screen: the phone is given nothing.
        $harness->useTrafficGates(Gates::allClosed());
        $held = $harness->traffic()->leaseMessages(['max' => '5'], $harness->headers());
        self::assertSame(200, $held->status);
        self::assertSame([], $held->body['messages']);

        // Live again, the same message is handed out.
        $harness->useTrafficGates(Gates::fromEnvironment(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_SCOPE' => 'ALL_CUSTOMERS']));
        $lease = $harness->traffic()->leaseMessages(['max' => '5'], $harness->headers());
        self::assertCount(1, $lease->body['messages']);
    }

    #[Test]
    public function test_mode_hands_out_only_texts_to_the_test_phones(): void
    {
        $harness = new GatewayHarness();
        // Queued while live: one to a customer, one to a test phone.
        $harness->enqueue(to: '+639990000001', body: 'Kitchen Co: order 10432 confirmed.');
        $harness->enqueue(to: '+639990000002', body: 'Kitchen Co: order 10433 confirmed.');

        $harness->useTrafficGates(Gates::fromEnvironment([
            'SMS_ALLOW_SEND' => 'true',
            'SMS_RECIPIENT_SCOPE' => 'ALLOWLIST',
            'SMS_RECIPIENT_ALLOWLIST' => '+639990000002',
        ]));
        $lease = $harness->traffic()->leaseMessages(['max' => '5'], $harness->headers());

        self::assertCount(1, $lease->body['messages']);
        self::assertSame('+639990000002', $lease->body['messages'][0]['to']);
        self::assertSame(0, $lease->body['queue_depth_remaining']);

        // With no test phone at all, nothing is handed out.
        $harness->useTrafficGates(Gates::fromEnvironment(['SMS_ALLOW_SEND' => 'true']));
        self::assertSame([], $harness->traffic()->leaseMessages(['max' => '5'], $harness->headers())->body['messages']);
    }

    #[Test]
    public function an_empty_queue_answers_with_the_idle_poll_interval(): void
    {
        $harness = new GatewayHarness();

        $lease = $harness->traffic()->leaseMessages([], $harness->headers());

        self::assertSame([], $lease->body['messages']);
        self::assertSame(0, $lease->body['queue_depth_remaining']);
        // Nothing to do: come back slowly. A device that polls every 15 seconds
        // at an empty queue burns battery for no reason.
        self::assertSame($harness->config->pollIdleIntervalSeconds, $lease->body['next_poll_after_seconds']);
    }

    #[Test]
    public function a_leased_message_is_not_offered_to_the_same_device_twice(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue();

        $first = $harness->traffic()->leaseMessages([], $harness->headers());
        $second = $harness->traffic()->leaseMessages([], $harness->headers());

        self::assertCount(1, $first->body['messages']);
        // The second poll - a retry, a duplicate request, a second worker -
        // finds nothing. This is the sequential form of the concurrency
        // guarantee: only one claim can win the row.
        self::assertSame([], $second->body['messages']);
    }

    #[Test]
    public function a_message_is_never_offered_to_a_device_it_was_not_assigned_to(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue();

        // A second device in the same store. The message was assigned to the
        // first at enqueue time, so this is ownership being enforced, not the
        // row being absent.
        $other = $harness->enrolSecondDevice();
        $lease = $harness->traffic()->leaseMessages([], $harness->headers(token: $other['token']));

        self::assertSame([], $lease->body['messages']);
    }

    #[Test]
    public function a_lapsed_lease_makes_the_message_available_again(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue();

        $harness->traffic()->leaseMessages([], $harness->headers());

        // The handset died holding the lease. Nothing ran, no job swept
        // anything: the lease simply lapsed.
        $harness->advanceSeconds($harness->config->leaseSeconds + 1);
        $again = $harness->traffic()->leaseMessages([], $harness->headers());

        self::assertCount(1, $again->body['messages']);
        self::assertSame(2, $harness->app->gatewayQueue->recent()[0]->leaseCount);
    }

    #[Test]
    public function an_expired_message_is_never_leased_and_the_outbox_learns_why(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue(expiresAtMillis: $harness->now + 60_000);

        $harness->advanceSeconds(120);
        $lease = $harness->traffic()->leaseMessages([], $harness->headers());

        self::assertSame([], $lease->body['messages']);
        self::assertSame(QueueState::EXPIRED, $harness->app->gatewayQueue->recent()[0]->state);
        // A stale operational message is worse than none, and the outbox has to
        // say so - not sit at QUEUED forever looking like pending work.
        self::assertSame(
            MessageStatus::EXPIRED->value,
            $harness->db->pdo->query('SELECT status FROM sms_outbox')->fetchColumn(),
        );
    }

    #[Test]
    public function a_registered_but_unactivated_device_gets_no_work(): void
    {
        // Enrolled, authenticated, never activated by an operator.
        $harness = new GatewayHarness(activate: false);
        $harness->activateDevice();
        $harness->enqueue();
        $harness->setDeviceStatus(DeviceStatus::REGISTERED);

        $lease = $harness->traffic()->leaseMessages([], $harness->headers());

        // 200 with nothing, not 403: the device is waiting for activation, and
        // telling it to stop forever would be wrong.
        self::assertSame(200, $lease->status);
        self::assertSame([], $lease->body['messages']);
    }

    #[Test]
    public function a_suspended_device_is_refused_work(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue();
        $harness->setDeviceStatus(DeviceStatus::SUSPENDED);

        $lease = $harness->traffic()->leaseMessages([], $harness->headers());

        self::assertSame(403, $lease->status);
        self::assertSame('DEVICE_SUSPENDED', $lease->errorCode());
    }

    #[Test]
    public function a_revoked_device_is_refused_work(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue();
        $harness->setDeviceStatus(DeviceStatus::REVOKED);

        $lease = $harness->traffic()->leaseMessages([], $harness->headers());

        self::assertSame(403, $lease->status);
        self::assertSame('DEVICE_REVOKED', $lease->errorCode());
    }

    #[Test]
    public function the_batch_size_is_clamped_to_the_configured_maximum(): void
    {
        $harness = new GatewayHarness();
        for ($i = 0; $i < 8; $i++) {
            $harness->enqueue(messageId: 'msg_TEST_' . $i);
        }

        $lease = $harness->traffic()->leaseMessages(['max' => '500'], $harness->headers());

        self::assertCount($harness->config->maxLeaseBatch, $lease->body['messages']);
        self::assertSame(
            8 - $harness->config->maxLeaseBatch,
            $lease->body['queue_depth_remaining'],
        );
    }

    #[Test]
    public function an_unparseable_max_falls_back_rather_than_failing(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue();

        $lease = $harness->traffic()->leaseMessages(['max' => 'lots'], $harness->headers());

        self::assertSame(200, $lease->status);
        self::assertCount(1, $lease->body['messages']);
    }

    #[Test]
    public function dispatching_the_same_message_twice_queues_it_once(): void
    {
        $harness = new GatewayHarness();

        $first = $harness->enqueue(messageId: 'msg_TEST_same');
        $second = $harness->enqueue(messageId: 'msg_TEST_same');

        self::assertSame(SendOutcome::QUEUED_FOR_DEVICE, $first->outcome);
        // A duplicate is a success: it is what stops the customer being
        // messaged twice, and it is not an error to report as one.
        self::assertSame(SendOutcome::DUPLICATE_IGNORED, $second->outcome);
        self::assertCount(1, $harness->app->gatewayQueue->recent());

        // And it establishes no new fact: the message is still only queued.
        self::assertSame(
            MessageStatus::QUEUED->value,
            $harness->db->pdo->query('SELECT status FROM sms_outbox')->fetchColumn(),
        );
    }

    #[Test]
    public function a_duplicate_dispatch_never_rewrites_what_the_handset_reported(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue(messageId: 'msg_TEST_reported');

        $lease = $harness->traffic()->leaseMessages([], $harness->headers());
        $gatewayId = $lease->body['messages'][0]['message_id'];
        $harness->traffic()->acknowledge([
            'device_id' => $harness->deviceId,
            'acks' => [[
                'message_id' => $gatewayId,
                'result' => 'ACCEPTED',
                'accepted_at' => '2026-08-28T10:00:00+08:00',
            ]],
        ], $harness->headers());
        $harness->traffic()->reportStatus([
            'device_id' => $harness->deviceId,
            'statuses' => [[
                'message_id' => $gatewayId,
                'correlation_id' => 'cor_x',
                'status' => 'DELIVERED',
                'occurred_at' => '2026-08-28T10:00:40+08:00',
                'attempt' => 1,
            ]],
        ], $harness->headers());

        // A retry of the original dispatch - a redelivered webhook, a rerun
        // job - arrives after the customer already has the message.
        $harness->enqueue(messageId: 'msg_TEST_reported');

        // It must not undo what the handset told us. Resetting DELIVERED to
        // SENT would destroy the one risk-reducing fact the message produced.
        self::assertSame(
            MessageStatus::DELIVERED->value,
            $harness->db->pdo->query('SELECT status FROM sms_outbox')->fetchColumn(),
        );
    }

    #[Test]
    public function nothing_is_queued_when_no_active_device_serves_the_business(): void
    {
        $harness = new GatewayHarness(activate: false);

        $result = $harness->enqueue();

        // Queued in the outbox, not transported. It is never sent from another
        // brand's SIM because no such fallback exists.
        self::assertSame(SendOutcome::TRANSPORT_UNAVAILABLE, $result->outcome);
        self::assertSame([], $harness->app->gatewayQueue->recent());
        self::assertSame(
            MessageStatus::QUEUED->value,
            $harness->db->pdo->query('SELECT status FROM sms_outbox')->fetchColumn(),
        );
    }

    #[Test]
    public function cancelling_an_order_withdraws_what_no_phone_has_taken_and_leaves_the_rest(): void
    {
        $harness = new GatewayHarness();
        $harness->enqueue(messageId: 'msg_A_ord_1', orderId: 'ord_1');
        $harness->traffic()->leaseMessages(['max' => '1'], $harness->headers());   // the phone takes A
        $harness->enqueue(messageId: 'msg_B_ord_1', orderId: 'ord_1');              // B still waiting
        $harness->enqueue(messageId: 'msg_C_ord_2', orderId: 'ord_2');              // another order

        $cancelled = $harness->app->messages->cancelQueuedForOrder('ord_1', 'order cancelled');

        self::assertSame(1, $cancelled);
        $outbox = $harness->db->pdo->query('SELECT message_id, status FROM sms_outbox ORDER BY message_id')
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame('QUEUED', $outbox['msg_A_ord_1'], 'the phone may be sending it; not called cancelled');
        self::assertSame('CANCELLED', $outbox['msg_B_ord_1']);
        self::assertSame('QUEUED', $outbox['msg_C_ord_2']);

        $queue = $harness->db->pdo->query('SELECT outbox_message_id, state FROM gateway_outbound_queue')
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(QueueState::CANCELLED->value, $queue['msg_B_ord_1']);

        // A later poll is offered only the other order's message.
        $lease = $harness->traffic()->leaseMessages(['max' => '5'], $harness->headers());
        self::assertSame(['msg_C_ord_2'], array_map(
            static fn (array $m): string => (string) $harness->db->pdo
                ->query("SELECT outbox_message_id FROM gateway_outbound_queue WHERE gateway_message_id = '" . $m['message_id'] . "'")
                ->fetchColumn(),
            $lease->body['messages'],
        ));
    }
}
