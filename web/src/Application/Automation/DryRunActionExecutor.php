<?php

declare(strict_types=1);

namespace Rts\Application\Automation;

use Rts\Domain\Automation\Action;
use Rts\Domain\Automation\ActionResult;
use Rts\Domain\Order\Order;

/**
 * Reports what would happen, and can do nothing else (CLAUDE.md §8.7).
 *
 * This class holds no dispatcher, no repository and no transport. Not "does not
 * use them" - **does not have them**. There is no SMS to send, no task to
 * create and no row to write, because there is nothing here to write with.
 *
 * That is the whole point of §8.7: it is how an automation is reviewed against
 * a real order before it is enabled, and the only safe way to change automation
 * configuration on a live system. A mode that could act if a branch were wrong
 * would not be worth having.
 */
final class DryRunActionExecutor implements ActionExecutor
{
    public function execute(Action $action, Order $order, int $nowMillis, string $correlationId): ActionResult
    {
        if ($action->type === null) {
            return ActionResult::failed($action, sprintf('unknown action type "%s"', $action->rawType));
        }

        if (!$action->type->isExecutable()) {
            return ActionResult::failed(
                $action,
                sprintf('would be refused: %s', $action->type->unavailableReason()),
            );
        }

        return ActionResult::ok($action, sprintf(
            'WOULD %s on %s%s',
            $action->type->value,
            $order->orderId,
            $action->parameters === [] ? '' : ' with ' . json_encode($action->parameters),
        ));
    }

    public function performsSideEffects(): bool
    {
        return false;
    }
}
