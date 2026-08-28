<?php

declare(strict_types=1);

namespace Rts\Application\Gateway;

use Rts\Domain\Gateway\GatewayDevice;

/**
 * Chooses which device carries a message (CLAUDE.md §12.3).
 *
 * The interface exists from the start even though the MVP has one SIM, because
 * §12.3 is explicit that routing must be designed for rather than retrofitted:
 * a single-channel MVP that hard-codes "the device" needs rewriting the day a
 * second brand arrives.
 *
 * ### What a router may select on, and what it may not
 *
 * Permitted inputs: brand (`business_id`), purpose, health, and headroom.
 *
 * **There is no input representing carrier block or throttle state, and there
 * must never be one** (§12.4). That is not a policy note - it is why this
 * interface takes a business id and nothing else. If a number is throttled the
 * platform stops and an operator contacts the carrier; moving traffic to
 * another SIM to get around it is evasion, and a router that cannot see the
 * block cannot perform it.
 */
interface DeviceRouter
{
    /**
     * The device that should carry a message for this business, or null.
     *
     * Null means "no device can take this right now", which the send pipeline
     * turns into a queued message and a retry - never into a send from some
     * other brand's number.
     */
    public function select(string $businessId, int $nowMillis): ?GatewayDevice;
}
