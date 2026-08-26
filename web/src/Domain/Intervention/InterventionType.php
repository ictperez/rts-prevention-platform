<?php

declare(strict_types=1);

namespace Rts\Domain\Intervention;

/**
 * The eight intervention types (CLAUDE.md §11.2).
 *
 * An intervention is the platform's actual product: a specific, tracked action
 * on a specific at-risk order. Everything else - the scoring, the messaging,
 * the classification - exists to decide which orders belong here.
 */
enum InterventionType: string
{
    case VERIFY_CONTACT = 'VERIFY_CONTACT';
    case COMPLETE_ADDRESS = 'COMPLETE_ADDRESS';
    case CONFIRM_INTENT = 'CONFIRM_INTENT';
    case RESCHEDULE_DELIVERY = 'RESCHEDULE_DELIVERY';
    case HOLD_DISPATCH = 'HOLD_DISPATCH';
    case RECOVER_FAILED_DELIVERY = 'RECOVER_FAILED_DELIVERY';
    case LAST_CHANCE_CONTACT = 'LAST_CHANCE_CONTACT';
    case CANCEL_ORDER = 'CANCEL_ORDER';

    /**
     * True for the two that mutate Pancake (§11.2).
     *
     * Both are gated, human-approved and fully audited. A cancelled order that
     * was never shipped is a **success**, not a loss - it avoids double freight
     * on a parcel that was never going to be accepted - but it is still a write
     * to the order book, and nothing automated may make it.
     */
    public function mutatesOrderBook(): bool
    {
        return $this === self::HOLD_DISPATCH || $this === self::CANCEL_ORDER;
    }

    public function describe(): string
    {
        return match ($this) {
            self::VERIFY_CONTACT => 'Confirm the phone number is reachable',
            self::COMPLETE_ADDRESS => 'Obtain the missing address components',
            self::CONFIRM_INTENT => 'Confirm the customer still wants the order',
            self::RESCHEDULE_DELIVERY => 'Coordinate a workable delivery time',
            self::HOLD_DISPATCH => 'Stop the order before handover',
            self::RECOVER_FAILED_DELIVERY => 'Re-engage after a failed attempt',
            self::LAST_CHANCE_CONTACT => 'Final contact before the return',
            self::CANCEL_ORDER => 'Cancel cleanly rather than ship a certain return',
        };
    }
}
