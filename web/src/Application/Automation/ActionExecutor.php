<?php

declare(strict_types=1);

namespace Rts\Application\Automation;

use Rts\Domain\Automation\Action;
use Rts\Domain\Automation\ActionResult;
use Rts\Domain\Order\Order;

/**
 * Performs an action, or describes what performing it would do.
 *
 * The interface exists so that dry-run is **structural rather than
 * conditional** (§8.7). A `dryRun` boolean threaded through a live executor
 * would put the entire safety of the mode on remembering to check it in every
 * branch; a separate implementation cannot execute anything because it has
 * nothing to execute with - no dispatcher, no repositories, no writes.
 */
interface ActionExecutor
{
    public function execute(Action $action, Order $order, int $nowMillis, string $correlationId): ActionResult;

    /** True when this executor performs real work. Recorded on every run. */
    public function performsSideEffects(): bool;
}
