<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Gateway\AckResult;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\QueueState;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Tests\Support\GatewayHarness;

/**
 * Message acknowledgement (contract §6.2).
 *
 * The six outcomes the brief requires are all distinguishable here: accepted,
 * unknown message, wrong device, expired lease, duplicate, and invalid token.
 * The first five are per-item facts in the response; the sixth is the whole
 * request, because a request with no valid credential has no items to speak of.
 */
final class GatewayAcknowledgementTest extends TestCase
{
    private GatewayHarness $harness;
    private string $messageId = '';

    protected function setUp(): void
    {
        $this->harness = new GatewayHarness();
        $this->harness->enqueue();
        $lease = $this->harness->traffic()->leaseMessages([], $this->harness->headers());
        $this->messageId = $lease->body['messages'][0]['message_id'];
    }

    /** @param list<array<string,mixed>> $acks */
    private function ack(array $acks, ?string $deviceId = null): \Rts\Domain\Gateway\ApiResult
    {
        return $this->harness->traffic()->acknowledge([
            'device_id' => $deviceId ?? $this->harness->deviceId,
            'acks' => $acks,
        ], $this->harness->headers());
    }

    private function acceptance(string $messageId, string $result = 'ACCEPTED'): array
    {
        return [
            'message_id' => $messageId,
            'result' => $result,
            'accepted_at' => '2026-08-28T10:00:00+08:00',
        ];
    }

    #[Test]
    public function an_accepted_message_leaves_the_queue_but_stays_unsent(): void
    {
        $response = $this->ack([$this->acceptance($this->messageId)]);

        self::assertSame(200, $response->status);
        self::assertSame([['message_id' => $this->messageId, 'result' => 'ACCEPTED']], $response->body['accepted']);

        $queued = $this->harness->app->gatewayQueue->findByGatewayId($this->messageId);
        self::assertSame(QueueState::ACKED, $queued->state);
        self::assertSame(AckResult::ACCEPTED, $queued->ackResult);

        // The device holds it. It has not sent it, so the outbox must not say
        // it has - SENT arrives later, from the handset that did the sending.
        self::assertSame(
            MessageStatus::QUEUED->value,
            $this->harness->db->pdo->query('SELECT status FROM sms_outbox')->fetchColumn(),
        );
    }

    #[Test]
    public function an_acknowledged_message_is_not_offered_again(): void
    {
        $this->ack([$this->acceptance($this->messageId)]);

        $this->harness->advanceSeconds($this->harness->config->leaseSeconds + 60);
        $lease = $this->harness->traffic()->leaseMessages([], $this->harness->headers());

        // Redelivery stops at the acknowledgement: the device's own dedup
        // ledger owns exactly-once from here, which is the contract's design.
        self::assertSame([], $lease->body['messages']);
    }

    #[Test]
    public function a_duplicate_acknowledgement_produces_no_second_effect(): void
    {
        $this->ack([$this->acceptance($this->messageId)]);
        $second = $this->ack([$this->acceptance($this->messageId)]);

        self::assertSame([['message_id' => $this->messageId]], $second->body['duplicates']);
        self::assertSame([], $second->body['accepted']);
    }

    #[Test]
    public function an_unknown_message_is_rejected_by_item_not_by_request(): void
    {
        $response = $this->ack([
            $this->acceptance('msg_does_not_exist'),
            $this->acceptance($this->messageId),
        ]);

        // One bad item does not throw away the good one beside it.
        self::assertSame(200, $response->status);
        self::assertSame(
            [['message_id' => 'msg_does_not_exist', 'reason' => 'UNKNOWN_MESSAGE']],
            $response->body['rejected'],
        );
        self::assertCount(1, $response->body['accepted']);
    }

    #[Test]
    public function another_devices_message_cannot_be_acknowledged(): void
    {
        // A second device in the same store, so the row is genuinely visible
        // to it and refusal is a decision rather than an absence.
        $other = $this->harness->enrolSecondDevice();

        $response = $this->harness->traffic()->acknowledge([
            'device_id' => $other['deviceId'],
            'acks' => [$this->acceptance($this->messageId)],
        ], $this->harness->headers(token: $other['token']));

        self::assertSame(
            [['message_id' => $this->messageId, 'reason' => 'NOT_LEASED_TO_DEVICE']],
            $response->body['rejected'],
        );

        // And the real owner's message is untouched by the attempt.
        $queued = $this->harness->app->gatewayQueue->findByGatewayId($this->messageId);
        self::assertNull($queued->ackResult);
    }

    #[Test]
    public function an_expired_lease_is_rejected_and_the_message_returns_to_the_queue(): void
    {
        $this->harness->advanceSeconds($this->harness->config->leaseSeconds + 1);

        $response = $this->ack([$this->acceptance($this->messageId)]);

        self::assertSame(
            [['message_id' => $this->messageId, 'reason' => 'LEASE_EXPIRED']],
            $response->body['rejected'],
        );

        // Nothing is lost: it will be offered again, and the device will answer
        // DUPLICATE_IGNORED because it already holds it.
        $again = $this->harness->traffic()->leaseMessages([], $this->harness->headers());
        self::assertCount(1, $again->body['messages']);
    }

    #[Test]
    public function a_message_that_was_never_leased_cannot_be_acknowledged(): void
    {
        $this->harness->enqueue(messageId: 'msg_TEST_unleased');
        $unleased = $this->harness->app->gatewayQueue->findByOutboxId('msg_TEST_unleased');

        $response = $this->ack([$this->acceptance($unleased->gatewayMessageId)]);

        self::assertSame(
            [['message_id' => $unleased->gatewayMessageId, 'reason' => 'NOT_LEASED']],
            $response->body['rejected'],
        );
    }

    #[Test]
    public function duplicate_ignored_is_treated_as_a_success(): void
    {
        $response = $this->ack([$this->acceptance($this->messageId, 'DUPLICATE_IGNORED')]);

        self::assertCount(1, $response->body['accepted']);
        self::assertSame(
            QueueState::ACKED,
            $this->harness->app->gatewayQueue->findByGatewayId($this->messageId)->state,
        );
    }

    #[Test]
    public function queue_full_is_backpressure_and_returns_the_message_to_the_queue(): void
    {
        $response = $this->ack([$this->acceptance($this->messageId, 'REJECTED_QUEUE_FULL')]);

        self::assertCount(1, $response->body['accepted']);

        $queued = $this->harness->app->gatewayQueue->findByGatewayId($this->messageId);
        self::assertSame(QueueState::QUEUED, $queued->state);
        // The lease goes with it. A queued row still carrying a live lease
        // would be skipped by the very query meant to offer it again.
        self::assertNull($queued->leaseExpiresAtMillis);

        $again = $this->harness->traffic()->leaseMessages([], $this->harness->headers());
        self::assertCount(1, $again->body['messages']);
    }

    #[Test]
    public function rejected_expired_settles_the_outbox_as_expired(): void
    {
        $this->ack([$this->acceptance($this->messageId, 'REJECTED_EXPIRED')]);

        self::assertSame(
            MessageStatus::EXPIRED->value,
            $this->harness->db->pdo->query('SELECT status FROM sms_outbox')->fetchColumn(),
        );
    }

    #[Test]
    public function rejected_invalid_is_terminal_and_not_retried(): void
    {
        $this->ack([$this->acceptance($this->messageId, 'REJECTED_INVALID')]);

        $queued = $this->harness->app->gatewayQueue->findByGatewayId($this->messageId);
        self::assertSame(QueueState::ABANDONED, $queued->state);
        self::assertSame(
            MessageStatus::SEND_FAILED->value,
            $this->harness->db->pdo->query('SELECT status FROM sms_outbox')->fetchColumn(),
        );

        $again = $this->harness->traffic()->leaseMessages([], $this->harness->headers());
        self::assertSame([], $again->body['messages']);
    }

    #[Test]
    public function an_unrecognised_ack_result_is_refused_not_guessed_at(): void
    {
        $response = $this->ack([$this->acceptance($this->messageId, 'PROBABLY_FINE')]);

        // Contract rule 8: an unknown enum value is never coerced to the
        // nearest-looking member.
        self::assertSame(
            [['message_id' => $this->messageId, 'reason' => 'UNKNOWN_ACK_RESULT']],
            $response->body['rejected'],
        );
        self::assertNull($this->harness->app->gatewayQueue->findByGatewayId($this->messageId)->ackResult);
    }

    #[Test]
    public function an_invalid_token_refuses_the_whole_request(): void
    {
        $response = $this->harness->traffic()->acknowledge([
            'device_id' => $this->harness->deviceId,
            'acks' => [$this->acceptance($this->messageId)],
        ], $this->harness->headers(token: 'not-a-token'));

        self::assertSame(401, $response->status);
        self::assertSame('INVALID_TOKEN', $response->errorCode());
        self::assertNull($this->harness->app->gatewayQueue->findByGatewayId($this->messageId)->ackResult);
    }

    #[Test]
    public function a_device_id_that_disagrees_with_the_token_is_refused(): void
    {
        $response = $this->ack([$this->acceptance($this->messageId)], deviceId: 'dev_someone_else');

        self::assertSame(403, $response->status);
        self::assertSame('INVALID_REQUEST', $response->errorCode());
    }

    #[Test]
    public function a_suspended_device_cannot_acknowledge(): void
    {
        $this->harness->setDeviceStatus(DeviceStatus::SUSPENDED);

        $response = $this->ack([$this->acceptance($this->messageId)]);

        self::assertSame(403, $response->status);
        self::assertSame('DEVICE_SUSPENDED', $response->errorCode());
    }
}
