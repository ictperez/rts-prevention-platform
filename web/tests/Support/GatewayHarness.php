<?php

declare(strict_types=1);

namespace Rts\Tests\Support;

use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gateway\DeviceAuthenticator;
use Rts\Application\Gateway\GatewayApi;
use Rts\Application\Gateway\GatewayHttp;
use Rts\Application\Gateway\GatewayTrafficApi;
use Rts\Application\Gateway\HealthiestDeviceRouter;
use Rts\Application\Gates;
use Rts\Application\SmsDispatcher;
use Rts\Domain\Gateway\DeviceCrypto;
use Rts\Domain\Gateway\EnrolmentCode;
use Rts\Domain\Gateway\GatewayConfig;
use Rts\Domain\Gateway\RequestHeaders;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Messaging\SendResult;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;
use Rts\Infrastructure\Sms\GatewayQueueTransport;

/**
 * An enrolled, activated, authenticated gateway device - in memory.
 *
 * This is the fake Android in every traffic test: a real P-256 key, a real
 * enrolment code redemption, a real signed nonce, and a real bearer token. It
 * is deliberately **not** a stub that says yes: every credential here was
 * obtained by going through the endpoints the device goes through, so a test
 * that leases a message has proved the authentication path as a side effect.
 *
 * Time is a parameter. `advanceSeconds` rebuilds the API objects around the
 * same database at a later instant, so lease expiry and token expiry are
 * exercised by moving the clock rather than by waiting.
 */
final class GatewayHarness
{
    public const NOW = 1_700_000_000_000;
    public const BUSINESS = 'biz_main';

    public readonly App $app;
    public readonly TestDeviceKey $key;
    public readonly Database $db;
    public string $deviceId = '';
    public string $token = '';
    public int $now = self::NOW;

    private GatewayApi $api;
    private GatewayTrafficApi $traffic;
    private GatewayHttp $http;
    private GatewayQueueTransport $transport;
    private SmsDispatcher $queueDispatcher;
    private ?Gates $trafficGates = null;

    public function __construct(
        public readonly GatewayConfig $config = new GatewayConfig(),
        private readonly bool $activate = true,
    ) {
        $this->db = Database::inMemory();
        $this->db->migrate();
        $this->key = new TestDeviceKey();

        // The application's own gates stay closed: this harness is not a way
        // to open SMS_ALLOW_SEND, and nothing it does transmits anything.
        $this->app = new App(
            $this->db,
            Gates::allClosed(),
            new FakeSmsTransport(self::NOW),
            null,
            Clock::fixedAt(self::NOW),
            $config,
        );

        $this->rebuild();
        $this->enrol();

        if ($activate) {
            $this->activateDevice();
        }

        $this->authenticate();
    }

    /** Rebuilds the API objects at the current instant, keeping the database. */
    public function advanceSeconds(int $seconds): void
    {
        $this->now += $seconds * 1000;
        $this->rebuild();
    }

    /**
     * Gives the traffic API the gates the Safety screen would: null (the
     * default) leaves the lease endpoint as it was before the switches existed.
     */
    public function useTrafficGates(?Gates $gates): void
    {
        $this->trafficGates = $gates;
        $this->rebuild();
    }

    public function traffic(): GatewayTrafficApi
    {
        return $this->traffic;
    }

    public function http(): GatewayHttp
    {
        return $this->http;
    }

    public function api(): GatewayApi
    {
        return $this->api;
    }

    /**
     * Puts an authorized message into the queue the way the platform does.
     *
     * Through {@see SmsDispatcher}, never straight into the repository: the
     * point of the queue is that only the send pipeline may fill it, and a test
     * that wrote to it directly would be proving something else.
     *
     * The gate is opened **for this dispatcher only** and the far end is the
     * queue, not a SIM. Nothing is transmitted: the message waits for a device
     * that does not exist outside this process.
     */
    public function enqueue(
        string $to = '+639990000001',
        string $body = 'Kitchen Co: your order is confirmed.',
        ?string $messageId = null,
        ?int $expiresAtMillis = null,
        ?string $orderId = null,
        ?string $customerId = null,
    ): SendResult {
        $message = new OutboundMessage(
            messageId: $messageId ?? 'msg_TEST_' . bin2hex(random_bytes(4)),
            toE164: $to,
            body: $body,
            createdAtMillis: $this->now,
            expiresAtMillis: $expiresAtMillis ?? ($this->now + 7_200_000),
        );

        return $this->queueDispatcher->dispatch($message, $orderId, $customerId);
    }

    public function headers(?string $token = null, ?string $key = null): RequestHeaders
    {
        return new RequestHeaders(
            idempotencyKey: $key ?? bin2hex(random_bytes(16)),
            correlationId: bin2hex(random_bytes(16)),
            deviceId: null,
            bearerToken: $token ?? $this->token,
            appVersion: '0.1.0',
        );
    }

    /** `$_SERVER` as the front controller would build it for one request. */
    public function server(array $overrides = []): array
    {
        return $overrides + [
            'HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(16)),
            'HTTP_X_CORRELATION_ID' => bin2hex(random_bytes(16)),
            'HTTP_X_APP_VERSION' => '0.1.0',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
        ];
    }

    /** Re-runs the challenge/token exchange, e.g. after a suspension is lifted. */
    public function authenticate(): void
    {
        $challenge = $this->api->challenge(['device_id' => $this->deviceId], $this->headers(token: 'none'));
        $nonce = $challenge->body['nonce'];

        $token = $this->api->token([
            'device_id' => $this->deviceId,
            'nonce' => $nonce,
            'signature' => $this->key->sign($nonce),
        ], $this->headers(token: 'none'));

        $this->token = $token->body['access_token'] ?? '';
    }

    /**
     * A second enrolled, activated, authenticated device in the **same**
     * database.
     *
     * Sharing the store is the whole point: a second harness would have its own
     * database, and "device B cannot touch device A's message" would pass
     * trivially because the message would not exist for B to find. Ownership is
     * only meaningfully tested where both devices can see the same rows.
     *
     * @return array{deviceId:string,token:string}
     */
    public function enrolSecondDevice(string $businessId = self::BUSINESS): array
    {
        $key = new TestDeviceKey();
        $code = 'enrol-' . bin2hex(random_bytes(6));
        $this->app->gateway->saveEnrolmentCode(new EnrolmentCode(
            codeHash: DeviceCrypto::sha256Hex($code),
            businessId: $businessId,
            label: 'Second phone',
            registeredMsisdn: '+639990000002',
            issuedAtMillis: $this->now,
            expiresAtMillis: $this->now + 1_800_000,
        ));

        $enrolled = $this->api->enrol([
            'enrolment_code' => $code,
            'device_public_key' => $key->publicKeyBase64Url,
            'device_fingerprint' => 'test/harness/2',
            'android_version' => '15',
            'app_version' => '0.1.0',
            'sim_identity' => str_repeat('b', 64),
        ], $this->headers(token: 'none'));

        $deviceId = $enrolled->body['device_id'];
        $device = $this->app->gateway->findDevice($deviceId);
        $device->activate('operator@example.test', $this->now);
        $this->app->gateway->saveDevice($device);

        $challenge = $this->api->challenge(['device_id' => $deviceId], $this->headers(token: 'none'));
        $nonce = $challenge->body['nonce'];
        $token = $this->api->token([
            'device_id' => $deviceId,
            'nonce' => $nonce,
            'signature' => $key->sign($nonce),
        ], $this->headers(token: 'none'));

        return ['deviceId' => $deviceId, 'token' => $token->body['access_token']];
    }

    public function activateDevice(string $operator = 'operator@example.test'): void
    {
        $device = $this->app->gateway->findDevice($this->deviceId);
        $device->activate($operator, $this->now);
        $this->app->gateway->saveDevice($device);
    }

    public function setDeviceStatus(\Rts\Domain\Gateway\DeviceStatus $status, string $reason = 'test'): void
    {
        $device = $this->app->gateway->findDevice($this->deviceId);
        $device->deviceStatus = $status;
        $this->app->gateway->saveDevice($device);
    }

    private function rebuild(): void
    {
        $clock = Clock::fixedAt($this->now);
        $this->api = new GatewayApi($this->app->gateway, $clock, $this->config);
        $this->traffic = new GatewayTrafficApi(
            $this->app->gatewayQueue,
            $this->app->messages,
            $this->app->inbound,
            new DeviceAuthenticator($this->app->gateway, $clock),
            $this->app->tasks,
            $clock,
            $this->config,
            $this->trafficGates,
        );
        $this->http = new GatewayHttp(
            $this->api,
            $this->traffic,
            $this->app->gateway,
            $clock,
        );
        $this->transport = new GatewayQueueTransport(
            $this->app->gatewayQueue,
            new HealthiestDeviceRouter($this->app->gateway, $this->app->gatewayQueue),
            $clock,
            self::BUSINESS,
            $this->config->leaseSeconds,
        );
        $this->queueDispatcher = new SmsDispatcher(
            $this->transport,
            $this->app->messages,
            Gates::withSmsSendingOpenForTests(),
            $this->app->customers,
        );
    }

    private function enrol(): void
    {
        $code = 'enrol-' . bin2hex(random_bytes(6));
        $this->app->gateway->saveEnrolmentCode(new EnrolmentCode(
            codeHash: DeviceCrypto::sha256Hex($code),
            businessId: self::BUSINESS,
            label: 'Counter phone',
            registeredMsisdn: '+639990000000',
            issuedAtMillis: $this->now,
            expiresAtMillis: $this->now + 1_800_000,
        ));

        $result = $this->api->enrol([
            'enrolment_code' => $code,
            'device_public_key' => $this->key->publicKeyBase64Url,
            'device_fingerprint' => 'test/harness/1',
            'android_version' => '15',
            'app_version' => '0.1.0',
            'sim_identity' => str_repeat('a', 64),
        ], $this->headers(token: 'none'));

        $this->deviceId = $result->body['device_id'];
    }
}
