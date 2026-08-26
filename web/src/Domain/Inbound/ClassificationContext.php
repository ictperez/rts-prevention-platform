<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\ExpectedReplyContext;

/**
 * The context object every classification receives (catalogue §7.2).
 *
 * > **`"YES"` has no meaning on its own.**
 *
 * It means "the order details are correct" only if the platform last asked
 * whether they were. If it last asked "will you be home tomorrow?", `YES` means
 * the customer will be home. Classifying it unconditionally as a confirmation
 * would manufacture a confirmation the customer never gave - and then clear
 * risk signals on the strength of a misreading.
 *
 * Assembled by an adapter and passed in whole, so the classifier stays pure:
 * same message, same context, same result, reproducible months later.
 */
final readonly class ClassificationContext
{
    /** §7.3: a context expires after a configurable window. 72 hours is the documented default. */
    public const DEFAULT_STALENESS_MILLIS = 72 * 60 * 60 * 1000;

    /**
     * @param int $candidateOrderCount how many orders could plausibly be meant -
     *        drives the "multiple candidate orders" confidence modifier (§8)
     */
    public function __construct(
        public ExpectedReplyContext $expectedReplyContext = ExpectedReplyContext::NONE,
        public ?int $lastOutboundAtMillis = null,
        public LifecycleState $orderState = LifecycleState::UNKNOWN,
        public RiskLevel $riskLevel = RiskLevel::NONE,
        public OrderMatchMethod $orderMatch = OrderMatchMethod::NONE,
        public int $candidateOrderCount = 0,
        public int $nowMillis = 0,
        public int $stalenessWindowMillis = self::DEFAULT_STALENESS_MILLIS,
        public ?string $lastOutboundTemplateId = null,
    ) {
    }

    /**
     * Whether the reply context is fresh enough to resolve against (§7.3).
     *
     * A `YES` arriving five days after a confirmation request resolves to
     * `NEEDS_HUMAN_REVIEW`, not to a confirmation. The customer may well have
     * been answering something else entirely - or nothing.
     */
    public function hasFreshContext(): bool
    {
        if ($this->expectedReplyContext === ExpectedReplyContext::NONE) {
            return false;
        }
        if ($this->lastOutboundAtMillis === null) {
            return false;
        }

        return ($this->nowMillis - $this->lastOutboundAtMillis) <= $this->stalenessWindowMillis;
    }

    /** A context existed but has aged out - which is different from never having had one. */
    public function hasStaleContext(): bool
    {
        return $this->expectedReplyContext !== ExpectedReplyContext::NONE
            && $this->lastOutboundAtMillis !== null
            && !$this->hasFreshContext();
    }

    public function hasAmbiguousOrder(): bool
    {
        return $this->orderMatch === OrderMatchMethod::AMBIGUOUS || $this->candidateOrderCount > 1;
    }

    /** @return array<string,mixed> the context as evaluated, stored with the classification */
    public function toArray(): array
    {
        return [
            'expected_reply_context' => $this->expectedReplyContext->value,
            'last_outbound_at' => $this->lastOutboundAtMillis,
            'last_outbound_template' => $this->lastOutboundTemplateId,
            'context_fresh' => $this->hasFreshContext(),
            'order_state' => $this->orderState->value,
            'risk_level' => $this->riskLevel->value,
            'order_match_method' => $this->orderMatch->value,
            'candidate_order_count' => $this->candidateOrderCount,
        ];
    }
}
