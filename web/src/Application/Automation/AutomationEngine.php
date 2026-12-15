<?php

declare(strict_types=1);

namespace Rts\Application\Automation;

use Rts\Domain\Automation\ActionResult;
use Rts\Domain\Automation\Automation;
use Rts\Domain\Automation\AutomationRun;
use Rts\Domain\Automation\AutomationTrigger;
use Rts\Domain\Automation\ConditionEvaluator;
use Rts\Domain\Automation\EvaluationContext;
use Rts\Domain\Automation\RunOutcome;
use Rts\Domain\Order\Order;
use Rts\Domain\Repository\AutomationRepository;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\MessageRepository;
use Rts\Domain\Template\TemplateCategory;

/**
 * Runs the automations bound to a trigger (CLAUDE.md §8.6).
 *
 * Four guarantees, each of which exists because of a specific way this goes
 * wrong in production:
 *
 *  1. **Idempotency is mandatory.** Every run computes a key, and a key that
 *     has been seen is a no-op recorded as `SKIPPED_DUPLICATE` - not dropped.
 *     Courier webhooks are redelivered as a matter of routine; without this, a
 *     redelivery is a second SMS to a customer who already has one.
 *  2. **A failing automation must not block others.** Each is isolated, so a
 *     broken rule cannot stop the one that would have prevented a return.
 *  3. **Every run is logged**, including the ones that did nothing. "Why did
 *     this customer get this message?" and "why didn't they?" are the same
 *     question asked from opposite sides, and both need the same record.
 *  4. **Order is deterministic** - priority, then automation id (§8.6.6) - so
 *     the same trigger on the same order always produces the same sequence.
 *
 * The engine evaluates and records. It never performs an action itself: that is
 * the executor's job, which is what makes dry-run structural (§8.7).
 */
final class AutomationEngine
{
    public function __construct(
        private readonly AutomationRepository $automations,
        private readonly CustomerRepository $customers,
        private readonly ActionExecutor $executor,
        private readonly ConditionEvaluator $evaluator = new ConditionEvaluator(),
        private readonly ?MessageRepository $messages = null,
        private readonly ?\Rts\Domain\Repository\ConversationRepository $conversations = null,
        private readonly ?\Rts\Domain\Repository\StoreRepository $stores = null,
    ) {
    }

    /** What an automation's rules read for this order: also used to test a rule on the screen. */
    public function contextFor(Order $order): EvaluationContext
    {
        return EvaluationContext::forOrder(
            $order,
            $this->customers->find($order->customerId),
            $this->awarenessIssued($order),
            $this->customerDeniedOrder($order),
            $this->stores === null ? null : ($this->stores->storeIdForOrder($order->orderId) ?? ''),
        );
    }

    /** @return list<\Rts\Domain\Automation\ConditionResult> each rule of the automation, checked against this order */
    public function check(Automation $automation, Order $order): array
    {
        return $this->evaluator->evaluateAll($automation->conditions, $this->contextFor($order))['results'] ?? [];
    }

    /**
     * Fires every enabled automation bound to this trigger.
     *
     * @return list<AutomationRun>
     */
    public function fire(
        AutomationTrigger $trigger,
        Order $order,
        int $nowMillis,
        string $sourceEventId = '',
        string $correlationId = '',
    ): array {
        $context = $this->contextFor($order);
        $correlationId = $correlationId !== '' ? $correlationId : 'corr_' . bin2hex(random_bytes(6));

        $runs = [];
        foreach ($this->automations->enabledFor($trigger) as $automation) {
            // Isolated per automation: one that throws must not take the rest
            // of the trigger down with it.
            try {
                $runs[] = $this->runOne($automation, $order, $context, $nowMillis, $sourceEventId, $correlationId);
            } catch (\Throwable $e) {
                $runs[] = $this->record(
                    $automation,
                    $order,
                    $sourceEventId,
                    $correlationId,
                    [],
                    false,
                    [],
                    RunOutcome::FAILED,
                    sprintf('%s: %s', $e::class, $e->getMessage()),
                    $nowMillis,
                    $nowMillis,
                );
            }
        }

        return $runs;
    }

    private function runOne(
        Automation $automation,
        Order $order,
        EvaluationContext $context,
        int $nowMillis,
        string $sourceEventId,
        string $correlationId,
    ): AutomationRun {
        $startedAt = $nowMillis;
        $key = $automation->idempotencyKeyFor($order->orderId, $sourceEventId);

        // Duplicate suppression happens before conditions are even evaluated:
        // the question "have we already done this" is settled first, and its
        // answer is recorded either way.
        if ($this->executor->performsSideEffects() && $this->automations->hasRunWithKey($key)) {
            return $this->record(
                $automation,
                $order,
                $sourceEventId,
                $correlationId,
                [],
                false,
                [],
                RunOutcome::SKIPPED_DUPLICATE,
                sprintf('idempotency key %s has already run', $key),
                $startedAt,
                $nowMillis,
                $key,
            );
        }

        $evaluation = $this->evaluator->evaluateAll($automation->conditions, $context);

        if (!$evaluation['passed']) {
            return $this->record(
                $automation,
                $order,
                $sourceEventId,
                $correlationId,
                $evaluation['results'],
                false,
                [],
                RunOutcome::SKIPPED_CONDITIONS,
                '',
                $startedAt,
                $nowMillis,
                $key,
            );
        }

        $actionResults = [];
        foreach ($automation->actions as $action) {
            $actionResults[] = $this->executor->execute($action, $order, $nowMillis, $correlationId);
        }

        $outcome = $this->outcomeFor($actionResults);

        return $this->record(
            $automation,
            $order,
            $sourceEventId,
            $correlationId,
            $evaluation['results'],
            true,
            $actionResults,
            $outcome,
            '',
            $startedAt,
            $nowMillis,
            $key,
        );
    }

    /** @param list<ActionResult> $results */
    private function outcomeFor(array $results): RunOutcome
    {
        if (!$this->executor->performsSideEffects()) {
            // A dry run is never SUCCESS: nothing succeeded, because nothing
            // happened. Recording it as success would make the log lie.
            return RunOutcome::DRY_RUN;
        }
        if ($results === []) {
            return RunOutcome::SUCCESS;
        }

        $ok = count(array_filter($results, static fn (ActionResult $r): bool => $r->ok));

        return match (true) {
            $ok === count($results) => RunOutcome::SUCCESS,
            $ok === 0 => RunOutcome::FAILED,
            default => RunOutcome::PARTIAL,
        };
    }

    /**
     * @param list<\Rts\Domain\Automation\ConditionResult> $conditionResults
     * @param list<ActionResult> $actionResults
     */
    private function record(
        Automation $automation,
        Order $order,
        string $sourceEventId,
        string $correlationId,
        array $conditionResults,
        bool $conditionsPassed,
        array $actionResults,
        RunOutcome $outcome,
        string $error,
        int $startedAt,
        int $finishedAt,
        string $idempotencyKey = '',
    ): AutomationRun {
        $run = new AutomationRun(
            runId: 'run_' . bin2hex(random_bytes(8)),
            automationId: $automation->automationId,
            automationVersion: $automation->version,
            trigger: $automation->trigger,
            orderId: $order->orderId,
            sourceEventId: $sourceEventId,
            idempotencyKey: $idempotencyKey !== ''
                ? $idempotencyKey
                : $automation->idempotencyKeyFor($order->orderId, $sourceEventId),
            conditionResults: $conditionResults,
            conditionsPassed: $conditionsPassed,
            actionResults: $actionResults,
            outcome: $outcome,
            error: $error,
            startedAtMillis: $startedAt,
            finishedAtMillis: $finishedAt,
            correlationId: $correlationId,
        );

        // A dry run leaves no trace in the operational log either: §8.7 says it
        // must not mutate state, and the run table is state.
        if ($this->executor->performsSideEffects()) {
            $this->automations->recordRun($run);
        }

        return $run;
    }

    /**
     * Whether the order's awareness message was issued (whatever happened to
     * it at the gate). Status updates are bound to this, so an order imported
     * as history - one the customer was never introduced to - is not suddenly
     * texted "shipped" or "delivered".
     */
    private function customerDeniedOrder(Order $order): ?bool
    {
        if ($this->conversations === null) {
            return null;
        }
        foreach ($this->conversations->riskSignalsForOrder($order->orderId) as $row) {
            if ($row['code'] === \Rts\Domain\Risk\ReasonCode::DID_NOT_ORDER->value) {
                return true;
            }
        }

        return false;
    }

    private function awarenessIssued(Order $order): ?bool
    {
        if ($this->messages === null) {
            return null;
        }
        $id = sprintf('msg_%s_%s', TemplateCategory::ORDER_CONFIRMATION->value, $order->orderId);
        foreach ($this->messages->outboxForOrder($order->orderId) as $row) {
            if (($row['message_id'] ?? null) === $id) {
                return true;
            }
        }
        // The order came in after the Pancake link started and the first-text
        // automation ran for it, but its text could not be made then (no
        // address yet, say). It still gets its later texts (owner,
        // 2026-12-15: "some of orders were not sent an automatic sms").
        foreach ($this->automations->runsForOrder($order->orderId) as $run) {
            if ($run->automationId === \Rts\Domain\Automation\DefaultAutomations::AWARENESS_ON_ORDER_CREATED) {
                return true;
            }
        }

        return false;
    }
}
