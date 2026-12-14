<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * Where one message sits between the send pipeline and the handset.
 *
 * **The smallest state model that survives a crash**, which is the only
 * property this enum is really for. A message must not be lost because Android
 * died, the network dropped, a lease lapsed or an acknowledgement went missing
 * - so a lease is a *timestamp*, not a hand-off, and a lapsed lease makes the
 * row leasable again with no write and no cleanup job. Nothing has to run for
 * recovery to happen.
 *
 * There is no RETRYING state and no attempt counter here: `expires_at` already
 * bounds how long a message may keep being offered, and a second bound would
 * only give the two a chance to disagree. The full retry engine (backoff,
 * jitter, circuit breaker) is later work and is deliberately absent.
 */
enum QueueState: string
{
    /** Waiting for a device to lease it. */
    case QUEUED = 'QUEUED';

    /** Handed to a device; leasable again once `lease_expires_at` passes. */
    case LEASED = 'LEASED';

    /**
     * The device confirmed it holds the message.
     *
     * Terminal for *delivery to the device* and not offered again: the device's
     * own dedup ledger now owns exactly-once, which is the contract's design
     * (§6.1, §11.4). What happens on the handset afterwards arrives as a status
     * report, not as another lease.
     */
    case ACKED = 'ACKED';

    /** A terminal status report arrived. Nothing further is expected. */
    case DONE = 'DONE';

    /** Past `expires_at` before it could be sent. Never sent late. */
    case EXPIRED = 'EXPIRED';

    /** The device refused it as malformed. Not retried; it would fail again. */
    case ABANDONED = 'ABANDONED';

    /**
     * Stopped by the platform before any device leased it: the customer opted
     * out, or the order was cancelled. Never offered to a device.
     */
    case CANCELLED = 'CANCELLED';

    public static function parse(?string $value): ?self
    {
        return self::tryFrom((string) $value);
    }

    /** Whether a lease may still hand this row to a device. */
    public function isLeasable(): bool
    {
        return $this === self::QUEUED || $this === self::LEASED;
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::DONE, self::EXPIRED, self::ABANDONED, self::CANCELLED => true,
            default => false,
        };
    }
}
