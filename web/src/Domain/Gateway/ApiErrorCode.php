<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * Error codes and their retry semantics (contract §3).
 *
 * `retryable` travels on the wire because the device reads it to decide whether
 * to back off or give up. The values match `Enums.kt`: an unrecognised code is
 * treated as **non-retryable** by the device, so a code invented here would
 * silently stop a gateway rather than being politely ignored.
 */
enum ApiErrorCode: string
{
    case INVALID_REQUEST = 'INVALID_REQUEST';
    case INVALID_TOKEN = 'INVALID_TOKEN';
    case DEVICE_SUSPENDED = 'DEVICE_SUSPENDED';
    case DEVICE_REVOKED = 'DEVICE_REVOKED';
    case NOT_FOUND = 'NOT_FOUND';
    case IDEMPOTENCY_CONFLICT = 'IDEMPOTENCY_CONFLICT';
    case MESSAGE_EXPIRED = 'MESSAGE_EXPIRED';
    case PAYLOAD_TOO_LARGE = 'PAYLOAD_TOO_LARGE';
    case RATE_LIMITED = 'RATE_LIMITED';
    case SERVER_ERROR = 'SERVER_ERROR';

    public function isRetryable(): bool
    {
        return match ($this) {
            self::INVALID_TOKEN, self::RATE_LIMITED, self::SERVER_ERROR => true,
            default => false,
        };
    }

    /** Codes that tell the device to stop everything but heartbeats (§3). */
    public function stopsDevice(): bool
    {
        return $this === self::DEVICE_SUSPENDED || $this === self::DEVICE_REVOKED;
    }
}
