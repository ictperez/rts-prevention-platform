<?php

declare(strict_types=1);

namespace Rts\Domain\Risk;

use Rts\Domain\Order\LifecycleState;

/**
 * Turns an order's own data into risk signals (CLAUDE.md §10.3).
 *
 * Pure. Facts in, signals out - no I/O, no clock, no randomness - so the
 * signals an operator saw last month can be reproduced exactly while
 * investigating why an order was flagged.
 *
 * ### What this derives, and why only this
 *
 * Six of the fourteen signals in §10.3 can be established from data the
 * platform already holds. The rest cannot, yet, and are **not** approximated:
 *
 * | Signal | Needs | Slice |
 * | --- | --- | --- |
 * | `CANCELLATION_REQUESTED`, `DID_NOT_ORDER`, `CUSTOMER_UNAVAILABLE`, `COMMS_INDICATE_DIFFICULTY`, `CUSTOMER_CONFIRMED_DETAILS` | inbound classification | 5 |
 * | `*_CORRECTION_PENDING`, `CORRECTION_APPLIED` | the change-request flow | 6 |
 * | `ACTIVE_REVIEW_UNANSWERED` | the review-token flow, and replies linked to orders | 5-6 |
 * | `NO_RESPONSE_TO_CRITICAL`, `RESCHEDULE_CONFIRMED` | conversation state | 5 |
 *
 * Guessing at any of them would put a reason in front of an operator that the
 * data does not support, and an operator who learns the reasons are unreliable
 * stops reading them.
 */
final class SignalDeriver
{
    /** @return list<Signal> */
    public function derive(OrderFacts $facts): array
    {
        $signals = [];

        // --- NOT_CONFIRMED: no positive confirmation from either side -------
        //
        // Pre-dispatch only, per §10.3. After handover the question is no
        // longer "did they mean it" but "will it arrive", and the delivery
        // signals answer that.
        if (!$facts->lifecycleState->isDispatched() && !$this->isConfirmed($facts->lifecycleState)) {
            $signals[] = new Signal(
                ReasonCode::NOT_CONFIRMED,
                $facts->createdAtMillis,
                'no confirmation from the seller process or the customer',
            );
        }

        // --- ORDER_REVIEWED: the customer confirmed on the form -------------
        if ($facts->lifecycleState === LifecycleState::ORDER_REVIEWED) {
            $signals[] = new Signal(
                ReasonCode::ORDER_REVIEWED,
                $facts->nowMillis,
                'the customer confirmed the details on the review form',
            );
        }

        // --- INCOMPLETE_ADDRESS --------------------------------------------
        //
        // Pre-dispatch. Once the parcel is moving, an incomplete address is no
        // longer a thing to fix by asking - it is a delivery that is about to
        // fail, and the attempt signals will say so.
        if (!$facts->addressComplete && !$facts->lifecycleState->isDispatched()) {
            $signals[] = new Signal(
                ReasonCode::INCOMPLETE_ADDRESS,
                $facts->createdAtMillis,
                'missing: ' . implode(', ', $facts->missingAddressParts),
            );
        }

        // --- INVALID_PHONE: two routes, both named in §10.3 -----------------
        //
        // Either the number fails validation, or a delivery receipt reported
        // the handset unreachable. Absence of a receipt is NOT one of them:
        // whether the carrier returns receipts at all is unverified (register
        // V1), and reading silence as failure would manufacture this signal for
        // every reachable customer.
        if (!$facts->phoneWellFormed) {
            $signals[] = new Signal(
                ReasonCode::INVALID_PHONE,
                $facts->createdAtMillis,
                'the stored number is not a well-formed PH mobile number',
            );
        } elseif ($facts->deliveryReceiptFailed) {
            $signals[] = new Signal(
                ReasonCode::INVALID_PHONE,
                $facts->lastDeliveryFailureAtMillis ?? $facts->nowMillis,
                'a delivery receipt reported the handset unreachable',
            );
        }

        // --- SMS_DELIVERED: risk-reducing, clears INVALID_PHONE -------------
        //
        // Objective and free: it requires nothing of the customer, which is
        // exactly why §10.3 replaced the old "did they open the link" signals
        // with it.
        if ($facts->deliveryReceiptConfirmed) {
            $signals[] = new Signal(
                ReasonCode::SMS_DELIVERED,
                $facts->deliveryConfirmedAtMillis ?? $facts->nowMillis,
                'a message reached the handset',
            );
        }

        // --- DELIVERY_FAILED_ONCE / _REPEAT --------------------------------
        //
        // Counted from the order's own timeline. One failure is recoverable;
        // two is the shape of an order that comes back.
        if ($facts->failedDeliveryAttempts >= 2) {
            $signals[] = new Signal(
                ReasonCode::DELIVERY_FAILED_REPEAT,
                $facts->lastDeliveryFailureAtMillis ?? $facts->nowMillis,
                sprintf('%d failed attempts', $facts->failedDeliveryAttempts),
            );
        } elseif ($facts->failedDeliveryAttempts === 1) {
            $signals[] = new Signal(
                ReasonCode::DELIVERY_FAILED_ONCE,
                $facts->lastDeliveryFailureAtMillis ?? $facts->nowMillis,
                'one failed attempt',
            );
        }

        return $signals;
    }

    /**
     * Confirmation, as the lifecycle records it.
     *
     * ORDER_CONFIRMED is the seller process; ORDER_REVIEWED is the customer on
     * the form. Both are positive confirmation in §5.1's terms, and anything
     * past them on the path implies one happened.
     */
    private function isConfirmed(LifecycleState $state): bool
    {
        return $state->ordinal() >= LifecycleState::ORDER_CONFIRMED->ordinal()
            && $state !== LifecycleState::ORDER_REVIEW_REQUIRED
            && $state !== LifecycleState::UNKNOWN;
    }
}
