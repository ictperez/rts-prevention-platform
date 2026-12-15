<?php

declare(strict_types=1);

namespace Rts\Application\Automation;

use Rts\Application\MessagingService;
use Rts\Application\ReviewTokenService;
use Rts\Domain\Automation\Action;
use Rts\Domain\Automation\ActionResult;
use Rts\Domain\Automation\ActionType;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\OrderEvent;
use Rts\Domain\Repository\OrderRepository;
use Rts\Domain\Repository\TaskRepository;
use Rts\Domain\Task\Task;
use Rts\Domain\Template\TemplateCategory;

/**
 * Performs actions for real.
 *
 * **`SEND_SMS` goes through `MessagingService` and therefore through
 * `SmsDispatcher`.** There is no path from an automation to a transport: the
 * gates, and later suppression and consent, are checked exactly where they were
 * before this engine existed. An automation configures *what* and *when*; it
 * has never been able to decide *whether*, and this class is where that
 * separation would be easiest to break, so it is stated here.
 */
final class LiveActionExecutor implements ActionExecutor
{
    public function __construct(
        private readonly MessagingService $messaging,
        private readonly TaskRepository $tasks,
        private readonly OrderRepository $orders,
        private readonly ?ReviewTokenService $reviewTokens = null,
    ) {
    }

    public function execute(Action $action, Order $order, int $nowMillis, string $correlationId): ActionResult
    {
        if ($action->type === null) {
            // Unknown action types are refused and recorded, never guessed at
            // (§5.4.4's rule, applied here).
            return ActionResult::failed($action, sprintf('unknown action type "%s"', $action->rawType));
        }

        if (!$action->type->isExecutable()) {
            return ActionResult::failed(
                $action,
                sprintf('%s is not available: %s', $action->type->value, $action->type->unavailableReason()),
            );
        }

        return match ($action->type) {
            ActionType::SEND_SMS => $this->sendSms($action, $order, $nowMillis),
            ActionType::CREATE_TASK => $this->createTask($action, $order, $nowMillis, $correlationId),
            ActionType::LOG_EVENT => $this->logEvent($action, $order, $nowMillis, $correlationId),
            ActionType::CREATE_REVIEW_LINK => $this->createReviewLink($action, $order, $nowMillis, $correlationId),
            default => ActionResult::failed($action, 'unreachable'),
        };
    }

    public function performsSideEffects(): bool
    {
        return true;
    }

    private function sendSms(Action $action, Order $order, int $nowMillis): ActionResult
    {
        $templateId = (string) $action->parameter('template_id', '');
        if ($templateId !== '') {
            $result = $this->messaging->sendTemplateById($order, $templateId, $nowMillis);
            if (!$result->rendered) {
                return ActionResult::failed($action, $result->reason);
            }

            return ActionResult::ok($action, sprintf(
                '%s: %s (%d segment%s)',
                $templateId,
                $result->send?->outcome->value ?? 'NOT_DISPATCHED',
                $result->segments,
                $result->segments === 1 ? '' : 's',
            ));
        }

        $category = TemplateCategory::tryFrom((string) $action->parameter('template_category', ''));
        if ($category === null) {
            return ActionResult::failed(
                $action,
                sprintf('unknown template_category "%s"', (string) $action->parameter('template_category', '')),
            );
        }

        $result = $this->messaging->sendTemplated($order, $category, $nowMillis);

        if (!$result->rendered) {
            return ActionResult::failed($action, $result->reason);
        }

        return ActionResult::ok($action, sprintf(
            '%s: %s (%d segment%s)',
            $category->value,
            $result->send?->outcome->value ?? 'NOT_DISPATCHED',
            $result->segments,
            $result->segments === 1 ? '' : 's',
        ));
    }

    private function createTask(Action $action, Order $order, int $nowMillis, string $correlationId): ActionResult
    {
        $summary = trim((string) $action->parameter('summary', ''));
        if ($summary === '') {
            return ActionResult::failed($action, 'CREATE_TASK requires a summary');
        }

        $task = new Task(
            taskId: 'task_' . bin2hex(random_bytes(8)),
            orderId: $order->orderId,
            summary: $summary,
            detail: (string) $action->parameter('detail', ''),
            priority: (string) $action->parameter('priority', 'NORMAL'),
            createdAtMillis: $nowMillis,
            correlationId: $correlationId,
        );
        $this->tasks->save($task);

        return ActionResult::ok($action, sprintf('task %s created: %s', $task->taskId, $summary));
    }

    /**
     * Mints a review token for the order.
     *
     * **The raw token is not returned in the result and is not logged**
     * (§17.3). The action records that a link was created and which token
     * record it belongs to; the URL itself is assembled where the message is
     * rendered, and nowhere else. A result that carried the secret would put it
     * straight into the automation run log.
     */
    private function createReviewLink(
        Action $action,
        Order $order,
        int $nowMillis,
        string $correlationId,
    ): ActionResult {
        if ($this->reviewTokens === null) {
            return ActionResult::failed($action, 'the review token service is not wired');
        }

        $mint = $this->reviewTokens->mint($order->orderId, $nowMillis, $correlationId);

        return ActionResult::ok($action, sprintf(
            'review token %s issued, expires %d',
            $mint->record->tokenId,
            $mint->record->expiresAtMillis,
        ));
    }

    private function logEvent(Action $action, Order $order, int $nowMillis, string $correlationId): ActionResult
    {
        $type = (string) $action->parameter('type', 'AUTOMATION_NOTE');
        $detail = (string) $action->parameter('detail', '');

        $this->orders->appendEvent(new OrderEvent(
            eventId: 'evt_' . bin2hex(random_bytes(8)),
            orderId: $order->orderId,
            type: $type,
            detail: $detail,
            source: 'PLATFORM',
            actor: 'automation',
            occurredAtMillis: $nowMillis,
            correlationId: $correlationId,
        ));

        return ActionResult::ok($action, sprintf('event %s recorded', $type));
    }
}
