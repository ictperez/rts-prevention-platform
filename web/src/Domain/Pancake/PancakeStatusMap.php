<?php

declare(strict_types=1);

namespace Rts\Domain\Pancake;

use Rts\Domain\Order\LifecycleState;

/**
 * Pancake POS order `status` codes → the platform lifecycle (CLAUDE.md §5).
 *
 * Source: the status list in the Pancake POS Open API docs
 * (`pos.pancake.vn/developers/api/en/order`, read 2026-12-14). The mapping
 * itself is a **proposal awaiting the owner's approval**
 * (`docs/PANCAKE_POS_API_NOTES.md`). It is a table, not a `switch` buried in
 * logic, so changing one line changes one mapping.
 *
 * Anything not in the table, and the codes whose meaning for RTS is undecided,
 * map to UNKNOWN. The lifecycle engine refuses UNKNOWN and records the event
 * for review (§5.4 rule 4), so an unexpected code leaves the order where it was
 * instead of moving it somewhere that only looks right.
 */
final class PancakeStatusMap
{
    /** @var array<int,LifecycleState> */
    private const MAP = [
        0 => LifecycleState::ORDER_CREATED,      // New
        17 => LifecycleState::ORDER_CREATED,     // Waiting for confirmation
        1 => LifecycleState::ORDER_CONFIRMED,    // Confirmed
        11 => LifecycleState::ORDER_PROCESSING,  // Restocking
        12 => LifecycleState::ORDER_PROCESSING,  // Wait for printing
        13 => LifecycleState::ORDER_PROCESSING,  // Printed
        20 => LifecycleState::ORDER_PROCESSING,  // Purchased
        8 => LifecycleState::ORDER_PACKED,       // Packaging
        9 => LifecycleState::ORDER_PACKED,       // Waiting for pick up
        2 => LifecycleState::COURIER_HANDOVER,   // Shipped
        3 => LifecycleState::DELIVERED,          // Received
        16 => LifecycleState::DELIVERED,         // Collected money
        4 => LifecycleState::RTS,                // Returning
        5 => LifecycleState::RTS,                // Returned
        6 => LifecycleState::ORDER_CANCELLED,    // Canceled - D7, owner 2026-12-14
        // 15 Partial return, 7 Deleted recently: owner decisions still open.
        // UNKNOWN until decided.
    ];

    /** @var array<int,string> as the docs name them, for operators */
    public const NAMES = [
        0 => 'New', 17 => 'Waiting for confirmation', 11 => 'Restocking', 12 => 'Wait for printing',
        13 => 'Printed', 20 => 'Purchased', 1 => 'Confirmed', 8 => 'Packaging', 9 => 'Waiting for pick up',
        2 => 'Shipped', 3 => 'Received', 16 => 'Collected money', 4 => 'Returning', 15 => 'Partial return',
        5 => 'Returned', 6 => 'Canceled', 7 => 'Deleted recently',
    ];

    public static function toLifecycle(int $status): LifecycleState
    {
        return self::MAP[$status] ?? LifecycleState::UNKNOWN;
    }

    public static function name(int $status): string
    {
        return self::NAMES[$status] ?? 'unrecognised status ' . $status;
    }

    /**
     * Whether an order first seen in this status should get the awareness SMS.
     *
     * Only while it has not left the warehouse. A text saying "your order is
     * confirmed, please prepare the payment" about a parcel already delivered,
     * returned or cancelled is confusing at best, and an order in an unmapped
     * status is exactly the one not to message automatically.
     */
    public static function warrantsAwareness(int $status): bool
    {
        $state = self::toLifecycle($status);

        return $state !== LifecycleState::UNKNOWN
            && $state->ordinal() <= LifecycleState::ORDER_PACKED->ordinal();
    }
}
