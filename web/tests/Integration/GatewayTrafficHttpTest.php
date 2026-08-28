<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\Gateway\GatewayApi;
use Rts\Application\Gateway\GatewayHttp;
use Rts\Application\Gateway\GatewayTrafficApi;
use Rts\Tests\Support\GatewayHarness;

/**
 * The traffic endpoints over the HTTP envelope: methods, headers, size,
 * parsing, and idempotency (contract §1, §3, §11.5).
 *
 * Everything here is a property of the request rather than of the message, and
 * every one of them fails closed. A request that is not exactly what the
 * contract describes is refused with an envelope the device can parse - never
 * accepted "close enough", and never answered with something that reveals
 * internal state to an unauthenticated caller.
 */
final class GatewayTrafficHttpTest extends TestCase
{
    private GatewayHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new GatewayHarness();
    }

    private function post(string $path, array $body, array $server = []): array
    {
        return $this->harness->http()->handle(
            'POST',
            $path,
            json_encode($body),
            $this->harness->server($server),
        );
    }

    private function decode(array $response): array
    {
        return json_decode($response['body'], true);
    }

    #[Test]
    public function the_lease_is_a_get_and_a_post_to_it_is_405(): void
    {
        $this->harness->enqueue();

        $get = $this->harness->http()->handle(
            'GET',
            GatewayTrafficApi::PATH_MESSAGES,
            '',
            $this->harness->server(['QUERY_STRING' => 'max=5&wait=25']),
        );
        self::assertSame(200, $get['status']);
        self::assertCount(1, $this->decode($get)['messages']);

        $post = $this->post(GatewayTrafficApi::PATH_MESSAGES, []);
        self::assertSame(405, $post['status']);
        self::assertSame('INVALID_REQUEST', $this->decode($post)['error']['code']);
    }

    #[Test]
    #[DataProvider('postOnlyPaths')]
    public function a_get_on_a_command_endpoint_is_405(string $path): void
    {
        $response = $this->harness->http()->handle('GET', $path, '', $this->harness->server());

        // 405 with a parseable envelope, not a fall-through to an HTML 404.
        self::assertSame(405, $response['status']);
        self::assertSame('INVALID_REQUEST', $this->decode($response)['error']['code']);
    }

    /** @return array<string,array{0:string}> */
    public static function postOnlyPaths(): array
    {
        return [
            'ack' => [GatewayTrafficApi::PATH_ACK],
            'status' => [GatewayTrafficApi::PATH_STATUS],
            'inbound' => [GatewayTrafficApi::PATH_INBOUND],
            'heartbeat' => [GatewayApi::PATH_HEARTBEAT],
        ];
    }

    #[Test]
    public function the_lease_needs_no_idempotency_key(): void
    {
        $server = $this->harness->server();
        unset($server['HTTP_IDEMPOTENCY_KEY']);

        $response = $this->harness->http()->handle(
            'GET',
            GatewayTrafficApi::PATH_MESSAGES,
            '',
            $server,
        );

        // §11.5 requires the key on every **non-GET**. Demanding it here would
        // reject the client that already exists.
        self::assertSame(200, $response['status']);
    }

    #[Test]
    #[DataProvider('postOnlyPaths')]
    public function every_post_endpoint_requires_an_idempotency_key(string $path): void
    {
        $server = $this->harness->server();
        unset($server['HTTP_IDEMPOTENCY_KEY']);

        $response = $this->harness->http()->handle('POST', $path, '{}', $server);

        self::assertSame(400, $response['status']);
        self::assertStringContainsString('Idempotency-Key', $this->decode($response)['error']['message']);
    }

    #[Test]
    public function an_exact_replay_returns_the_original_answer_byte_for_byte(): void
    {
        $this->harness->enqueue();
        $lease = $this->harness->traffic()->leaseMessages([], $this->harness->headers());
        $messageId = $lease->body['messages'][0]['message_id'];

        $key = 'idem-' . bin2hex(random_bytes(8));
        $body = [
            'device_id' => $this->harness->deviceId,
            'acks' => [[
                'message_id' => $messageId,
                'result' => 'ACCEPTED',
                'accepted_at' => '2026-08-28T10:00:00+08:00',
            ]],
        ];

        $first = $this->post(GatewayTrafficApi::PATH_ACK, $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);
        $replay = $this->post(GatewayTrafficApi::PATH_ACK, $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);

        self::assertSame($first['body'], $replay['body']);
        // The replay is the *original* answer - "accepted" - not the
        // "duplicate" the second call would have computed. That is the point:
        // no side effect is repeated and no different story is told.
        self::assertCount(1, $this->decode($replay)['accepted']);
    }

    #[Test]
    public function the_same_key_with_a_different_body_replays_rather_than_reprocessing(): void
    {
        $this->harness->enqueue();
        $lease = $this->harness->traffic()->leaseMessages([], $this->harness->headers());
        $messageId = $lease->body['messages'][0]['message_id'];

        $key = 'idem-' . bin2hex(random_bytes(8));
        $this->post(GatewayTrafficApi::PATH_ACK, [
            'device_id' => $this->harness->deviceId,
            'acks' => [[
                'message_id' => $messageId,
                'result' => 'ACCEPTED',
                'accepted_at' => '2026-08-28T10:00:00+08:00',
            ]],
        ], ['HTTP_IDEMPOTENCY_KEY' => $key]);

        $different = $this->post(GatewayTrafficApi::PATH_ACK, [
            'device_id' => $this->harness->deviceId,
            'acks' => [[
                'message_id' => $messageId,
                'result' => 'REJECTED_INVALID',
                'accepted_at' => '2026-08-28T10:05:00+08:00',
            ]],
        ], ['HTTP_IDEMPOTENCY_KEY' => $key]);

        // The key names an operation the server has already answered. The
        // second body is not processed, and - the assertion that matters - the
        // message is NOT abandoned by a request the server never ran.
        self::assertCount(1, $this->decode($different)['accepted']);
        self::assertSame(
            \Rts\Domain\Gateway\QueueState::ACKED,
            $this->harness->app->gatewayQueue->findByGatewayId($messageId)->state,
        );
    }

    #[Test]
    public function the_same_key_on_another_endpoint_is_a_conflict(): void
    {
        $key = 'idem-' . bin2hex(random_bytes(8));

        $this->post(GatewayTrafficApi::PATH_ACK, [
            'device_id' => $this->harness->deviceId,
            'acks' => [],
        ], ['HTTP_IDEMPOTENCY_KEY' => $key]);

        $crossed = $this->post(GatewayTrafficApi::PATH_INBOUND, [
            'device_id' => $this->harness->deviceId,
            'messages' => [],
        ], ['HTTP_IDEMPOTENCY_KEY' => $key]);

        // Replaying the other endpoint's answer would be worse than refusing.
        self::assertSame(409, $crossed['status']);
        self::assertSame('IDEMPOTENCY_CONFLICT', $this->decode($crossed)['error']['code']);
    }

    #[Test]
    public function a_failure_is_replayed_as_a_failure(): void
    {
        $key = 'idem-' . bin2hex(random_bytes(8));
        $body = ['device_id' => $this->harness->deviceId];  // no `acks`

        $first = $this->post(GatewayTrafficApi::PATH_ACK, $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);
        $replay = $this->post(GatewayTrafficApi::PATH_ACK, $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);

        self::assertSame(400, $first['status']);
        self::assertSame(400, $replay['status']);
        self::assertSame($first['body'], $replay['body']);
    }

    #[Test]
    public function an_oversized_body_is_413_before_it_is_parsed(): void
    {
        $response = $this->harness->http()->handle(
            'POST',
            GatewayTrafficApi::PATH_INBOUND,
            str_repeat('x', GatewayHttp::MAX_BODY_BYTES + 1),
            $this->harness->server(),
        );

        self::assertSame(413, $response['status']);
        self::assertSame('PAYLOAD_TOO_LARGE', $this->decode($response)['error']['code']);
    }

    #[Test]
    public function malformed_json_is_refused_rather_than_read_as_an_empty_object(): void
    {
        $response = $this->harness->http()->handle(
            'POST',
            GatewayTrafficApi::PATH_INBOUND,
            '{"device_id": ',
            $this->harness->server(),
        );

        self::assertSame(400, $response['status']);
        self::assertSame('malformed JSON body', $this->decode($response)['error']['message']);
    }

    #[Test]
    public function a_batch_larger_than_the_bound_is_refused(): void
    {
        $items = [];
        for ($i = 0; $i <= $this->harness->config->maxBatchItems; $i++) {
            $items[] = [
                'message_id' => 'msg_' . $i,
                'result' => 'ACCEPTED',
                'accepted_at' => '2026-08-28T10:00:00+08:00',
            ];
        }

        $response = $this->post(GatewayTrafficApi::PATH_ACK, [
            'device_id' => $this->harness->deviceId,
            'acks' => $items,
        ]);

        // A bound, not a rate limit: the 256 KB body cap alone does not stop a
        // request full of tiny repeated objects.
        self::assertSame(400, $response['status']);
        self::assertStringContainsString('exceeds', $this->decode($response)['error']['message']);
    }

    #[Test]
    public function an_expired_token_is_refused(): void
    {
        $this->harness->enqueue();
        $this->harness->advanceSeconds($this->harness->config->tokenTtlSeconds + 1);

        $response = $this->harness->http()->handle(
            'GET',
            GatewayTrafficApi::PATH_MESSAGES,
            '',
            $this->harness->server(),
        );

        self::assertSame(401, $response['status']);
        self::assertSame('INVALID_TOKEN', $this->decode($response)['error']['code']);
    }

    #[Test]
    public function a_missing_bearer_token_is_refused(): void
    {
        $server = $this->harness->server();
        unset($server['HTTP_AUTHORIZATION']);

        $response = $this->harness->http()->handle(
            'GET',
            GatewayTrafficApi::PATH_MESSAGES,
            '',
            $server,
        );

        self::assertSame(401, $response['status']);
        self::assertSame('INVALID_TOKEN', $this->decode($response)['error']['code']);
    }

    #[Test]
    public function an_x_device_id_header_that_disagrees_with_the_token_is_refused(): void
    {
        $response = $this->harness->http()->handle(
            'GET',
            GatewayTrafficApi::PATH_MESSAGES,
            '',
            $this->harness->server(['HTTP_X_DEVICE_ID' => 'dev_someone_else']),
        );

        // The token is the credential and the header is advisory, but a header
        // that contradicts it is a client bug worth refusing rather than
        // quietly ignoring.
        self::assertSame(403, $response['status']);
    }

    #[Test]
    public function the_correlation_id_is_echoed_only_when_the_caller_sent_one(): void
    {
        $withId = $this->harness->http()->handle(
            'GET',
            GatewayTrafficApi::PATH_MESSAGES,
            '',
            $this->harness->server(['HTTP_AUTHORIZATION' => 'Bearer nope', 'HTTP_X_CORRELATION_ID' => 'cor_abc']),
        );
        self::assertSame('cor_abc', $this->decode($withId)['error']['correlation_id']);

        $server = $this->harness->server(['HTTP_AUTHORIZATION' => 'Bearer nope']);
        unset($server['HTTP_X_CORRELATION_ID']);
        $withoutId = $this->harness->http()->handle('GET', GatewayTrafficApi::PATH_MESSAGES, '', $server);

        // Inventing one would put a value in the device's audit trail that the
        // device never issued.
        self::assertArrayNotHasKey('correlation_id', $this->decode($withoutId)['error']);
    }

    #[Test]
    public function every_traffic_path_is_routed_by_the_application(): void
    {
        $router = $this->harness->app->router();

        foreach ([
            GatewayTrafficApi::PATH_MESSAGES,
            GatewayTrafficApi::PATH_ACK,
            GatewayTrafficApi::PATH_STATUS,
            GatewayTrafficApi::PATH_INBOUND,
        ] as $path) {
            $response = $router->dispatch('POST', $path, [], ['REQUEST_METHOD' => 'POST'], '{}');

            // Reached the gateway handler, not the HTML 404 page.
            self::assertSame(
                'application/json; charset=utf-8',
                $response['headers']['Content-Type'] ?? null,
                $path . ' is not routed to the gateway handler',
            );
        }
    }
}
