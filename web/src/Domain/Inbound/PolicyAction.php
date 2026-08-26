<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * The complete set of things an inbound message is allowed to cause.
 *
 * **Read the list.** Every member creates a record, routes to a person, or
 * sends a message through the ordinary gated pipeline. There is no
 * `CANCEL_ORDER`, no `UPDATE_ADDRESS`, no `HOLD_DISPATCH`, and no
 * `WRITE_TO_PANCAKE` - not because the policy declines to emit them, but
 * because **they cannot be expressed**.
 *
 * That is the difference between a rule and a guarantee. A policy that could
 * return "cancel the order" and merely chose not to would be one bug away from
 * cancelling an order because a customer texted the word CANCEL. This enum
 * cannot say it at all, so no downstream executor can act on it.
 *
 * Consequential outcomes reach Pancake only through an intervention a human
 * approves (CLAUDE.md §11.2), which is a separate, audited path.
 */
enum PolicyAction: string
{
    /** Consent withdrawn. Immediate by design (§9.4) - waiting for a human is the compliance failure. */
    case SUPPRESS_MESSAGING = 'SUPPRESS_MESSAGING';
    /** Open an intervention case. A record and a queue entry - not an action on the order. */
    case CREATE_INTERVENTION = 'CREATE_INTERVENTION';
    /** Queue work for a person. */
    case CREATE_TASK = 'CREATE_TASK';
    /** Reply with the **latest known** status, through the gated send path. */
    case REPLY_WITH_STATUS = 'REPLY_WITH_STATUS';
    /** Put it in front of a person with no automated step at all. */
    case ROUTE_TO_STAFF = 'ROUTE_TO_STAFF';
    /** Recorded, and nothing follows. */
    case NONE = 'NONE';
}
