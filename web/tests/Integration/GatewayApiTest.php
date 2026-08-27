<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gateway\GatewayApi;
use Rts\Application\Gates;
use Rts\Domain\Gateway\DeviceCrypto;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\EnrolmentCode;
use Rts\Domain\Gateway\GatewayConfig;
use Rts\Domain\Gateway\Iso8601;
use Rts\Domain\Gateway\RequestHeaders;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;
use Rts\Tests\Support\TestDeviceKey;

/**
 * The four gateway endpoints, against the behaviour the Kotlin bootstrap
 * encodes (`cloud/src/test/.../GatewayApiTest.kt`).
 *
 * **This is the contract-parity suite.** Every test here reproduces a
 * guarantee that file asserts - the same status codes, the same error codes,
 * the same field names - because the PHP implementation is replacing that
 * service as the device's backend and a difference is a protocol break, not a
 * variation.
 *
 * The tests are not copied line for line: the PHP stores state in the
 * application's own database rather than an in-memory map, so the arrangement
 * differs. What is reproduced is the behaviour.
 */
final class GatewayApiTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private App $app;
    private GatewayApi $api;
    private GatewayConfig $config;
    private int $now = self::NOW;

    protected function setUp(): void
    {
        $this->config = new GatewayConfig();
        $db = Database::inMemory();
        $db->migrate();
        // A clock the test drives, so nonce and token expiry are exercised by
        // moving time rather than by waiting for it.
        $this->app = new App(
            $db,
            Gates::allClosed(),
            new FakeSmsTransport(self::NOW),
            null,
            Clock::fixedAt(self::NOW),
            $this->config,
        );
        $this->api = $this->app->gatewayApi;
    }

    /** Rebuilds the API at a new instant, keeping the same database. */
    private function advanceSeconds(int $seconds): void
    {
        $this->now += $seconds * 1000;
        $this->api = new GatewayApi($this->app->gateway, Clock::fixedAt($this->now), $this->config);
    }

    private function headers(?string $token = null, ?string $deviceId = null): RequestHeaders
    {
        return new RequestHeaders(
            idempotencyKey: bin2hex(random_bytes(16)),
            correlationId: bin2hex(random_bytes(16)),
            deviceId: $deviceId,
            bearerToken: $token,
            appVersion: '0.1.0',
        );
    }

    /** Issues a code and returns the plaintext, as the operator CLI would. */
    private function issueCode(
        int $ttlMillis = 30 * 60_000,
        string $businessId = 'biz_test',
        string $msisdn = '+63000000000',
    ): string {
        $code = DeviceCrypto::randomToken(15);
        $this->app->gateway->saveEnrolmentCode(new EnrolmentCode(
            codeHash: DeviceCrypto::sha256Hex($code),
            businessId: $businessId,
            label: 'test handset',
            registeredMsisdn: $msisdn,
            issuedAtMillis: $this->now,
            expiresAtMillis: $this->now + $ttlMillis,
        ));

        return $code;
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
            'sim_identity' => 'sha256-of-sim-discriminator',
        ];
    }

    private function enrolNewDevice(?TestDeviceKey $key = null): string
    {
        $result = $this->api->enrol($this->enrolmentBody($this->issueCode(), $key ?? new TestDeviceKey()), $this->headers());
        self::assertSame(200, $result->status, 'enrolment should succeed: ' . $result->encode());

        return (string) $result->body['device_id'];
    }

    private function authenticate(string $deviceId, TestDeviceKey $key): string
    {
        $challenge = $this->api->challenge(['device_id' => $deviceId], $this->headers());
        self::assertSame(200, $challenge->status);

        $nonce = (string) $challenge->body['nonce'];
        $token = $this->api->token([
            'device_id' => $deviceId,
            'nonce' => $nonce,
            'signature' => $key->sign($nonce),
        ], $this->headers());

        self::assertSame(200, $token->status, 'authentication should succeed: ' . $token->encode());

        return (string) $token->body['access_token'];
    }

    /** @return array<string,mixed> */
    private function heartbeatBody(
        string $deviceId,
        ?string $carrierName = 'SMART Prepaid',
        ?string $carrierNumeric = '51503',
        ?string $omit = null,
    ): array {
        $body = [
            'device_id' => $deviceId,
            'reported_at' => Iso8601::format($this->now),
            'app_version' => '0.1.0',
            'android_version' => '13',
            'uptime_seconds' => 3600,
            'state' => [
                'sim_present' => true,
                'sim_identity_matches' => true,
                'network_type' => 'MOBILE',
                'network_connected' => true,
                'prepaid_balance' => null,
                'prepaid_balance_available' => false,
                'sim_operator_name' => $carrierName,
                'sim_operator_numeric' => $carrierNumeric,
            ],
            'permissions' => [
                'sms_send' => true,
                'sms_receive' => true,
                'restricted_settings_unlocked' => true,
                'battery_optimisation_exempt' => true,
            ],
            'queue' => [
                'outbound_depth' => 0,
                'outbound_oldest_age_seconds' => 0,
                'inbound_pending_upload' => 0,
                'status_pending_upload' => 0,
            ],
            'counters_since_last_heartbeat' => [
                'sent' => 0, 'send_failed' => 0, 'delivered' => 0,
                'inbound_received' => 0, 'dedup_hits' => 0, 'retries' => 0,
            ],
            'last_error' => null,
            'offline_duration_seconds' => 0,
        ];

        if ($omit !== null) {
            unset($body[$omit]);
        }

        return $body;
    }

    // ---- enrolment -------------------------------------------------------

    #[Test]
    public function a_valid_enrolment_code_registers_the_device(): void
    {
        $key = new TestDeviceKey();
        $result = $this->api->enrol($this->enrolmentBody($this->issueCode(), $key), $this->headers());

        self::assertSame(200, $result->status);

        $deviceId = (string) $result->body['device_id'];
        self::assertStringStartsWith('dev_', $deviceId, 'device id should be server-issued');

        // REGISTERED, never ACTIVE: enrolling a device is not trusting it.
        self::assertSame('REGISTERED', $result->body['device_status']);
        self::assertSame('biz_test', $result->body['business_id']);
        self::assertSame('+63000000000', $result->body['sender_msisdn']);
        self::assertTrue($result->body['requires_self_test']);

        $config = $result->body['config'];
        self::assertSame(60, $config['heartbeat_interval_seconds']);
        self::assertSame(500, $config['local_queue_max']);

        $stored = $this->app->gateway->findDevice($deviceId);
        self::assertNotNull($stored);
        self::assertSame(
            $key->publicKeyBase64Url,
            $stored->publicKeySpki,
            'the device key must be bound at enrolment',
        );
    }

    #[Test]
    public function an_expired_enrolment_code_is_refused(): void
    {
        $code = $this->issueCode(ttlMillis: 60_000);
        $this->advanceSeconds(120);

        $result = $this->api->enrol($this->enrolmentBody($code, new TestDeviceKey()), $this->headers());

        self::assertSame(403, $result->status);
        self::assertSame('INVALID_REQUEST', $result->errorCode());
        self::assertSame([], $this->app->gateway->devices(), 'no device may be created from an expired code');
    }

    #[Test]
    public function an_enrolment_code_cannot_be_used_twice(): void
    {
        $code = $this->issueCode();

        $first = $this->api->enrol($this->enrolmentBody($code, new TestDeviceKey()), $this->headers());
        self::assertSame(200, $first->status);

        $second = $this->api->enrol($this->enrolmentBody($code, new TestDeviceKey()), $this->headers());
        self::assertSame(403, $second->status);
        self::assertCount(1, $this->app->gateway->devices(), 'one code, one device');
    }

    #[Test]
    public function an_unknown_enrolment_code_is_refused(): void
    {
        $result = $this->api->enrol(
            $this->enrolmentBody('never-issued-code', new TestDeviceKey()),
            $this->headers(),
        );

        self::assertSame(403, $result->status);
        self::assertSame('INVALID_REQUEST', $result->errorCode());
    }

    #[Test]
    public function unknown_used_and_expired_codes_are_indistinguishable(): void
    {
        // Telling them apart tells someone guessing codes which guesses were
        // close. All three answer identically.
        $unknown = $this->api->enrol($this->enrolmentBody('never-issued', new TestDeviceKey()), $this->headers());

        $expiredCode = $this->issueCode(ttlMillis: 60_000);
        $this->advanceSeconds(120);
        $expired = $this->api->enrol($this->enrolmentBody($expiredCode, new TestDeviceKey()), $this->headers());

        $usedCode = $this->issueCode();
        $this->api->enrol($this->enrolmentBody($usedCode, new TestDeviceKey()), $this->headers());
        $used = $this->api->enrol($this->enrolmentBody($usedCode, new TestDeviceKey()), $this->headers());

        self::assertSame($unknown->status, $expired->status);
        self::assertSame($unknown->status, $used->status);
        self::assertSame($unknown->body['error']['message'], $expired->body['error']['message']);
        self::assertSame($unknown->body['error']['message'], $used->body['error']['message']);
    }

    #[Test]
    public function a_public_key_that_is_not_p256_is_refused_at_enrolment(): void
    {
        $code = $this->issueCode();
        $body = $this->enrolmentBody($code, new TestDeviceKey());
        $body['device_public_key'] = TestDeviceKey::rsaPublicKeyBase64Url();

        $result = $this->api->enrol($body, $this->headers());

        self::assertSame(400, $result->status);
        self::assertSame('INVALID_REQUEST', $result->errorCode());

        // And the code is untouched, so the operator's code is not wasted by a
        // device that sent a bad key.
        self::assertSame(200, $this->api->enrol($this->enrolmentBody($code, new TestDeviceKey()), $this->headers())->status);
    }

    #[Test]
    public function malformed_device_metadata_is_refused_field_by_field(): void
    {
        foreach ([
            'enrolment_code', 'device_public_key', 'device_fingerprint',
            'android_version', 'app_version',
        ] as $missing) {
            $body = $this->enrolmentBody($this->issueCode(), new TestDeviceKey());
            unset($body[$missing]);

            $result = $this->api->enrol($body, $this->headers());
            self::assertSame(400, $result->status, "missing $missing should be rejected");
            self::assertSame('INVALID_REQUEST', $result->errorCode());
        }

        $oversize = $this->enrolmentBody($this->issueCode(), new TestDeviceKey());
        $oversize['device_fingerprint'] = str_repeat('x', 500);
        self::assertSame(400, $this->api->enrol($oversize, $this->headers())->status);
    }

    #[Test]
    public function a_non_string_field_is_refused_rather_than_coerced(): void
    {
        $body = $this->enrolmentBody($this->issueCode(), new TestDeviceKey());
        $body['app_version'] = 13;

        self::assertSame(400, $this->api->enrol($body, $this->headers())->status);
    }

    #[Test]
    public function the_raw_enrolment_code_is_never_stored(): void
    {
        $code = $this->issueCode();
        $this->api->enrol($this->enrolmentBody($code, new TestDeviceKey()), $this->headers());

        $dump = '';
        foreach ($this->app->db->pdo->query("SELECT name FROM sqlite_master WHERE type='table'") as $table) {
            $name = (string) $table['name'];
            if ($name === 'sqlite_sequence') {
                continue;
            }
            foreach ($this->app->db->pdo->query('SELECT * FROM ' . $name) as $row) {
                $dump .= json_encode($row);
            }
        }

        self::assertStringNotContainsString($code, $dump);
        self::assertStringContainsString(DeviceCrypto::sha256Hex($code), $dump, 'the hash should be there');
    }

    #[Test]
    public function the_enrolment_code_table_has_no_column_for_a_plaintext_code(): void
    {
        $columns = [];
        foreach ($this->app->db->pdo->query('PRAGMA table_info(gateway_enrolment_codes)') as $column) {
            $columns[] = (string) $column['name'];
        }

        self::assertContains('code_hash', $columns);
        self::assertNotContains('code', $columns);
        self::assertNotContains('enrolment_code', $columns);
        self::assertNotContains('plaintext', $columns);
    }

    // ---- challenge -------------------------------------------------------

    #[Test]
    public function a_challenge_issues_a_single_use_nonce(): void
    {
        $deviceId = $this->enrolNewDevice();

        $result = $this->api->challenge(['device_id' => $deviceId], $this->headers());

        self::assertSame(200, $result->status);
        self::assertSame('EC', $result->body['algorithm']);

        $nonce = (string) $result->body['nonce'];
        self::assertGreaterThanOrEqual(32, strlen($nonce), 'nonce should carry real entropy');

        // expires_at is ISO-8601 with an offset: the device parses it with
        // OffsetDateTime.parse, and a bare number would silently become 0.
        $expiresAt = Iso8601::parse((string) $result->body['expires_at']);
        self::assertNotNull($expiresAt);
        self::assertSame($this->now + ($this->config->nonceTtlSeconds * 1000), $expiresAt);
    }

    #[Test]
    public function every_challenge_issues_a_fresh_nonce(): void
    {
        $deviceId = $this->enrolNewDevice();

        $first = (string) $this->api->challenge(['device_id' => $deviceId], $this->headers())->body['nonce'];
        $second = (string) $this->api->challenge(['device_id' => $deviceId], $this->headers())->body['nonce'];

        self::assertNotSame($first, $second);
    }

    #[Test]
    public function an_unknown_device_cannot_obtain_a_challenge_or_a_token(): void
    {
        $challenge = $this->api->challenge(['device_id' => 'dev_nope'], $this->headers());
        self::assertSame(404, $challenge->status);
        self::assertSame('NOT_FOUND', $challenge->errorCode());

        $token = $this->api->token([
            'device_id' => 'dev_nope',
            'nonce' => DeviceCrypto::randomToken(),
            'signature' => DeviceCrypto::randomToken(70),
        ], $this->headers());
        self::assertSame(404, $token->status);
        self::assertSame('NOT_FOUND', $token->errorCode());
    }

    #[Test]
    public function a_revoked_device_is_refused_at_every_step(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);
        $token = $this->authenticate($deviceId, $key);

        $device = $this->app->gateway->findDevice($deviceId);
        $device->revoke('test');
        $this->app->gateway->saveDevice($device);

        $challenge = $this->api->challenge(['device_id' => $deviceId], $this->headers());
        self::assertSame(403, $challenge->status);
        self::assertSame('DEVICE_REVOKED', $challenge->errorCode());

        $heartbeat = $this->api->heartbeat($this->heartbeatBody($deviceId), $this->headers(token: $token));
        self::assertSame(403, $heartbeat->status);
        self::assertSame('DEVICE_REVOKED', $heartbeat->errorCode());
    }

    #[Test]
    public function a_suspended_device_still_authenticates_and_is_told_it_is_suspended(): void
    {
        // Contract §5: a suspended device continues heartbeats only. It has to
        // be able to *hear* that it is suspended - a device cut off entirely
        // would retry forever with no way to learn why.
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);

        $device = $this->app->gateway->findDevice($deviceId);
        $device->suspend('test');
        $this->app->gateway->saveDevice($device);

        $token = $this->authenticate($deviceId, $key);
        $heartbeat = $this->api->heartbeat($this->heartbeatBody($deviceId), $this->headers(token: $token));

        self::assertSame(200, $heartbeat->status);
        self::assertSame('SUSPENDED', $heartbeat->body['device_status']);
    }

    // ---- token -----------------------------------------------------------

    #[Test]
    public function a_valid_ecdsa_proof_yields_a_short_lived_token(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);

        $nonce = (string) $this->api->challenge(['device_id' => $deviceId], $this->headers())->body['nonce'];
        $result = $this->api->token([
            'device_id' => $deviceId,
            'nonce' => $nonce,
            'signature' => $key->sign($nonce),
        ], $this->headers());

        self::assertSame(200, $result->status);
        self::assertNotSame('', $result->body['access_token']);
        self::assertSame(900, $result->body['expires_in']);
        self::assertSame('REGISTERED', $result->body['device_status']);
    }

    #[Test]
    public function a_signature_from_the_wrong_key_is_rejected(): void
    {
        $enrolled = new TestDeviceKey();
        $attacker = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($enrolled);

        $nonce = (string) $this->api->challenge(['device_id' => $deviceId], $this->headers())->body['nonce'];
        $result = $this->api->token([
            'device_id' => $deviceId,
            'nonce' => $nonce,
            'signature' => $attacker->sign($nonce),
        ], $this->headers());

        self::assertSame(401, $result->status);
        self::assertSame('INVALID_TOKEN', $result->errorCode());
    }

    #[Test]
    public function a_corrupted_signature_is_rejected(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);

        $nonce = (string) $this->api->challenge(['device_id' => $deviceId], $this->headers())->body['nonce'];
        $signature = $key->sign($nonce);
        $corrupted = substr($signature, 0, -2) . ($signature[-1] === 'A' ? 'BB' : 'AA');

        $result = $this->api->token([
            'device_id' => $deviceId,
            'nonce' => $nonce,
            'signature' => $corrupted,
        ], $this->headers());

        self::assertSame(401, $result->status);
    }

    #[Test]
    public function a_malformed_signature_is_rejected(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);

        foreach (['not base64!!', DeviceCrypto::base64UrlEncode('nonsense'), str_repeat('A', 100)] as $bad) {
            $nonce = (string) $this->api->challenge(['device_id' => $deviceId], $this->headers())->body['nonce'];
            $result = $this->api->token([
                'device_id' => $deviceId,
                'nonce' => $nonce,
                'signature' => $bad,
            ], $this->headers());

            self::assertSame(401, $result->status, "for: $bad");
        }
    }

    #[Test]
    public function an_expired_nonce_is_rejected_even_with_a_valid_signature(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);
        $nonce = (string) $this->api->challenge(['device_id' => $deviceId], $this->headers())->body['nonce'];

        $this->advanceSeconds($this->config->nonceTtlSeconds + 1);

        $result = $this->api->token([
            'device_id' => $deviceId,
            'nonce' => $nonce,
            'signature' => $key->sign($nonce),
        ], $this->headers());

        self::assertSame(401, $result->status);
        self::assertSame('INVALID_TOKEN', $result->errorCode());
    }

    #[Test]
    public function a_nonce_cannot_be_replayed(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);
        $nonce = (string) $this->api->challenge(['device_id' => $deviceId], $this->headers())->body['nonce'];

        $request = ['device_id' => $deviceId, 'nonce' => $nonce, 'signature' => $key->sign($nonce)];

        self::assertSame(200, $this->api->token($request, $this->headers())->status);
        self::assertSame(401, $this->api->token($request, $this->headers())->status);
    }

    #[Test]
    public function a_failed_proof_still_spends_its_nonce(): void
    {
        // The nonce is consumed before verification, so a wrong signature
        // cannot be retried against the same challenge until one guess lands.
        $key = new TestDeviceKey();
        $attacker = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);
        $nonce = (string) $this->api->challenge(['device_id' => $deviceId], $this->headers())->body['nonce'];

        $wrong = $this->api->token([
            'device_id' => $deviceId,
            'nonce' => $nonce,
            'signature' => $attacker->sign($nonce),
        ], $this->headers());
        self::assertSame(401, $wrong->status);

        $retry = $this->api->token([
            'device_id' => $deviceId,
            'nonce' => $nonce,
            'signature' => $key->sign($nonce),
        ], $this->headers());
        self::assertSame(401, $retry->status, 'a spent nonce stays spent even for the right key');
    }

    #[Test]
    public function a_nonce_issued_for_one_device_cannot_be_used_by_another(): void
    {
        $keyA = new TestDeviceKey();
        $keyB = new TestDeviceKey();
        $deviceA = $this->enrolNewDevice($keyA);
        $deviceB = $this->enrolNewDevice($keyB);

        $nonce = (string) $this->api->challenge(['device_id' => $deviceA], $this->headers())->body['nonce'];

        $result = $this->api->token([
            'device_id' => $deviceB,
            'nonce' => $nonce,
            'signature' => $keyB->sign($nonce),
        ], $this->headers());

        self::assertSame(401, $result->status);
    }

    // ---- heartbeat -------------------------------------------------------

    #[Test]
    public function a_valid_heartbeat_is_acknowledged_and_recorded(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);
        $token = $this->authenticate($deviceId, $key);

        $result = $this->api->heartbeat($this->heartbeatBody($deviceId), $this->headers(token: $token));

        self::assertSame(200, $result->status);
        self::assertTrue($result->body['acknowledged']);
        self::assertSame('REGISTERED', $result->body['device_status']);
        self::assertSame(1, $result->body['config_version']);
        self::assertSame([], $result->body['commands']);
        self::assertNotNull(Iso8601::parse((string) $result->body['server_time']));
        self::assertArrayHasKey('config', $result->body);

        $stored = $this->app->gateway->findDevice($deviceId);
        self::assertSame($this->now, $stored->lastHeartbeatAtMillis);
        self::assertSame('SMART Prepaid', $stored->lastCarrierName);
        self::assertSame('51503', $stored->lastCarrierNumeric);
    }

    #[Test]
    public function carrier_metadata_is_optional_and_never_fails_a_heartbeat(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);
        $token = $this->authenticate($deviceId, $key);

        // Absent, then malformed. Both are normal readings, not faults.
        $absent = $this->api->heartbeat(
            $this->heartbeatBody($deviceId, carrierName: null, carrierNumeric: null),
            $this->headers(token: $token),
        );
        self::assertSame(200, $absent->status);
        self::assertNull($this->app->gateway->findDevice($deviceId)->lastCarrierName);

        $malformed = $this->api->heartbeat(
            $this->heartbeatBody($deviceId, carrierName: str_repeat('x', 80), carrierNumeric: '51x03'),
            $this->headers(token: $token),
        );
        self::assertSame(200, $malformed->status);
        self::assertNull(
            $this->app->gateway->findDevice($deviceId)->lastCarrierNumeric,
            'a malformed value is dropped, not stored',
        );
    }

    #[Test]
    public function an_unauthenticated_heartbeat_is_refused(): void
    {
        $deviceId = $this->enrolNewDevice();

        $noToken = $this->api->heartbeat($this->heartbeatBody($deviceId), $this->headers());
        self::assertSame(401, $noToken->status);
        self::assertSame('INVALID_TOKEN', $noToken->errorCode());

        $badToken = $this->api->heartbeat($this->heartbeatBody($deviceId), $this->headers(token: 'not-a-token'));
        self::assertSame(401, $badToken->status);
    }

    #[Test]
    public function an_expired_token_is_refused(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);
        $token = $this->authenticate($deviceId, $key);

        self::assertSame(200, $this->api->heartbeat($this->heartbeatBody($deviceId), $this->headers(token: $token))->status);

        $this->advanceSeconds($this->config->tokenTtlSeconds + 1);

        $result = $this->api->heartbeat($this->heartbeatBody($deviceId), $this->headers(token: $token));
        self::assertSame(401, $result->status);
        self::assertSame('INVALID_TOKEN', $result->errorCode());
    }

    #[Test]
    public function a_token_cannot_be_used_to_report_as_another_device(): void
    {
        $keyA = new TestDeviceKey();
        $deviceA = $this->enrolNewDevice($keyA);
        $token = $this->authenticate($deviceA, $keyA);
        $deviceB = $this->enrolNewDevice();

        $result = $this->api->heartbeat($this->heartbeatBody($deviceB), $this->headers(token: $token));

        self::assertSame(403, $result->status);
    }

    #[Test]
    public function a_heartbeat_missing_required_sections_is_refused(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);
        $token = $this->authenticate($deviceId, $key);

        foreach (['state', 'permissions', 'queue', 'device_id', 'app_version'] as $section) {
            $result = $this->api->heartbeat(
                $this->heartbeatBody($deviceId, omit: $section),
                $this->headers(token: $token),
            );

            self::assertSame(400, $result->status, "a heartbeat without $section should be rejected");
            self::assertSame('INVALID_REQUEST', $result->errorCode());
        }
    }

    #[Test]
    public function a_heartbeat_updates_the_reported_versions(): void
    {
        $key = new TestDeviceKey();
        $deviceId = $this->enrolNewDevice($key);
        $token = $this->authenticate($deviceId, $key);

        $body = $this->heartbeatBody($deviceId);
        $body['app_version'] = '0.2.0';
        $body['android_version'] = '14';
        $this->api->heartbeat($body, $this->headers(token: $token));

        $stored = $this->app->gateway->findDevice($deviceId);
        self::assertSame('0.2.0', $stored->appVersion);
        self::assertSame('14', $stored->androidVersion);
    }

    // ---- shared ----------------------------------------------------------

    #[Test]
    public function a_malformed_body_is_refused_rather_than_assumed_empty(): void
    {
        self::assertSame(400, $this->api->enrol(null, $this->headers())->status);
        self::assertSame(400, $this->api->challenge(null, $this->headers())->status);
        self::assertSame(400, $this->api->token(null, $this->headers())->status);
        self::assertSame(401, $this->api->heartbeat(null, $this->headers())->status);
    }

    #[Test]
    public function the_error_envelope_matches_the_contract(): void
    {
        $result = $this->api->challenge(['device_id' => 'dev_nope'], $this->headers());
        $error = $result->body['error'];

        self::assertSame(['code', 'message', 'retryable', 'correlation_id'], array_keys($error));
        self::assertSame('NOT_FOUND', $error['code']);
        self::assertFalse($error['retryable']);
        self::assertIsString($error['message']);
    }

    #[Test]
    public function the_correlation_id_is_echoed_only_when_the_caller_sent_one(): void
    {
        $withId = $this->api->challenge(['device_id' => 'dev_nope'], $this->headers());
        self::assertArrayHasKey('correlation_id', $withId->body['error']);

        $without = $this->api->challenge(['device_id' => 'dev_nope'], new RequestHeaders());
        self::assertArrayNotHasKey('correlation_id', $without->body['error']);
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function retrySemantics(): array
    {
        return [
            'INVALID_REQUEST' => ['INVALID_REQUEST', false],
            'INVALID_TOKEN' => ['INVALID_TOKEN', true],
            'DEVICE_REVOKED' => ['DEVICE_REVOKED', false],
            'NOT_FOUND' => ['NOT_FOUND', false],
            'IDEMPOTENCY_CONFLICT' => ['IDEMPOTENCY_CONFLICT', false],
            'PAYLOAD_TOO_LARGE' => ['PAYLOAD_TOO_LARGE', false],
            'RATE_LIMITED' => ['RATE_LIMITED', true],
            'SERVER_ERROR' => ['SERVER_ERROR', true],
        ];
    }

    #[Test]
    #[DataProvider('retrySemantics')]
    public function retry_semantics_match_the_device_enum(string $code, bool $retryable): void
    {
        // Enums.kt is the authority: the device reads `retryable` to decide
        // whether to back off or give up, and a mismatch here would make a
        // gateway either spin or stop for the wrong reason.
        self::assertSame(
            $retryable,
            \Rts\Domain\Gateway\ApiErrorCode::from($code)->isRetryable(),
        );
    }

    #[Test]
    public function every_device_status_the_contract_names_exists(): void
    {
        $expected = [
            'PENDING_ENROLMENT', 'REGISTERED', 'ACTIVE', 'DEGRADED',
            'UNHEALTHY', 'OFFLINE', 'SUSPENDED', 'REVOKED',
        ];

        $actual = array_map(static fn (DeviceStatus $s): string => $s->value, DeviceStatus::cases());

        self::assertSame($expected, $actual, 'these names are the wire contract');
    }

    #[Test]
    public function only_active_may_send(): void
    {
        foreach (DeviceStatus::cases() as $status) {
            self::assertSame($status === DeviceStatus::ACTIVE, $status->maySend(), $status->value);
        }
    }
}
