<?php

declare(strict_types=1);

namespace Rts\Domain\Change;

/**
 * One applied - or attempted - change (DATA_MODEL.md §4.9). **Immutable.**
 *
 * `readonly` throughout, and the repository that stores these has no update
 * method. Together that is the whole guarantee: §16.3.3 says no process, human
 * or AI, may edit or delete a row here, and the way to keep that promise is to
 * build nothing that could.
 *
 * `before` and `after` are captured at the moment of the write, from the order
 * as it actually was. A correction must never disappear into an ordinary UPDATE
 * with no history - if it did, the question "who changed this address, and what
 * was it before?" would have no answer, and that question is asked precisely
 * when a parcel has gone to the wrong place.
 */
final readonly class OrderChangeAudit
{
    public function __construct(
        public string $auditId,
        public string $orderId,
        public string $requestId,
        public ChangeField $field,
        public string $before,
        public string $after,
        public string $actorType,
        public string $actorId,
        public string $approvedBy,
        public string $approvalRef,
        public int $appliedAtMillis,
        public AuditResult $result,
        public string $error = '',
        public string $idempotencyKey = '',
        public string $correlationId = '',
    ) {
    }

    public function describe(): string
    {
        return sprintf(
            '%s %s: %s -> %s (by %s, approved by %s)',
            $this->field->value,
            $this->result->value,
            $this->before === '' ? '(empty)' : $this->before,
            $this->after === '' ? '(empty)' : $this->after,
            $this->actorId,
            $this->approvedBy,
        );
    }
}
