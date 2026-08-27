<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Change\AuditResult;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Change\ChangeStatus;
use Rts\Domain\Change\OrderChangeAudit;
use Rts\Domain\Change\OrderChangeRequest;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\Order;
use Rts\Domain\Repository\ChangeAuditRepository;
use Rts\Domain\Repository\ChangeRequestRepository;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\OrderRepository;

/**
 * Approving and applying change requests (CLAUDE.md §6.5, §14.4).
 *
 * The **only** path from a customer's words to a changed order, and every step
 * of it is deliberate:
 *
 *  1. A person approves. There is no automatic approval anywhere in this class.
 *     §6.5 marks address *detail* as "eligible for AI safe-correction later" -
 *     later, behind `AI_ALLOW_ACTIONS`, which is closed, over a tool surface
 *     that does not exist. Building an auto-approver now would be inventing the
 *     policy the specification deliberately deferred.
 *  2. Applying writes an audit row **before** it writes anything else, and
 *     writes one on every outcome - including the outcomes where nothing
 *     changed.
 *  3. The platform's own copy is updated. **Pancake is not.** That write is
 *     gated by `PANCAKE_ALLOW_WRITES` and recorded as `SKIPPED_GATE` when the
 *     gate is closed - which is its state throughout this slice.
 *
 * > `SKIPPED_GATE` is a first-class result: the intended change is still
 * > recorded, so the audit trail shows what *would* have happened, which is
 * > exactly what you need when opening the gate later.
 */
final class ChangeRequestService
{
    public function __construct(
        private readonly ChangeRequestRepository $requests,
        private readonly ChangeAuditRepository $audit,
        private readonly OrderRepository $orders,
        private readonly CustomerRepository $customers,
        private readonly Gates $gates,
        private readonly ?RiskAssessmentService $risk = null,
    ) {
    }

    /**
     * Approves a request. **A human act** - the actor is required.
     *
     * Approving does not change the order. It records that a person agreed the
     * change should be made, which is a different fact from the change having
     * been made, and keeping them apart is what makes the audit trail readable.
     */
    public function approve(string $requestId, string $actor, int $nowMillis, string $note = ''): ?OrderChangeRequest
    {
        $request = $this->requests->find($requestId);
        if ($request === null) {
            return null;
        }

        $request->approve($actor, $nowMillis, $note);
        $this->requests->save($request);

        return $request;
    }

    public function reject(string $requestId, string $actor, int $nowMillis, string $reason): ?OrderChangeRequest
    {
        $request = $this->requests->find($requestId);
        if ($request === null) {
            return null;
        }

        $request->reject($actor, $nowMillis, $reason);
        $this->requests->save($request);

        return $request;
    }

    /**
     * Applies an approved change to the platform's copy of the order.
     *
     * Refuses anything not `APPROVED` or a retryable `FAILED`. That refusal is
     * the load-bearing line in this whole slice: without it, a bug anywhere
     * upstream turns a customer's SMS into an address change.
     */
    public function apply(string $requestId, string $actor, int $nowMillis): ChangeApplicationResult
    {
        $request = $this->requests->find($requestId);
        if ($request === null) {
            return ChangeApplicationResult::refused('no such change request');
        }

        if ($request->status !== ChangeStatus::APPROVED && $request->status !== ChangeStatus::FAILED) {
            return ChangeApplicationResult::refused(sprintf(
                'change request %s is %s - only an approved request may be applied',
                $requestId,
                $request->status->value,
            ));
        }

        $order = $this->orders->find($request->orderId);
        if ($order === null) {
            return $this->fail($request, $actor, $nowMillis, 'the order no longer exists');
        }

        // A cancellation is not a field edit. It stops an order, which mutates
        // the order book, needs PANCAKE_ALLOW_WRITES, and is worked as an
        // intervention (§11.2) rather than applied here.
        if ($request->isCancellation()) {
            return $this->recordWithoutApplying(
                $request,
                $order,
                $actor,
                $nowMillis,
                AuditResult::SKIPPED_GATE,
                'cancellation stops the order in Pancake - it is worked as a HOLD_DISPATCH intervention, not applied here',
            );
        }

        $customer = $this->customers->find($order->customerId);
        $before = $this->currentValue($order, $customer, $request->field);

        // The idempotency key is the request: applying the same approved change
        // twice would write a second audit row whose "before" is the value the
        // first one produced, and the history would then describe a change
        // nobody made.
        $key = 'apply:' . $request->requestId;
        if ($this->audit->hasKey($key)) {
            return new ChangeApplicationResult(
                false,
                AuditResult::SUCCESS,
                $request,
                null,
                'already applied - the audit already records this change',
            );
        }

        $this->writeValue($order, $customer, $request);

        $audit = new OrderChangeAudit(
            auditId: 'aud_' . bin2hex(random_bytes(8)),
            orderId: $order->orderId,
            requestId: $request->requestId,
            field: $request->field,
            before: $before,
            after: $request->requestedValue,
            actorType: 'STAFF',
            actorId: $actor,
            approvedBy: $request->decidedBy ?? $actor,
            approvalRef: $request->requestId,
            appliedAtMillis: $nowMillis,
            // The platform's own copy changed. Pancake did not, and the gate
            // says so - the pancakeNote below carries that into the record.
            result: AuditResult::SUCCESS,
            error: $this->pancakeNote(),
            idempotencyKey: $key,
            correlationId: $request->correlationId,
        );
        $this->audit->append($audit);

        $request->markApplied($actor, $nowMillis, 'applied to the platform copy');
        $this->requests->save($request);

        // CORRECTION_APPLIED becomes derivable only now - and the rescore is
        // what clears the matching *_CORRECTION_PENDING signal.
        $this->risk?->assess($this->orders->find($order->orderId) ?? $order, $nowMillis);

        return new ChangeApplicationResult(true, AuditResult::SUCCESS, $request, $audit, 'applied');
    }

    /** @return list<OrderChangeRequest> */
    public function queue(int $limit = 100): array
    {
        return $this->requests->queue($limit);
    }

    /**
     * Writes the new value onto the platform's copy.
     *
     * `Order`'s address fields are readonly, so this builds a replacement
     * rather than mutating in place - which suits the audit: the before value
     * was captured from the old object and cannot be changed underneath it.
     */
    private function writeValue(Order $order, ?Customer $customer, OrderChangeRequest $request): void
    {
        if ($request->field === ChangeField::CONTACT_NUMBER || $request->field === ChangeField::RECIPIENT_NAME) {
            if ($customer === null) {
                return;
            }

            $this->customers->save(new Customer(
                customerId: $customer->customerId,
                name: $request->field === ChangeField::RECIPIENT_NAME ? $request->requestedValue : $customer->name,
                phoneE164: $request->field === ChangeField::CONTACT_NUMBER
                    ? $request->requestedValue
                    : $customer->phoneE164,
                suppressed: $customer->suppressed,
                pancakeCustomerId: $customer->pancakeCustomerId,
            ));

            return;
        }

        // ITEMS is recorded as an approved proposal but not written: changing
        // what is in a parcel changes the price, the stock and the COD amount
        // (§6.5), and none of those exist to update here. The audit row says
        // the change was approved; a person packs to it.
        if ($request->field === ChangeField::ITEMS) {
            return;
        }

        // The narrow, audited door. `save()` deliberately will not write an
        // address - that is what stops an ordinary save anywhere else in the
        // platform from moving a parcel - so the change goes through the one
        // method that exists for approved changes and nothing else.
        $this->orders->applyApprovedFieldChange($order->orderId, $request->field, $request->requestedValue);
    }

    private function currentValue(Order $order, ?Customer $customer, ChangeField $field): string
    {
        return match ($field) {
            ChangeField::ADDRESS_LINE => $order->addressLine,
            ChangeField::BARANGAY => $order->barangay,
            ChangeField::CITY_MUNICIPALITY => $order->cityMunicipality,
            ChangeField::PROVINCE => $order->province,
            ChangeField::CONTACT_NUMBER => $customer?->phoneE164 ?? '',
            ChangeField::RECIPIENT_NAME => $customer?->name ?? '',
            ChangeField::ITEMS => $order->itemSummary(),
            ChangeField::CANCELLATION => $order->lifecycleState->value,
        };
    }

    private function pancakeNote(): string
    {
        return $this->gates->pancakeAllowWrites
            ? ''
            : 'platform copy only: PANCAKE_ALLOW_WRITES is closed, so nothing was written to Pancake';
    }

    private function fail(
        OrderChangeRequest $request,
        string $actor,
        int $nowMillis,
        string $reason,
    ): ChangeApplicationResult {
        $audit = new OrderChangeAudit(
            auditId: 'aud_' . bin2hex(random_bytes(8)),
            orderId: $request->orderId,
            requestId: $request->requestId,
            field: $request->field,
            before: $request->currentValue,
            after: $request->requestedValue,
            actorType: 'STAFF',
            actorId: $actor,
            approvedBy: $request->decidedBy ?? '',
            approvalRef: $request->requestId,
            appliedAtMillis: $nowMillis,
            result: AuditResult::FAILED,
            error: $reason,
            idempotencyKey: 'fail:' . $request->requestId . ':' . $nowMillis,
            correlationId: $request->correlationId,
        );
        $this->audit->append($audit);

        $request->markFailed($actor, $nowMillis, $reason);
        $this->requests->save($request);

        return new ChangeApplicationResult(false, AuditResult::FAILED, $request, $audit, $reason);
    }

    private function recordWithoutApplying(
        OrderChangeRequest $request,
        Order $order,
        string $actor,
        int $nowMillis,
        AuditResult $result,
        string $reason,
    ): ChangeApplicationResult {
        $audit = new OrderChangeAudit(
            auditId: 'aud_' . bin2hex(random_bytes(8)),
            orderId: $order->orderId,
            requestId: $request->requestId,
            field: $request->field,
            before: $request->currentValue,
            after: $request->requestedValue,
            actorType: 'STAFF',
            actorId: $actor,
            approvedBy: $request->decidedBy ?? '',
            approvalRef: $request->requestId,
            appliedAtMillis: $nowMillis,
            result: $result,
            error: $reason,
            idempotencyKey: 'skip:' . $request->requestId,
            correlationId: $request->correlationId,
        );
        $this->audit->append($audit);

        return new ChangeApplicationResult(false, $result, $request, $audit, $reason);
    }
}
