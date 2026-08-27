<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * Device lifecycle (SMS_GATEWAY_API_CONTRACT.md §10, DATA_MODEL.md §4.16a).
 *
 * **These names are the wire contract**, and they match
 * `gateway-core/.../contract/Enums.kt` member for member. A rename here is a
 * protocol break, not a refactor: the Android client parses these strings and
 * maps anything it does not recognise to `UNKNOWN_VALUE`, which halts the
 * device.
 */
enum DeviceStatus: string
{
    case PENDING_ENROLMENT = 'PENDING_ENROLMENT';
    /** What enrolment produces. An operator activates; enrolling is not trusting. */
    case REGISTERED = 'REGISTERED';
    case ACTIVE = 'ACTIVE';
    case DEGRADED = 'DEGRADED';
    case UNHEALTHY = 'UNHEALTHY';
    case OFFLINE = 'OFFLINE';
    case SUSPENDED = 'SUSPENDED';
    case REVOKED = 'REVOKED';

    /** Only ACTIVE permits sending. Everything else stops the device. */
    public function maySend(): bool
    {
        return $this === self::ACTIVE;
    }

    /**
     * Whether the device is refused outright.
     *
     * **Only REVOKED.** A suspended device still authenticates and heartbeats,
     * because contract §5 requires it to be able to *hear* that it is
     * suspended - a device cut off entirely would keep retrying forever with no
     * way to learn why.
     */
    public function isRefused(): bool
    {
        return $this === self::REVOKED;
    }

    public static function parse(?string $value): ?self
    {
        return self::tryFrom((string) $value);
    }
}
