<?php

declare(strict_types=1);

namespace Rts\Application\Gateway;

use Rts\Application\Clock;
use Rts\Domain\Gateway\ApiErrorCode;
use Rts\Domain\Gateway\ApiResult;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\RequestHeaders;
use Rts\Domain\Repository\GatewayRepository;

/**
 * The bearer-token check every authenticated gateway endpoint runs (contract §2).
 *
 * Five checks, in this order, and all of them fail closed:
 *
 *  1. a bearer token is present;
 *  2. it is a token this server issued;
 *  3. it has not expired;
 *  4. the device it was issued to still exists;
 *  5. the `device_id` in the body - where the endpoint has one - is that same
 *     device. A token authenticates one device; reporting as another is either
 *     a bug or an attempt, and both deserve refusal rather than a merge.
 *
 * ### Suspended is not revoked, and traffic is not heartbeat
 *
 * `REVOKED` is refused everywhere: the device is finished.
 *
 * `SUSPENDED` is refused for **traffic** but not for the heartbeat, and the
 * difference matters. Contract §3 says a suspended device stops all operation
 * and continues heartbeats only - so it must still be able to authenticate and
 * *hear* that it is suspended. A device cut off from every endpoint would retry
 * forever with no way to learn why it was being refused.
 */
final class DeviceAuthenticator
{
    public function __construct(
        private readonly GatewayRepository $gateway,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param string|null $bodyDeviceId the `device_id` the request claims, when
     *        the endpoint carries one. Null skips check 5 - it does not pass it.
     * @param bool $refuseSuspended true for traffic endpoints, false for the
     *        heartbeat
     */
    public function authenticate(
        RequestHeaders $headers,
        ?string $bodyDeviceId,
        bool $refuseSuspended,
    ): DeviceAuthentication {
        $now = $this->clock->now();

        if ($headers->bearerToken === null) {
            return $this->refuse(401, ApiErrorCode::INVALID_TOKEN, 'missing bearer token', $headers);
        }

        $token = $this->gateway->findToken($headers->bearerToken);
        if ($token === null) {
            return $this->refuse(401, ApiErrorCode::INVALID_TOKEN, 'unknown token', $headers);
        }
        if ($token->isExpired($now)) {
            return $this->refuse(401, ApiErrorCode::INVALID_TOKEN, 'token expired', $headers);
        }

        $device = $this->gateway->findDevice($token->deviceId);
        if ($device === null) {
            return $this->refuse(404, ApiErrorCode::NOT_FOUND, 'unknown device', $headers);
        }

        if ($device->deviceStatus === DeviceStatus::REVOKED) {
            return $this->refuse(403, ApiErrorCode::DEVICE_REVOKED, 'device revoked', $headers);
        }
        if ($refuseSuspended && $device->deviceStatus === DeviceStatus::SUSPENDED) {
            return $this->refuse(403, ApiErrorCode::DEVICE_SUSPENDED, 'device suspended', $headers);
        }

        if ($bodyDeviceId !== null && $bodyDeviceId !== $token->deviceId) {
            return $this->refuse(
                403,
                ApiErrorCode::INVALID_REQUEST,
                'device_id does not match the token',
                $headers,
            );
        }

        // The X-Device-Id header is advisory - the token is the credential -
        // but a header that disagrees with it is a client bug worth refusing
        // rather than ignoring.
        if ($headers->deviceId !== null && $headers->deviceId !== $token->deviceId) {
            return $this->refuse(
                403,
                ApiErrorCode::INVALID_REQUEST,
                'X-Device-Id does not match the token',
                $headers,
            );
        }

        return DeviceAuthentication::of($device);
    }

    private function refuse(
        int $status,
        ApiErrorCode $code,
        string $message,
        RequestHeaders $headers,
    ): DeviceAuthentication {
        return DeviceAuthentication::refused(ApiResult::error($status, $code, $message, $headers));
    }
}
