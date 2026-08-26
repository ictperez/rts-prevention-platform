<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

use Rts\Domain\Intervention\InterventionType;
use Rts\Domain\Risk\ReasonCode;

/**
 * What the platform is permitted to do about a classification (catalogue §10).
 *
 * Carries **refusals as first-class content**. "We classified this as a
 * cancellation and did *not* cancel, because the order was already in transit"
 * is exactly what an operator or an auditor needs to see (INBOUND_SMS.md §9),
 * and a decision that recorded only what happened could not say it.
 */
final readonly class PolicyDecision
{
    /**
     * @param list<PolicyAction> $actions permitted, in the order they should run
     * @param list<string> $refusals what was considered and declined, with the reason
     */
    public function __construct(
        public array $actions,
        public array $refusals,
        public bool $requiresHumanApproval,
        public ?InterventionType $interventionType = null,
        public ?ReasonCode $riskSignal = null,
        public string $customerFacingPosition = '',
        public string $rationale = '',
    ) {
    }

    public function permits(PolicyAction $action): bool
    {
        return in_array($action, $this->actions, true);
    }

    public function isNoOp(): bool
    {
        return $this->actions === [] || $this->actions === [PolicyAction::NONE];
    }

    /** @return list<string> */
    public function actionValues(): array
    {
        return array_map(static fn (PolicyAction $a): string => $a->value, $this->actions);
    }

    public function describe(): string
    {
        return ($this->actions === []
            ? PolicyAction::NONE->value
            : implode(' + ', $this->actionValues()))
            . ($this->requiresHumanApproval ? ' (human approval required)' : '');
    }
}
