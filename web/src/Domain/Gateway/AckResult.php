<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * What the device did with a leased message (contract §6.2, `Enums.kt`).
 *
 * **`DUPLICATE_IGNORED` is a success, not an error.** It is the device saying
 * "this id is already in my dedup ledger, I did not send it a second time" -
 * the single mechanism that stops a customer being messaged twice after a lost
 * acknowledgement. Treating it as a failure would make the platform redeliver
 * exactly the message the device just refused to duplicate.
 *
 * Every member here exists on the device. Nothing is added: a result the
 * gateway cannot produce would be a status no code path can ever set.
 */
enum AckResult: string
{
    case ACCEPTED = 'ACCEPTED';
    case DUPLICATE_IGNORED = 'DUPLICATE_IGNORED';
    case REJECTED_EXPIRED = 'REJECTED_EXPIRED';
    /** Local queue at capacity. Backpressure - the message returns to the queue. */
    case REJECTED_QUEUE_FULL = 'REJECTED_QUEUE_FULL';
    case REJECTED_INVALID = 'REJECTED_INVALID';

    public static function parse(?string $value): ?self
    {
        return self::tryFrom((string) $value);
    }

    /** Whether the device now holds the message and will not be sent it again. */
    public function deviceHoldsIt(): bool
    {
        return $this === self::ACCEPTED || $this === self::DUPLICATE_IGNORED;
    }

    /**
     * The queue state this acknowledgement produces.
     *
     * `REJECTED_QUEUE_FULL` returns the row to {@see QueueState::QUEUED}: it is
     * backpressure, not a verdict on the message, and dropping it would lose a
     * message for the sole reason that the device was momentarily busy.
     */
    public function resultingState(): QueueState
    {
        return match ($this) {
            self::ACCEPTED, self::DUPLICATE_IGNORED => QueueState::ACKED,
            self::REJECTED_EXPIRED => QueueState::EXPIRED,
            self::REJECTED_QUEUE_FULL => QueueState::QUEUED,
            self::REJECTED_INVALID => QueueState::ABANDONED,
        };
    }
}
