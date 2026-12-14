<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

use Rts\Domain\Order\LifecycleState;

/**
 * The triggers an automation may bind to (CLAUDE.md §8.2).
 *
 * Exactly the thirteen the specification lists. §8.2 also anticipates internal
 * triggers - inbound-message-received, review-window-elapsed,
 * risk-level-changed - but marks them "to be confirmed with the owner", so they
 * are not here. Adding one would settle an open decision by writing code.
 */
enum AutomationTrigger: string
{
    case ORDER_CREATED = 'ORDER_CREATED';
    case ORDER_CONFIRMED = 'ORDER_CONFIRMED';
    case ORDER_REVIEWED = 'ORDER_REVIEWED';
    case ORDER_CORRECTION_REQUESTED = 'ORDER_CORRECTION_REQUESTED';
    case ORDER_PROCESSING = 'ORDER_PROCESSING';
    case ORDER_PACKED = 'ORDER_PACKED';
    case COURIER_HANDOVER = 'COURIER_HANDOVER';
    case IN_TRANSIT = 'IN_TRANSIT';
    case OUT_FOR_DELIVERY = 'OUT_FOR_DELIVERY';
    case DELIVERY_FAILED = 'DELIVERY_FAILED';
    case RTS_RISK = 'RTS_RISK';
    case RTS = 'RTS';
    case DELIVERED = 'DELIVERED';
    case ORDER_CANCELLED = 'ORDER_CANCELLED';

    /**
     * The trigger a lifecycle transition fires, if any.
     *
     * `RTS_RISK` is deliberately unreachable from here: it is fired when a risk
     * level crosses a threshold, not when an order moves (§5.3). Risk is an
     * overlay, not a stage.
     */
    public static function forLifecycleState(LifecycleState $state): ?self
    {
        return self::tryFrom($state->value);
    }

    public function isRiskTrigger(): bool
    {
        return $this === self::RTS_RISK;
    }
}
