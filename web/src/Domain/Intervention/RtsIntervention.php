<?php

declare(strict_types=1);

namespace Rts\Domain\Intervention;

use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\RiskLevel;

/**
 * One tracked action on one at-risk order (CLAUDE.md §11.1, DATA_MODEL.md §4.21).
 *
 * The record keeps **what caused it** and **what came of it** separately, and
 * never collapses them. That separation is what §2.2 requires for honest
 * attribution: an order that was at risk, was intervened on, and was then
 * delivered may have been delivered anyway, and a record that fused cause and
 * outcome could never be used to find out.
 *
 * `sourceRef` links back to the inbound message or event that raised it, so an
 * operator opening the queue can read the customer's actual words rather than
 * the platform's summary of them.
 */
final class RtsIntervention
{
    /**
     * @param list<string> $triggerReasons the reason codes that caused this
     * @param list<array{at:int,actor:string,note:string}> $actionsTaken
     */
    public function __construct(
        public readonly string $interventionId,
        public readonly string $orderId,
        public readonly string $customerId,
        public readonly InterventionType $type,
        public readonly array $triggerReasons,
        public readonly RiskLevel $riskLevelAtCreation,
        public readonly float $riskScoreAtCreation,
        public readonly LifecycleState $orderStateAtCreation,
        public readonly int $createdAtMillis,
        public InterventionStatus $status = InterventionStatus::OPEN,
        public ?string $assignee = null,
        public ?int $dueAtMillis = null,
        public array $actionsTaken = [],
        public string $outcome = '',
        public ?int $resolvedAtMillis = null,
        public ?string $resolvedBy = null,
        public ?LifecycleState $orderTerminalState = null,
        public string $notes = '',
        public readonly string $correlationId = '',
        public readonly string $idempotencyKey = '',
        public readonly ?string $sourceRef = null,
        public readonly ?string $classificationIntent = null,
        public readonly bool $requiresHumanApproval = true,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    /** True when working this requires an approval a human must give (§11.2). */
    public function mutatesOrderBook(): bool
    {
        return $this->type->mutatesOrderBook();
    }

    public function isOverdue(int $nowMillis): bool
    {
        return $this->dueAtMillis !== null && $this->isOpen() && $nowMillis > $this->dueAtMillis;
    }

    public function claim(string $assignee, int $nowMillis): void
    {
        $this->transitionTo(InterventionStatus::IN_PROGRESS, $nowMillis, $assignee, 'claimed');
        $this->assignee = $assignee;
    }

    public function resolve(string $actor, string $outcome, int $nowMillis): void
    {
        $this->transitionTo(InterventionStatus::RESOLVED, $nowMillis, $actor, $outcome);
        $this->outcome = $outcome;
        $this->resolvedAtMillis = $nowMillis;
        $this->resolvedBy = $actor;
    }

    public function fail(string $actor, string $reason, int $nowMillis): void
    {
        $this->transitionTo(InterventionStatus::FAILED, $nowMillis, $actor, $reason);
        $this->outcome = $reason;
        $this->resolvedAtMillis = $nowMillis;
        $this->resolvedBy = $actor;
    }

    public function expire(int $nowMillis): void
    {
        $this->transitionTo(InterventionStatus::EXPIRED, $nowMillis, 'system', 'not worked before the window closed');
        $this->resolvedAtMillis = $nowMillis;
    }

    /**
     * @throws \DomainException on a transition the lifecycle does not allow -
     *         loudly, because silently ignoring it would leave the queue
     *         showing a state the record does not have
     */
    private function transitionTo(InterventionStatus $next, int $nowMillis, string $actor, string $note): void
    {
        if (!$this->status->canTransitionTo($next)) {
            throw new \DomainException(sprintf(
                'intervention %s cannot go from %s to %s',
                $this->interventionId,
                $this->status->value,
                $next->value,
            ));
        }

        $this->status = $next;
        $this->actionsTaken[] = ['at' => $nowMillis, 'actor' => $actor, 'note' => $note];
    }

    public function describe(): string
    {
        return sprintf(
            '%s %s on %s (%s at creation)',
            $this->type->value,
            $this->status->value,
            $this->orderId,
            $this->riskLevelAtCreation->value,
        );
    }
}
