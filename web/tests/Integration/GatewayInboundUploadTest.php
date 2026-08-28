<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Gateway\ApiResult;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Order\Customer;
use Rts\Tests\Support\GatewayHarness;

/**
 * Inbound SMS upload (contract §8).
 *
 * The endpoint's job is small and its restraint is the point: it carries
 * transport facts - sender, body, timestamps, device, ids - and hands them to
 * the pipeline that already owns normalization, classification, intent,
 * intervention and risk. **Nothing about what a customer meant is decided
 * here**, and there is no code path by which the device could influence it.
 *
 * The other rule that shapes this file: **nothing is rejected for being
 * unrecognisable.** A sender who matches no customer and a body that matches no
 * pattern are both stored. `rejected` is for malformed payloads only - an
 * unmatchable message is still a live person trying to reach the seller.
 */
final class GatewayInboundUploadTest extends TestCase
{
    private GatewayHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new GatewayHarness();
    }

    private function upload(array $message, ?string $deviceId = null, ?string $token = null): ApiResult
    {
        return $this->harness->traffic()->uploadInbound([
            'device_id' => $deviceId ?? $this->harness->deviceId,
            'messages' => [$message + [
                'device_message_id' => 'dmsg_' . bin2hex(random_bytes(5)),
                'from' => '+639990000001',
                'to' => '+639990000000',
                'body' => 'wala ako sa bahay bukas',
                'received_at_device' => '2026-08-28T10:31:02+08:00',
                'parts_count' => 1,
                'parts_complete' => true,
                'sim_subscription' => 0,
                'correlation_id' => 'cor_inbound',
            ]],
        ], $this->harness->headers(token: $token));
    }

    private function knownCustomer(): Customer
    {
        $customer = new Customer(
            customerId: 'cus_known',
            name: 'Maria Santos',
            phoneE164: '+639990000001',
        );
        $this->harness->app->customers->save($customer);

        return $customer;
    }

    #[Test]
    public function a_valid_upload_is_accepted_and_issued_a_platform_id(): void
    {
        $response = $this->upload(['device_message_id' => 'dmsg_one']);

        self::assertSame(200, $response->status);
        self::assertCount(1, $response->body['accepted']);
        self::assertSame('dmsg_one', $response->body['accepted'][0]['device_message_id']);
        self::assertSame('ACCEPTED', $response->body['accepted'][0]['status']);
        self::assertStringStartsWith('inm_', $response->body['accepted'][0]['inbound_message_id']);
    }

    #[Test]
    public function the_sender_and_the_body_are_preserved_exactly(): void
    {
        $body = "  Wala AKO sa bahay bukas, pwede ba sabado?  \nSalamat po";
        $this->upload(['device_message_id' => 'dmsg_raw', 'body' => $body]);

        $stored = $this->harness->db->pdo->query(
            "SELECT from_e164, body FROM inbound_messages WHERE device_message_id = 'dmsg_raw'",
        )->fetch();

        // Byte for byte, whitespace and all. Normalization happens later, over
        // a copy; the original is what an operator reads when a classification
        // turns out to be wrong.
        self::assertSame($body, $stored['body']);
        self::assertSame('+639990000001', $stored['from_e164']);
    }

    #[Test]
    public function device_identity_and_both_timestamps_are_recorded(): void
    {
        $this->upload(['device_message_id' => 'dmsg_times']);

        $receipt = $this->harness->app->gatewayQueue->findInboundReceipt('dmsg_times');

        self::assertSame($this->harness->deviceId, $receipt['device_id']);
        self::assertSame(
            \Rts\Domain\Gateway\Iso8601::parse('2026-08-28T10:31:02+08:00'),
            (int) $receipt['received_at_device'],
        );
        // Server receipt time is authoritative for ordering (§1, §11.7); the
        // device's own is advisory and kept beside it.
        self::assertSame($this->harness->now, (int) $receipt['received_at_server']);
        self::assertSame('cor_inbound', $receipt['correlation_id']);
    }

    #[Test]
    public function the_pipeline_owns_classification_and_it_runs(): void
    {
        $this->knownCustomer();

        $this->upload(['device_message_id' => 'dmsg_classified']);

        // The endpoint decided nothing about intent. The existing pipeline
        // matched the sender, classified the reply and marked it processed.
        $row = $this->harness->db->pdo->query(
            "SELECT customer_id, processed_at, quarantined FROM inbound_messages
             WHERE device_message_id = 'dmsg_classified'",
        )->fetch();

        self::assertSame('cus_known', $row['customer_id']);
        self::assertNotNull($row['processed_at']);
        self::assertSame(0, (int) $row['quarantined']);
    }

    #[Test]
    public function an_unmatchable_sender_is_stored_and_quarantined_never_rejected(): void
    {
        $response = $this->upload([
            'device_message_id' => 'dmsg_stranger',
            'from' => '+639998887777',
            'body' => 'qwertyuiop',
        ]);

        // §8: rejected is reserved for malformed payloads. An unrecognisable
        // message is evidence of a live person, and discarding one loses a
        // person, not a row.
        self::assertCount(1, $response->body['accepted']);
        self::assertSame([], $response->body['rejected']);

        $row = $this->harness->db->pdo->query(
            "SELECT quarantined, body FROM inbound_messages WHERE device_message_id = 'dmsg_stranger'",
        )->fetch();
        self::assertSame(1, (int) $row['quarantined']);
        self::assertSame('qwertyuiop', $row['body']);
    }

    #[Test]
    public function a_duplicate_upload_creates_no_second_business_event(): void
    {
        $this->knownCustomer();

        $first = $this->upload(['device_message_id' => 'dmsg_twice']);
        $second = $this->upload(['device_message_id' => 'dmsg_twice']);

        self::assertCount(1, $first->body['accepted']);
        self::assertCount(1, $second->body['duplicates']);
        self::assertSame([], $second->body['accepted']);

        // The same platform id both times, so the device sees a stable answer.
        self::assertSame(
            $first->body['accepted'][0]['inbound_message_id'],
            $second->body['duplicates'][0]['inbound_message_id'],
        );

        // And exactly one stored message, one conversation entry.
        self::assertSame(
            1,
            (int) $this->harness->db->pdo->query('SELECT COUNT(*) FROM inbound_messages')->fetchColumn(),
        );
        self::assertSame(
            1,
            (int) $this->harness->db->pdo->query(
                "SELECT COUNT(*) FROM conversation_messages WHERE direction = 'INBOUND'",
            )->fetchColumn(),
        );
    }

    #[Test]
    public function another_devices_message_id_cannot_be_claimed(): void
    {
        $this->upload(['device_message_id' => 'dmsg_mine']);
        $other = $this->harness->enrolSecondDevice();

        $response = $this->upload(
            ['device_message_id' => 'dmsg_mine'],
            deviceId: $other['deviceId'],
            token: $other['token'],
        );

        // A collision, not a duplicate. Answering `duplicates` would tell the
        // second device its message was safely stored when a different message
        // is what is actually on file.
        self::assertSame([], $response->body['duplicates']);
        self::assertSame(
            'DEVICE_MESSAGE_ID_CLAIMED_BY_ANOTHER_DEVICE',
            $response->body['rejected'][0]['reason'],
        );
    }

    #[Test]
    public function a_malformed_message_is_rejected_and_its_neighbours_are_not(): void
    {
        $response = $this->harness->traffic()->uploadInbound([
            'device_id' => $this->harness->deviceId,
            'messages' => [
                ['device_message_id' => 'dmsg_bad', 'from' => '+639990000001'],  // no body
                [
                    'device_message_id' => 'dmsg_good',
                    'from' => '+639990000001',
                    'body' => 'ok po',
                    'received_at_device' => '2026-08-28T10:31:02+08:00',
                    'parts_count' => 1,
                    'parts_complete' => true,
                    'correlation_id' => 'cor_x',
                ],
            ],
        ], $this->harness->headers());

        self::assertSame(
            [['device_message_id' => 'dmsg_bad', 'status' => 'REJECTED', 'reason' => 'MALFORMED']],
            $response->body['rejected'],
        );
        self::assertSame('dmsg_good', $response->body['accepted'][0]['device_message_id']);
    }

    #[Test]
    public function an_oversized_body_is_rejected_rather_than_truncated(): void
    {
        $response = $this->upload([
            'device_message_id' => 'dmsg_huge',
            'body' => str_repeat('a', 1601),
        ]);

        // Truncating a customer's reply would produce a different message and
        // classify that one instead.
        self::assertSame('MALFORMED', $response->body['rejected'][0]['reason']);
        self::assertNull($this->harness->app->gatewayQueue->findInboundReceipt('dmsg_huge'));
    }

    #[Test]
    public function a_partial_reassembly_is_recorded_and_routed_to_a_person(): void
    {
        $this->knownCustomer();

        $response = $this->upload([
            'device_message_id' => 'dmsg_partial',
            'body' => 'wala ako',
            'parts_count' => 2,
            'parts_complete' => false,
        ]);

        self::assertCount(1, $response->body['accepted']);

        $receipt = $this->harness->app->gatewayQueue->findInboundReceipt('dmsg_partial');
        self::assertSame(0, (int) $receipt['parts_complete']);
        self::assertSame(2, (int) $receipt['parts_count']);

        // Half a sentence can invert its meaning, so a person reads it.
        $tasks = $this->harness->app->tasks->open();
        self::assertNotSame([], $tasks);
        self::assertStringContainsString('incomplete', $tasks[0]->summary);
    }

    #[Test]
    public function a_complete_message_raises_no_partial_review_task(): void
    {
        $this->knownCustomer();
        $this->upload(['device_message_id' => 'dmsg_whole']);

        foreach ($this->harness->app->tasks->open() as $task) {
            self::assertStringNotContainsString('incomplete', $task->summary);
        }
        self::assertTrue(true);
    }

    #[Test]
    public function an_invalid_token_refuses_the_upload(): void
    {
        $response = $this->upload(['device_message_id' => 'dmsg_notoken'], token: 'nope');

        self::assertSame(401, $response->status);
        self::assertSame('INVALID_TOKEN', $response->errorCode());
        self::assertNull($this->harness->app->gatewayQueue->findInboundReceipt('dmsg_notoken'));
    }

    #[Test]
    public function a_suspended_device_cannot_upload(): void
    {
        $this->harness->setDeviceStatus(DeviceStatus::SUSPENDED);

        $response = $this->upload(['device_message_id' => 'dmsg_suspended']);

        self::assertSame(403, $response->status);
        self::assertSame('DEVICE_SUSPENDED', $response->errorCode());
    }

    #[Test]
    public function a_revoked_device_cannot_upload(): void
    {
        $this->harness->setDeviceStatus(DeviceStatus::REVOKED);

        $response = $this->upload(['device_message_id' => 'dmsg_revoked']);

        self::assertSame(403, $response->status);
        self::assertSame('DEVICE_REVOKED', $response->errorCode());
    }

    #[Test]
    public function a_device_id_that_disagrees_with_the_token_is_refused(): void
    {
        $response = $this->upload(['device_message_id' => 'dmsg_wrongdev'], deviceId: 'dev_other');

        self::assertSame(403, $response->status);
        self::assertSame('INVALID_REQUEST', $response->errorCode());
    }

    #[Test]
    public function an_opt_out_still_reaches_the_layer_zero_override(): void
    {
        $this->knownCustomer();

        $this->upload(['device_message_id' => 'dmsg_stop', 'body' => 'STOP']);

        // The transport carried it; the pipeline suppressed. Neither decision
        // was made by the endpoint, and the fastest-latency rule in the whole
        // platform still runs through the ordinary path.
        self::assertTrue($this->harness->app->customers->find('cus_known')->suppressed);
    }
}
