<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

use Rts\Domain\Messaging\MessageStatus;

/**
 * A send or delivery outcome as the device reports it (contract §9.1).
 *
 * This is the **wire** vocabulary, which is not quite the platform's:
 * `RETRYING` exists here and has no counterpart in
 * {@see MessageStatus}, because it means "no terminal state yet" - the device
 * has scheduled another attempt and nothing about the message has actually
 * changed. Recording it and leaving the outbox alone is the honest handling;
 * adding a platform status nothing reads would not be.
 *
 * ### The rule this enum exists to protect
 *
 * **`DELIVERY_UNKNOWN` is never failure.** Whether SMART returns delivery
 * reports at all is unverified (register V1), so silence is the *expected*
 * case. Only `DELIVERY_FAILED` says the carrier reported non-delivery, and only
 * that feeds `INVALID_PHONE`. If absence of a report were read as failure the
 * risk model would mark the entire customer base unreachable on day one.
 */
enum ReportedStatus: string
{
    case SENT = 'SENT';
    case SEND_FAILED = 'SEND_FAILED';
    case DELIVERED = 'DELIVERED';
    case DELIVERY_FAILED = 'DELIVERY_FAILED';
    /** No report inside the window. **Normal**, terminal, and carries no blame. */
    case DELIVERY_UNKNOWN = 'DELIVERY_UNKNOWN';
    case EXPIRED = 'EXPIRED';
    /** Transient failure, another attempt scheduled. Not terminal. */
    case RETRYING = 'RETRYING';
    /**
     * The process died with a send in flight, so it may or may not have reached
     * the network. Reported so the platform can decide; **never re-sent**.
     */
    case SEND_INDETERMINATE = 'SEND_INDETERMINATE';

    public static function parse(?string $value): ?self
    {
        return self::tryFrom((string) $value);
    }

    /**
     * The platform status this reports, or null when it reports no change.
     *
     * Null for `RETRYING` only: the device is still working on it, and
     * overwriting the outbox with an in-progress marker would erase what the
     * previous attempt established.
     */
    public function toPlatformStatus(): ?MessageStatus
    {
        return match ($this) {
            self::SENT => MessageStatus::SENT,
            self::SEND_FAILED => MessageStatus::SEND_FAILED,
            self::DELIVERED => MessageStatus::DELIVERED,
            self::DELIVERY_FAILED => MessageStatus::DELIVERY_FAILED,
            self::DELIVERY_UNKNOWN => MessageStatus::DELIVERY_UNKNOWN,
            self::EXPIRED => MessageStatus::EXPIRED,
            self::SEND_INDETERMINATE => MessageStatus::SEND_INDETERMINATE,
            self::RETRYING => null,
        };
    }

    /**
     * Whether nothing further is expected for this message.
     *
     * Mirrors `MessageStatus.isTerminal` in `Enums.kt` member for member, and
     * note what is **absent**: `SEND_FAILED` is not terminal. The device
     * schedules another attempt after a failed send, so a later `SENT` for the
     * same message is a normal progression, not a late report to be discarded.
     * Marking `SEND_FAILED` terminal here would silently drop the outcome of
     * every successful retry.
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::DELIVERED, self::DELIVERY_FAILED, self::DELIVERY_UNKNOWN,
            self::EXPIRED, self::SEND_INDETERMINATE => true,
            self::SENT, self::SEND_FAILED, self::RETRYING => false,
        };
    }
}
