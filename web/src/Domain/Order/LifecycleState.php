<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * The canonical order lifecycle (CLAUDE.md §5.1).
 *
 * These names are the contract. Vendor status strings - Pancake's, J&T's - are
 * mapped onto them at the edge and never leak inward, so a courier renaming a
 * status cannot ripple into the risk model.
 *
 * Note what is NOT here: RTS_RISK, RTS_PREVENTED. Risk is an overlay, not a
 * stage (§5.3) - an order can be at risk while ORDER_CREATED or IN_TRANSIT, and
 * collapsing the two would erase where the order actually is. Risk lives in
 * RiskLevel, on its own field.
 */
enum LifecycleState: string
{
    case ORDER_CREATED = 'ORDER_CREATED';
    case ORDER_CONFIRMED = 'ORDER_CONFIRMED';
    case ORDER_REVIEW_REQUIRED = 'ORDER_REVIEW_REQUIRED';
    case ORDER_REVIEWED = 'ORDER_REVIEWED';
    case ORDER_CORRECTION_REQUESTED = 'ORDER_CORRECTION_REQUESTED';
    case ORDER_CORRECTION_APPROVED = 'ORDER_CORRECTION_APPROVED';
    case ORDER_PROCESSING = 'ORDER_PROCESSING';
    case ORDER_PACKED = 'ORDER_PACKED';
    case COURIER_HANDOVER = 'COURIER_HANDOVER';
    case IN_TRANSIT = 'IN_TRANSIT';
    case OUT_FOR_DELIVERY = 'OUT_FOR_DELIVERY';
    case DELIVERY_ATTEMPT = 'DELIVERY_ATTEMPT';
    case DELIVERY_FAILED = 'DELIVERY_FAILED';
    case DELIVERED = 'DELIVERED';
    case RTS = 'RTS';
    case RTS_PREVENTED = 'RTS_PREVENTED';

    /**
     * Cancelled in Pancake (D7, decided by the owner 2026-12-14). Terminal:
     * no further status texts, pending ones are stopped, the review link is
     * revoked. A cancelled order that never shipped is an RTS avoided, not a
     * loss (§11.2).
     */
    case ORDER_CANCELLED = 'ORDER_CANCELLED';

    /** An unmapped vendor status becomes this - never a guess (§5.4.4). */
    case UNKNOWN = 'UNKNOWN';

    /**
     * Terminal states. Nothing moves an order out of one.
     *
     * Cancellation became one when the owner decided D7 (2026-12-14): an order
     * un-cancelled in Pancake afterwards is recorded as an anomaly, not
     * reopened, so a customer told "cancelled" is never then told "shipped".
     */
    public function isTerminal(): bool
    {
        return in_array($this, [self::DELIVERED, self::RTS, self::RTS_PREVENTED, self::ORDER_CANCELLED], true);
    }

    /** How far along the fulfilment path a state sits. Used to spot regressions. */
    public function ordinal(): int
    {
        return match ($this) {
            self::ORDER_CREATED => 1,
            self::ORDER_CONFIRMED => 2,
            self::ORDER_REVIEW_REQUIRED => 3,
            self::ORDER_REVIEWED => 4,
            self::ORDER_CORRECTION_REQUESTED => 5,
            self::ORDER_CORRECTION_APPROVED => 6,
            self::ORDER_PROCESSING => 7,
            self::ORDER_PACKED => 8,
            self::COURIER_HANDOVER => 9,
            self::IN_TRANSIT => 10,
            self::OUT_FOR_DELIVERY => 11,
            self::DELIVERY_ATTEMPT => 12,
            self::DELIVERY_FAILED => 13,
            self::DELIVERED => 14,
            self::RTS => 14,
            self::RTS_PREVENTED => 14,
            // Terminal, so it sits with the other endings. That also makes it
            // count as "past holding" (isDispatched): there is nothing left to
            // hold, correct or remind about on a cancelled order.
            self::ORDER_CANCELLED => 14,
            self::UNKNOWN => 0,
        };
    }

    /** True once the parcel is with the courier and can no longer be held. */
    public function isDispatched(): bool
    {
        return $this->ordinal() >= self::COURIER_HANDOVER->ordinal() && $this !== self::UNKNOWN;
    }

    public function label(): string
    {
        return ucwords(strtolower(str_replace('_', ' ', $this->value)));
    }

    /** Unrecognised input maps to UNKNOWN and is recorded, never coerced. */
    public static function parse(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::UNKNOWN;
    }
}
