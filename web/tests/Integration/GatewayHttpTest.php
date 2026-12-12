<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gateway\GatewayApi;
use Rts\Application\Gates;
use Rts\Domain\Gateway\DeviceCrypto;
use Rts\Domain\Gateway\EnrolmentCode;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;
use Rts\Tests\Support\TestDeviceKey;

/**
 * The HTTP envelope (contract §1, §3, §11.5), against the behaviour
 * `cloud/src/test/.../HttpEndToEndTest.kt` encodes.
 *
 * Driven through the application's **real router**, so the routing, the method
 * handling and the idempotency layer are exercised together - the same path a
 * request from the handset takes.
 */
final class GatewayHttpTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App(
            $db,
            Gates::allClosed(),
            new FakeSmsTransport(self::NOW),
            null,
            Clock::fixedAt(self::NOW),
        );
    }

    private function issueCode(): string
    {
        $code = DeviceCrypto::randomToken(15);
        $this->app->gateway->saveEnrolmentCode(new EnrolmentCode(
            codeHash: DeviceCrypto::sha256Hex($code),
            businessId: 'biz_test',
            label: 'test handset',
            registeredMsisdn: '+63000000000',
            issuedAtMillis: self::NOW,
            expiresAtMillis: self::NOW + (30 * 60_000),
        ));

        return $code;
    }

    /**
     * @param array<string,mixed>|string $body
     * @param array<string,string> $extraHeaders
     * @return array{status:int,body:array<string,mixed>|null,raw:string}
     */
    private function post(string $path, array|string $body, array $extraHeaders = [], string $method = 'POST'): array
    {
        // $extraHeaders first: array union keeps the LEFT operand's value for a
        // duplicate key, so the overrides have to be on the left to win.
        $server = $extraHeaders + [
            'REQUEST_METHOD' => $method,
            'HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(16)),
            'HTTP_X_CORRELATION_ID' => 'corr-' . bin2hex(random_bytes(4)),
            'HTTP_X_APP_VERSION' => '0.1.0',
        ];
        $server['REQUEST_METHOD'] = $method;

        // An empty string in the test means "this header was not sent".
        foreach ($extraHeaders as $name => $value) {
            if ($value === '') {
                unset($server[$name]);
            }
        }

        $raw = is_string($body) ? $body : json_encode($body);
        $response = $this->app->router()->dispatch($method, $path, [], $server, $raw);

        return [
            'status' => $response['status'],
            'body' => json_decode($response['body'], true),
            'raw' => $response['body'],
        ];
    }

    /** @return array<string,mixed> */
    private function enrolmentBody(string $code, TestDeviceKey $key): array
    {
        return [
            'enrolment_code' => $code,
            'device_public_key' => $key->publicKeyBase64Url,
            'device_fingerprint' => 'Xiaomi/test/TQ3A.230805.001',
            'android_version' => '13',
            'app_version' => '0.1.0',
            'sim_identity' => 'sha256-of-sim',
        ];
    }

    /** @return array<string,mixed> */
    private function heartbeatBody(string $deviceId): array
    {
        return [
            'device_id' => $deviceId,
            'app_version' => '0.1.0',
            'android_version' => '13',
            'state' => ['sim_present' => true, 'network_type' => 'MOBILE'],
            'permissions' => ['sms_send' => true],
            'queue' => ['outbound_depth' => 0],
        ];
    }

    // ---- the full sequence -----------------------------------------------

    #[Test]
    public function the_full_enrol_authenticate_and_heartbeat_sequence_works_over_http(): void
    {
        $key = new TestDeviceKey();

        $enrolment = $this->post(GatewayApi::PATH_ENROL, $this->enrolmentBody($this->issueCode(), $key));
        self::assertSame(200, $enrolment['status'], 'enrolment failed: ' . $enrolment['raw']);
        $deviceId = $enrolment['body']['device_id'];

        $challenge = $this->post(GatewayApi::PATH_CHALLENGE, ['device_id' => $deviceId, 'nonce_request' => true]);
        self::assertSame(200, $challenge['status']);
        $nonce = $challenge['body']['nonce'];

        $token = $this->post(GatewayApi::PATH_TOKEN, [
            'device_id' => $deviceId,
            'nonce' => $nonce,
            'signature' => $key->sign($nonce),
        ]);
        self::assertSame(200, $token['status'], 'token failed: ' . $token['raw']);

        $heartbeat = $this->post(
            GatewayApi::PATH_HEARTBEAT,
            $this->heartbeatBody($deviceId),
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token['body']['access_token']],
        );

        self::assertSame(200, $heartbeat['status']);
        self::assertTrue($heartbeat['body']['acknowledged']);
        self::assertSame('REGISTERED', $heartbeat['body']['device_status']);
    }

    // ---- idempotency (§11.5) ---------------------------------------------

    #[Test]
    public function a_replayed_request_returns_the_original_result_without_repeating_the_effect(): void
    {
        $key = bin2hex(random_bytes(16));
        $body = $this->enrolmentBody($this->issueCode(), new TestDeviceKey());

        $first = $this->post(GatewayApi::PATH_ENROL, $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);
        self::assertSame(200, $first['status']);
        $before = count($this->app->gateway->devices());

        $replay = $this->post(GatewayApi::PATH_ENROL, $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);

        self::assertSame(200, $replay['status']);
        self::assertSame($first['raw'], $replay['raw'], 'a replay returns the original outcome byte for byte');
        self::assertCount($before, $this->app->gateway->devices(), 'a replay must not create a second device');
    }

    #[Test]
    public function a_replay_returns_the_original_even_when_the_body_differs(): void
    {
        // The key is the identity of the request, not the body. A device that
        // retries with a slightly different payload still gets its first answer
        // rather than a second effect.
        $key = bin2hex(random_bytes(16));
        $code = $this->issueCode();

        $first = $this->post(GatewayApi::PATH_ENROL, $this->enrolmentBody($code, new TestDeviceKey()), ['HTTP_IDEMPOTENCY_KEY' => $key]);
        $second = $this->post(GatewayApi::PATH_ENROL, ['enrolment_code' => 'totally-different'], ['HTTP_IDEMPOTENCY_KEY' => $key]);

        self::assertSame($first['raw'], $second['raw']);
        self::assertCount(1, $this->app->gateway->devices());
    }

    #[Test]
    public function the_same_idempotency_key_on_a_different_endpoint_is_a_conflict(): void
    {
        $key = bin2hex(random_bytes(16));

        $first = $this->post(GatewayApi::PATH_ENROL, $this->enrolmentBody($this->issueCode(), new TestDeviceKey()), ['HTTP_IDEMPOTENCY_KEY' => $key]);
        self::assertSame(200, $first['status']);

        $reused = $this->post(GatewayApi::PATH_CHALLENGE, ['device_id' => 'dev_x'], ['HTTP_IDEMPOTENCY_KEY' => $key]);

        self::assertSame(409, $reused['status']);
        self::assertSame('IDEMPOTENCY_CONFLICT', $reused['body']['error']['code']);
    }

    #[Test]
    public function a_request_without_an_idempotency_key_is_refused(): void
    {
        $result = $this->post(
            GatewayApi::PATH_ENROL,
            $this->enrolmentBody($this->issueCode(), new TestDeviceKey()),
            ['HTTP_IDEMPOTENCY_KEY' => ''],
        );

        self::assertSame(400, $result['status']);
        self::assertSame('INVALID_REQUEST', $result['body']['error']['code']);
        self::assertSame([], $this->app->gateway->devices());
    }

    #[Test]
    public function an_absurdly_long_idempotency_key_is_refused(): void
    {
        $result = $this->post(
            GatewayApi::PATH_ENROL,
            $this->enrolmentBody($this->issueCode(), new TestDeviceKey()),
            ['HTTP_IDEMPOTENCY_KEY' => str_repeat('k', 500)],
        );

        self::assertSame(400, $result['status']);
    }

    #[Test]
    public function a_failed_request_is_also_replayed_rather_than_retried(): void
    {
        // §11.5 makes no exception for failures: the device asked once and gets
        // one answer, so a retry of a rejected enrolment does not get a second
        // chance at the same code.
        $key = bin2hex(random_bytes(16));

        $first = $this->post(GatewayApi::PATH_ENROL, ['enrolment_code' => 'unknown'], ['HTTP_IDEMPOTENCY_KEY' => $key]);
        self::assertSame(400, $first['status']);

        $replay = $this->post(GatewayApi::PATH_ENROL, ['enrolment_code' => 'unknown'], ['HTTP_IDEMPOTENCY_KEY' => $key]);
        self::assertSame($first['raw'], $replay['raw']);
    }

    // ---- HTTP behaviour ---------------------------------------------------

    #[Test]
    public function unparseable_json_is_refused_rather_than_treated_as_empty(): void
    {
        foreach (['not json at all', '{"unclosed":', '[1,2,3]', 'null', '"a string"'] as $garbage) {
            $result = $this->post(GatewayApi::PATH_ENROL, $garbage);

            self::assertSame(400, $result['status'], "for: $garbage");
            self::assertSame('INVALID_REQUEST', $result['body']['error']['code']);
        }
    }

    #[Test]
    public function an_empty_body_is_refused(): void
    {
        self::assertSame(400, $this->post(GatewayApi::PATH_ENROL, '')['status']);
    }

    #[Test]
    public function get_is_not_accepted_on_a_command_endpoint(): void
    {
        foreach ([
            GatewayApi::PATH_ENROL,
            GatewayApi::PATH_CHALLENGE,
            GatewayApi::PATH_TOKEN,
            GatewayApi::PATH_HEARTBEAT,
        ] as $path) {
            $result = $this->post($path, [], [], 'GET');

            self::assertSame(405, $result['status'], "GET $path");
            // An envelope the device can parse, not an HTML page.
            self::assertSame('INVALID_REQUEST', $result['body']['error']['code']);
        }
    }

    #[Test]
    public function an_oversized_body_is_refused(): void
    {
        $huge = json_encode(['enrolment_code' => str_repeat('x', 300 * 1024)]);

        $result = $this->post(GatewayApi::PATH_ENROL, $huge);

        self::assertSame(413, $result['status']);
        self::assertSame('PAYLOAD_TOO_LARGE', $result['body']['error']['code']);
    }

    #[Test]
    public function every_response_is_json(): void
    {
        $server = [
            'REQUEST_METHOD' => 'POST',
            'HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(16)),
        ];
        $response = $this->app->router()->dispatch(
            'POST',
            GatewayApi::PATH_CHALLENGE,
            [],
            $server,
            json_encode(['device_id' => 'dev_nope']),
        );

        self::assertSame('application/json; charset=utf-8', $response['headers']['Content-Type']);
        self::assertJson($response['body']);
    }

    #[Test]
    public function the_correlation_id_is_echoed_into_the_error(): void
    {
        $result = $this->post(
            GatewayApi::PATH_CHALLENGE,
            ['device_id' => 'dev_nope'],
            ['HTTP_X_CORRELATION_ID' => 'corr-known-value'],
        );

        self::assertSame('corr-known-value', $result['body']['error']['correlation_id']);
    }

    #[Test]
    public function a_bearer_token_is_read_from_the_authorization_header(): void
    {
        $key = new TestDeviceKey();
        $enrolment = $this->post(GatewayApi::PATH_ENROL, $this->enrolmentBody($this->issueCode(), $key));
        $deviceId = $enrolment['body']['device_id'];
        $nonce = $this->post(GatewayApi::PATH_CHALLENGE, ['device_id' => $deviceId])['body']['nonce'];
        $token = $this->post(GatewayApi::PATH_TOKEN, [
            'device_id' => $deviceId, 'nonce' => $nonce, 'signature' => $key->sign($nonce),
        ])['body']['access_token'];

        // Anything that is not "Bearer <token>" is not a token.
        foreach ([
            'Bearer ' . $token => 200,
            $token => 401,
            'Basic ' . $token => 401,
            'Bearer ' => 401,
            'bearer ' . $token => 401,
        ] as $header => $expected) {
            $result = $this->post(
                GatewayApi::PATH_HEARTBEAT,
                $this->heartbeatBody($deviceId),
                ['HTTP_AUTHORIZATION' => $header],
            );

            self::assertSame($expected, $result['status'], "for header: $header");
        }
    }

    #[Test]
    public function the_gateway_endpoints_do_not_shadow_the_operator_screens(): void
    {
        // One application, two surfaces. Adding the API must not break the
        // HTML the operator uses.
        // Unauthenticated, an operator screen is the sign-in redirect - the
        // staff wrapper answers, not a gateway handler.
        self::assertSame(302, $this->app->router()->dispatch('GET', '/')['status']);
        self::assertSame('/login', $this->app->router()->dispatch('GET', '/safety')['headers']['Location']);

        $this->app->staffAuth->setPassword('ops@example.test', 'correct horse battery');
        $cookie = \Rts\Application\StaffAuth::COOKIE . '='
            . $this->app->staffAuth->signIn('ops@example.test', 'correct horse battery', '192.0.2.1')['cookie'];

        self::assertSame(200, $this->app->router()->dispatch('GET', '/', [], ['HTTP_COOKIE' => $cookie])['status']);
        self::assertSame(200, $this->app->router()->dispatch('GET', '/safety', [], ['HTTP_COOKIE' => $cookie])['status']);
    }
}
