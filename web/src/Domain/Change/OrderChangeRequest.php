<?php

declare(strict_types=1);

namespace Rts\Domain\Change;

/**
 * A proposed change to an order (DATA_MODEL.md §4.8).
 *
 * > Correction requests **must be stored** - never applied directly from the
 * > form to Pancake. The form writes an intent; approval is a separate, audited
 * > step (CLAUDE.md §6.4).
 *
 * `currentValue` is captured at the moment the request is made, not read again
 * at approval time. That matters twice: an operator approving tomorrow needs to
 * see what the customer was actually looking at, and if the order changed in
 * between, the difference is a fact worth noticing rather than one to silently
 * overwrite.
 */
final class OrderChangeRequest
{
    public function __construct(
        public readonly string $requestId,
        public readonly string $orderId,
        public readonly string $customerId,
        public readonly ChangeField $field,
        public readonly string $currentValue,
        public readonly string $requestedValue,
        public readonly ChangeSource $source,
        public readonly string $sourceRef,
        public readonly ReviewRoute $reviewRoute,
        public readonly string $priority,
        public readonly int $createdAtMillis,
        public ChangeStatus $status = ChangeStatus::PENDING,
        public int $updatedAtMillis = 0,
        public ?string $decidedBy = null,
        public ?int $decidedAtMillis = null,
        public string $decisionNote = '',
        public readonly string $correlationId = '',
    ) {
        if ($this->updatedAtMillis === 0) {
            $this->updatedAtMillis = $this->createdAtMillis;
        }
    }

    public function isPending(): bool
    {
        return $this->status === ChangeStatus::PENDING;
    }

    public function isApplied(): bool
    {
        return $this->status === ChangeStatus::APPLIED;
    }

    /** A cancellation is not a field edit - it is a request to stop the order. */
    public function isCancellation(): bool
    {
        return $this->field === ChangeField::CANCELLATION;
    }

    public function approve(string $actor, int $nowMillis, string $note = ''): void
    {
        $this->transitionTo(ChangeStatus::APPROVED, $actor, $nowMillis, $note);
    }

    public function reject(string $actor, int $nowMillis, string $reason): void
    {
        $this->transitionTo(ChangeStatus::REJECTED, $actor, $nowMillis, $reason);
    }

    public function markApplied(string $actor, int $nowMillis, string $note = ''): void
    {
        $this->transitionTo(ChangeStatus::APPLIED, $actor, $nowMillis, $note);
    }

    public function markFailed(string $actor, int $nowMillis, string $reason): void
    {
        $this->transitionTo(ChangeStatus::FAILED, $actor, $nowMillis, $reason);
    }

    /**
     * @throws \DomainException loudly, rather than leaving a request showing a
     *         status its history cannot account for
     */
    private function transitionTo(ChangeStatus $next, string $actor, int $nowMillis, string $note): void
    {
        if (!$this->status->canTransitionTo($next)) {
            throw new \DomainException(sprintf(
                'change request %s cannot go from %s to %s',
                $this->requestId,
                $this->status->value,
                $next->value,
            ));
        }

        $this->status = $next;
        $this->decidedBy = $actor;
        $this->decidedAtMillis = $nowMillis;
        $this->decisionNote = $note;
        $this->updatedAtMillis = $nowMillis;
    }

    public function describe(): string
    {
        return sprintf(
            '%s %s on %s: %s',
            $this->field->value,
            $this->status->value,
            $this->orderId,
            $this->isCancellation() ? 'cancellation requested' : 'proposed change',
        );
    }
}
