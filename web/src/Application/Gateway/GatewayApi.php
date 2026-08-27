<?php

declare(strict_types=1);

namespace Rts\Application\Gateway;

use Rts\Application\Clock;
use Rts\Domain\Gateway\AccessToken;
use Rts\Domain\Gateway\ApiErrorCode;
use Rts\Domain\Gateway\ApiResult;
use Rts\Domain\Gateway\AuthNonce;
use Rts\Domain\Gateway\DeviceCrypto;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\EnrolmentCode;
use Rts\Domain\Gateway\GatewayConfig;
use Rts\Domain\Gateway\GatewayDevice;
use Rts\Domain\Gateway\Iso8601;
use Rts\Domain\Gateway\RequestHeaders;
use Rts\Domain\Repository\GatewayRepository;

/**
 * The four gateway endpoints (SMS_GATEWAY_API_CONTRACT.md §4).
 *
 * This is a port of `cloud/.../domain/Api.kt`, and the port is deliberate: that
 * class is the executable specification, and the Android client in this
 * repository is the code that must interoperate. **Where the contract document
 * and the device could drift, the device wins** - every field name here was
 * read out of `JsonCodec.kt` and `CloudClient.kt`, not out of prose.
 *
 * Deliberately transport-free. It takes a decoded body and headers and returns
 * a status and a body, so the same logic is exercised whether it is called
 * directly from a test or over a socket - which is how the Kotlin bootstrap's
 * behavioural guarantees are reproduced here without a web server.
 *
 * ### One architectural note
 *
 * This lives inside the RTS web application rather than in a separate service.
 * The application *is* the backend the gateway talks to: a second product with
 * its own store would mean two places that disagree about whether a device is
 * suspended.
 */
final class GatewayApi
{
    public const PATH_ENROL = '/v1/devices/enrol';
    public const PATH_CHALLENGE = '/v1/gateway/auth/challenge';
    public const PATH_TOKEN = '/v1/gateway/auth/token';
    public const PATH_HEARTBEAT = '/v1/gateway/heartbeat';

    public function __construct(
        private readonly GatewayRepository $gateway,
        private readonly Clock $clock,
        private readonly GatewayConfig $config = new GatewayConfig(),
    ) {
    }

    // ---- POST /v1/devices/enrol ------------------------------------------

    /** @param array<string,mixed>|null $body */
    public function enrol(?array $body, RequestHeaders $headers): ApiResult
    {
        $now = $this->clock->now();

        if ($body === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'malformed JSON body', $headers);
        }

        $code = $this->bounded($body, 'enrolment_code', 1, 64);
        if ($code === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'enrolment_code missing or malformed', $headers);
        }

        $publicKey = $this->bounded($body, 'device_public_key', 1, 1000);
        if ($publicKey === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'device_public_key missing or malformed', $headers);
        }

        $fingerprint = $this->bounded($body, 'device_fingerprint', 1, 200);
        if ($fingerprint === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'device_fingerprint missing or malformed', $headers);
        }

        $androidVersion = $this->bounded($body, 'android_version', 1, 40);
        if ($androidVersion === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'android_version missing or malformed', $headers);
        }

        $appVersion = $this->bounded($body, 'app_version', 1, 40);
        if ($appVersion === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'app_version missing or malformed', $headers);
        }

        $simIdentity = $this->text($body, 'sim_identity') ?? '';
        if (strlen($simIdentity) > 200) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'sim_identity too long', $headers);
        }

        // A key that is not a P-256 SPKI can never authenticate, so enrolment
        // with one is refused now rather than becoming an unexplainable auth
        // failure later.
        if (DeviceCrypto::parseP256PublicKey($publicKey) === null) {
            return $this->error(
                400,
                ApiErrorCode::INVALID_REQUEST,
                'device_public_key is not a P-256 SPKI key',
                $headers,
            );
        }

        $reportedMsisdn = $this->text($body, 'reported_msisdn');

        $device = $this->gateway->redeemCode(
            DeviceCrypto::sha256Hex($code),
            $now,
            fn (EnrolmentCode $record): GatewayDevice => new GatewayDevice(
                deviceId: 'dev_' . DeviceCrypto::randomToken(9),
                businessId: $record->businessId,
                label: $record->label,
                publicKeySpki: $publicKey,
                // REGISTERED, never ACTIVE. An operator activates a device;
                // enrolling one must not be the same act as trusting it.
                deviceStatus: DeviceStatus::REGISTERED,
                deviceFingerprint: $fingerprint,
                androidVersion: $androidVersion,
                appVersion: $appVersion,
                simIdentityHash: $simIdentity,
                registeredMsisdn: $record->registeredMsisdn,
                createdAtMillis: $now,
                reportedMsisdn: $reportedMsisdn,
                configVersion: $this->config->configVersion,
            ),
        );

        if ($device === null) {
            return $this->error(
                403,
                ApiErrorCode::INVALID_REQUEST,
                // One message for unknown, used and expired alike: telling them
                // apart tells someone guessing codes which guesses were close.
                'enrolment code is not valid',
                $headers,
            );
        }

        return ApiResult::ok([
            'device_id' => $device->deviceId,
            'device_status' => $device->deviceStatus->value,
            'business_id' => $device->businessId,
            'sender_msisdn' => $device->registeredMsisdn,
            'config' => $this->config->toWire(),
            // The operator runs the self-test from the checklist before the
            // device carries anything.
            'requires_self_test' => true,
        ]);
    }

    // ---- POST /v1/gateway/auth/challenge ---------------------------------

    /** @param array<string,mixed>|null $body */
    public function challenge(?array $body, RequestHeaders $headers): ApiResult
    {
        $now = $this->clock->now();

        $deviceId = $body === null ? null : $this->bounded($body, 'device_id', 1, 64);
        if ($deviceId === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'device_id missing or malformed', $headers);
        }

        $device = $this->gateway->findDevice($deviceId);
        if ($device === null) {
            return $this->error(404, ApiErrorCode::NOT_FOUND, 'unknown device', $headers);
        }
        if ($device->isRefused()) {
            return $this->error(403, ApiErrorCode::DEVICE_REVOKED, 'device revoked', $headers);
        }

        $nonce = DeviceCrypto::randomToken();
        $expiresAt = $now + ($this->config->nonceTtlSeconds * 1000);
        $this->gateway->saveNonce(new AuthNonce($nonce, $deviceId, $now, $expiresAt));

        return ApiResult::ok([
            'nonce' => $nonce,
            // ISO-8601 with offset. The device parses this with
            // OffsetDateTime.parse; epoch millis would silently become 0.
            'expires_at' => Iso8601::format($expiresAt),
            'algorithm' => 'EC',
        ]);
    }

    // ---- POST /v1/gateway/auth/token -------------------------------------

    /** @param array<string,mixed>|null $body */
    public function token(?array $body, RequestHeaders $headers): ApiResult
    {
        $now = $this->clock->now();

        $deviceId = $body === null ? null : $this->bounded($body, 'device_id', 1, 64);
        if ($deviceId === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'device_id missing or malformed', $headers);
        }

        $nonce = $this->bounded($body, 'nonce', 1, 128);
        if ($nonce === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'nonce missing or malformed', $headers);
        }

        $signature = $this->bounded($body, 'signature', 1, 512);
        if ($signature === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'signature missing or malformed', $headers);
        }

        $device = $this->gateway->findDevice($deviceId);
        if ($device === null) {
            return $this->error(404, ApiErrorCode::NOT_FOUND, 'unknown device', $headers);
        }
        if ($device->isRefused()) {
            return $this->error(403, ApiErrorCode::DEVICE_REVOKED, 'device revoked', $headers);
        }

        // Consumed **before** verification, and consumed exactly once: a nonce
        // that fails verification is spent regardless, so a wrong signature
        // cannot be retried against the same challenge.
        if ($this->gateway->consumeNonce($nonce, $deviceId, $now) === null) {
            return $this->error(401, ApiErrorCode::INVALID_TOKEN, 'challenge is not valid', $headers);
        }

        if (!DeviceCrypto::verifySignature($device->publicKeySpki, $nonce, $signature)) {
            return $this->error(401, ApiErrorCode::INVALID_TOKEN, 'signature verification failed', $headers);
        }

        $accessToken = DeviceCrypto::randomToken();
        $expiresAt = $now + ($this->config->tokenTtlSeconds * 1000);
        $this->gateway->saveToken(new AccessToken($accessToken, $deviceId, $now, $expiresAt));

        return ApiResult::ok([
            'access_token' => $accessToken,
            'expires_in' => $this->config->tokenTtlSeconds,
            'device_status' => $device->deviceStatus->value,
        ]);
    }

    // ---- POST /v1/gateway/heartbeat --------------------------------------

    /** @param array<string,mixed>|null $body */
    public function heartbeat(?array $body, RequestHeaders $headers): ApiResult
    {
        $now = $this->clock->now();

        if ($headers->bearerToken === null) {
            return $this->error(401, ApiErrorCode::INVALID_TOKEN, 'missing bearer token', $headers);
        }

        $token = $this->gateway->findToken($headers->bearerToken);
        if ($token === null) {
            return $this->error(401, ApiErrorCode::INVALID_TOKEN, 'unknown token', $headers);
        }
        if ($token->isExpired($now)) {
            return $this->error(401, ApiErrorCode::INVALID_TOKEN, 'token expired', $headers);
        }

        $device = $this->gateway->findDevice($token->deviceId);
        if ($device === null) {
            return $this->error(404, ApiErrorCode::NOT_FOUND, 'unknown device', $headers);
        }
        if ($device->isRefused()) {
            return $this->error(403, ApiErrorCode::DEVICE_REVOKED, 'device revoked', $headers);
        }

        $reportedDeviceId = $body === null ? null : $this->bounded($body, 'device_id', 1, 64);
        if ($reportedDeviceId === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'device_id missing or malformed', $headers);
        }

        // A token authenticates one device. Reporting as another is either a
        // bug or an attempt, and both deserve refusal rather than a merge.
        if ($reportedDeviceId !== $token->deviceId) {
            return $this->error(403, ApiErrorCode::INVALID_REQUEST, 'device_id does not match the token', $headers);
        }

        $state = $body['state'] ?? null;
        if (!is_array($state)) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'state missing', $headers);
        }
        if (!is_array($body['permissions'] ?? null)) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'permissions missing', $headers);
        }
        if (!is_array($body['queue'] ?? null)) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'queue missing', $headers);
        }
        if ($this->bounded($body, 'app_version', 1, 40) === null) {
            return $this->error(400, ApiErrorCode::INVALID_REQUEST, 'app_version missing or malformed', $headers);
        }

        // Carrier attribution (contract §7.1). Diagnostic only - recorded, and
        // read by nothing that makes a decision. Absent or malformed is normal
        // and never a failure.
        $carrierName = $this->text($state, 'sim_operator_name');
        $carrierName = $carrierName !== null && strlen($carrierName) >= 1 && strlen($carrierName) <= 40
            ? $carrierName
            : null;

        $carrierNumeric = $this->text($state, 'sim_operator_numeric');
        $carrierNumeric = $carrierNumeric !== null
            && preg_match('/^\d{5,6}$/', $carrierNumeric) === 1
                ? $carrierNumeric
                : null;

        $device->lastHeartbeatAtMillis = $now;
        $device->lastCarrierName = $carrierName;
        $device->lastCarrierNumeric = $carrierNumeric;
        $device->appVersion = $this->text($body, 'app_version') ?? $device->appVersion;
        $device->androidVersion = $this->text($body, 'android_version') ?? $device->androidVersion;
        $this->gateway->saveDevice($device);

        return ApiResult::ok([
            'acknowledged' => true,
            'device_status' => $device->deviceStatus->value,
            'server_time' => Iso8601::format($now),
            'config_version' => $this->config->configVersion,
            'config' => $this->config->toWire(),
            // No commands yet. The array is present because the device reads
            // it, and empty because nothing here may steer a device that is not
            // carrying traffic - and because inventing a command the enum does
            // not define would be parsed as UNKNOWN_VALUE and ignored anyway.
            'commands' => [],
        ]);
    }

    // ---- helpers ---------------------------------------------------------

    private function error(
        int $status,
        ApiErrorCode $code,
        string $message,
        RequestHeaders $headers,
    ): ApiResult {
        return ApiResult::error($status, $code, $message, $headers);
    }

    /** @param array<string,mixed> $body */
    private function text(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        // Strings only. A JSON number or boolean where a string belongs is a
        // malformed request, not something to coerce - the Kotlin's
        // `isString` check does the same.
        return is_string($value) ? $value : null;
    }

    /**
     * A string field that is present, a string, and within bounds.
     *
     * @param array<string,mixed> $body
     */
    private function bounded(array $body, string $key, int $min, int $max): ?string
    {
        $value = $this->text($body, $key);
        if ($value === null) {
            return null;
        }

        $length = strlen($value);

        return $length >= $min && $length <= $max ? $value : null;
    }
}
