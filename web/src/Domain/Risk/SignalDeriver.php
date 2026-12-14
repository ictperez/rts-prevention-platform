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
 * Six signals come from the order's own stored data, and seven more now arrive
 * from classified customer replies (catalogue §11). The rest still cannot be
 * established, and are **not** approximated:
 *
 * | Signal | Needs | Slice |
 * | --- | --- | --- |
 * | `COMMS_INDICATE_DIFFICULTY` | a definition of what "expressing difficulty" *is* - catalogue §11 names the mapping but no dictionary decides it | not specified |
 * | `RESCHEDULE_CONFIRMED` | an **agreed** reschedule, which is a courier outcome, not a customer reply | needs courier capability (U5, U7) |
 * | `NO_RESPONSE_TO_CRITICAL` | a definition of which messages are critical, and a window | not specified |
 *
 * Guessing at any of them would put a reason in front of an operator that the
 * data does not support, and an operator who learns the reasons are unreliable
 * stops reading them. `COMMS_INDICATE_DIFFICULTY` is the sharpest case: it
 * would be easy to invent a keyword list for it, and inventing one would be
 * inventing a business rule nobody approved.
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

        // --- ADDRESS_UNCLEAR: complete, but a rider may not find the door ---
        //
        // Weaker than INCOMPLETE_ADDRESS and never raised alongside it: an
        // address missing a part is already the bigger problem.
        if ($facts->addressComplete && $facts->unclearAddressDetails !== [] && !$facts->lifecycleState->isDispatched()) {
            $signals[] = new Signal(
                ReasonCode::ADDRESS_UNCLEAR,
                $facts->createdAtMillis,
                implode('; ', $facts->unclearAddressDetails),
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
            // Observed *now*, every time: a malformed number is wrong until it
            // is corrected, so it neither decays nor is cleared by an earlier
            // confirmation.
            $signals[] = new Signal(
                ReasonCode::INVALID_PHONE,
                $facts->nowMillis,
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

        // --- *_CORRECTION_PENDING: asked for, not yet applied ---------------
        //
        // §10.3 rates a pending address correction as **critical if
        // dispatched**, and the reason is plain: the parcel is moving toward an
        // address the customer has already told us is wrong. The signal exists
        // only while the correction is unapplied - once it lands,
        // CORRECTION_APPLIED clears it outright rather than offsetting it,
        // because the customer who corrected their address has made the order
        // *safer* and the score has to say so.
        foreach ($facts->pendingCorrections as $pending) {
            $signals[] = new Signal($pending['code'], $pending['atMillis'], $pending['detail']);
        }

        // --- CORRECTION_APPLIED: the fix actually landed --------------------
        //
        // Only when a change request reached APPLIED. A *submitted* correction
        // is the opposite signal - the order is riskier until the fix lands,
        // which is what the *_CORRECTION_PENDING codes say. Deriving this from
        // the request existing would tell an operator the address was fixed
        // while the parcel was still heading for the old one.
        if ($facts->hasAppliedCorrection) {
            $signals[] = new Signal(
                ReasonCode::CORRECTION_APPLIED,
                $facts->correctionAppliedAtMillis ?? $facts->nowMillis,
                'an approved correction has been applied to the order',
            );
        }

        // --- ACTIVE_REVIEW_UNANSWERED: we asked, and heard nothing ----------
        //
        // §6.6 is emphatic that this applies **only** where the platform
        // actively asked for action - an ORDER_REVIEW_REQUIRED order with a
        // token issued and a window elapsed. Not opening a routine awareness
        // link is not a signal and never becomes one: the awareness SMS tells
        // the customer no action is needed, and scoring them for believing it
        // would bury genuinely at-risk orders under satisfied ones.
        if ($facts->activeReviewUnanswered) {
            $signals[] = new Signal(
                ReasonCode::ACTIVE_REVIEW_UNANSWERED,
                $facts->reviewAskedAtMillis ?? $facts->nowMillis,
                'the platform asked the customer to act and has had no response',
            );
        }

        // --- signals from the customer's own replies (catalogue §11) --------
        //
        // Already classified, and passed in as reason codes. This method does
        // not read message text and must never learn to: classification is a
        // separate pure step whose every decision is recorded, and a second
        // classifier hidden in the risk model would produce reasons nobody
        // could trace back to a message.
        //
        // OPT_OUT is absent from the catalogue's mapping and absent here.
        // Withdrawing consent to messaging says nothing about willingness to
        // accept the parcel; scoring it would penalise a customer for
        // exercising a right, and would be both unfair and wrong.
        foreach ($facts->inboundSignals as $inbound) {
            $signals[] = new Signal($inbound['code'], $inbound['atMillis'], $inbound['detail']);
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
