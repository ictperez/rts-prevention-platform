<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Inbound\Classification;
use Rts\Domain\Inbound\OrderMatchMethod;
use Rts\Domain\Inbound\PolicyDecision;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\Order;

/**
 * What the pipeline did with one message - and what it refused to do.
 *
 * The refusals are not an afterthought. "We classified this as a cancellation
 * and did *not* cancel, because the order was already in transit" is what an
 * operator or an auditor needs to read (INBOUND_SMS.md §9), and a result that
 * only listed successes could never say it.
 */
final readonly class InboundResult
{
    /**
     * @param list<string> $actionsPerformed
     * @param list<string> $refusals
     */
    public function __construct(
        public InboundMessage $message,
        public InboundOutcome $outcome,
        public ?Customer $customer = null,
        public ?Order $order = null,
        public OrderMatchMethod $orderMatch = OrderMatchMethod::NONE,
        public ?Classification $classification = null,
        public ?PolicyDecision $decision = null,
        public array $actionsPerformed = [],
        public array $refusals = [],
        public ?string $interventionId = null,
        public ?string $conversationId = null,
        public ?string $resultingRiskLevel = null,
        public ?float $resultingRiskScore = null,
    ) {
    }

    public static function duplicate(InboundMessage $message): self
    {
        return new self($message, InboundOutcome::DUPLICATE);
    }

    public static function quarantined(InboundMessage $message): self
    {
        return new self($message, InboundOutcome::QUARANTINED);
    }

    public function wasProcessed(): bool
    {
        return $this->outcome === InboundOutcome::PROCESSED;
    }

    public function performed(string $action): bool
    {
        return in_array($action, $this->actionsPerformed, true);
    }

    public function describe(): string
    {
        if (!$this->wasProcessed()) {
            return $this->outcome->value;
        }

        return sprintf(
            '%s → %s',
            $this->classification?->primaryIntent->value ?? 'UNCLASSIFIED',
            $this->actionsPerformed === [] ? 'NONE' : implode('+', $this->actionsPerformed),
        );
    }
}
