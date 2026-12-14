<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\Order;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\MessageRepository;
use Rts\Domain\Repository\ConversationRepository;
use Rts\Domain\Repository\ChangeRequestRepository;
use Rts\Domain\Repository\OrderRepository;
use Rts\Domain\Repository\ReviewSubmissionRepository;
use Rts\Domain\Repository\ReviewTokenRepository;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Change\ChangeStatus;
use Rts\Domain\Order\AddressCheck;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Risk\OrderFacts;
use Rts\Domain\Risk\RiskAssessment;
use Rts\Domain\Risk\Signal;
use Rts\Domain\Risk\SignalDeriver;

/**
 * Gathers an order's facts, derives its signals, and scores it.
 *
 * The split matters: **this** class touches repositories, and the rules it
 * calls touch nothing. That is what keeps every risk rule testable by table
 * rather than by standing up a database, and what keeps a rule from quietly
 * growing a dependency on data nobody expected it to read.
 *
 * Callers no longer hand-write signals. They name an order.
 */
final class RiskAssessmentService
{
    /**
     * How long the platform waits before treating an unanswered *active* review
     * request as a signal (§6.6). One working day: long enough that a customer
     * who reads the SMS in the evening is not penalised for sleeping.
     */
    public const DEFAULT_REVIEW_WINDOW_MILLIS = 24 * 60 * 60 * 1000;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly CustomerRepository $customers,
        private readonly MessageRepository $messages,
        private readonly OrderService $orderService,
        private readonly SignalDeriver $deriver = new SignalDeriver(),
        private readonly ?ConversationRepository $conversations = null,
        private readonly ?ChangeRequestRepository $changes = null,
        private readonly ?ReviewTokenRepository $reviewTokens = null,
        private readonly ?ReviewSubmissionRepository $submissions = null,
        private readonly int $reviewWindowMillis = self::DEFAULT_REVIEW_WINDOW_MILLIS,
    ) {
    }

    /**
     * Derives the signals an order's own data supports.
     *
     * @return list<Signal>
     */
    public function deriveSignals(Order $order, int $nowMillis): array
    {
        return $this->deriver->derive($this->gather($order, $nowMillis));
    }

    /**
     * Derives, scores, and stores - the whole path from stored data to a level.
     *
     * `$pending` carries signals from an event still being processed, whose row
     * is not written yet. The inbound pipeline needs this: an intervention must
     * be filed at the risk level the customer's message **caused**, not the one
     * that preceded it, or a "wala ako bukas" that pushes an order to HIGH gets
     * queued as though nothing had happened.
     *
     * It is not double counting. The same signal is read from storage on every
     * later assessment; this only makes it visible to the one happening now.
     *
     * @param list<Signal> $pending
     */
    public function assess(Order $order, int $nowMillis, array $pending = []): RiskAssessment
    {
        return $this->orderService->rescore(
            $order,
            [...$this->deriveSignals($order, $nowMillis), ...$pending],
            $nowMillis,
        );
    }

    /**
     * Re-assesses the whole book.
     *
     * Risk is recalculated on every relevant event (§10.5.2); this is the
     * backstop for the signals that change with time alone - decay, and an
     * order ageing without confirmation - not a replacement for event-driven
     * scoring.
     *
     * @return array{assessed:int,atRisk:int}
     */
    public function assessAll(int $nowMillis, int $limit = 500): array
    {
        $assessed = 0;
        $atRisk = 0;

        foreach ($this->orders->all($limit) as $order) {
            $assessment = $this->assess($order, $nowMillis);
            $assessed++;
            if ($assessment->level->warrantsIntervention()) {
                $atRisk++;
            }
        }

        return ['assessed' => $assessed, 'atRisk' => $atRisk];
    }

    /**
     * Signals the customer's own replies produced (catalogue §11).
     *
     * Reads the reason code the **action policy** authorised on each classified
     * message, and drops anything that is not a known code rather than guessing
     * - an unmapped value here would put a reason in front of an operator that
     * nothing in the platform can explain.
     *
     * @return list<array{code:ReasonCode,atMillis:int,detail:string}>
     */
    private function inboundSignals(string $orderId): array
    {
        if ($this->conversations === null) {
            return [];
        }

        $signals = [];
        foreach ($this->conversations->riskSignalsForOrder($orderId) as $row) {
            $code = ReasonCode::tryFrom($row['code']);
            if ($code === null) {
                continue;
            }
            $signals[] = ['code' => $code, 'atMillis' => $row['atMillis'], 'detail' => $row['detail']];
        }

        return $signals;
    }

    /** Order-event type a staff member records when the customer confirms by call. */
    public const STAFF_CONFIRMATION_EVENT = 'CUSTOMER_CONFIRMED';

    /**
     * Confirmations a staff member recorded on the order's timeline - the
     * customer said yes on a call, or in a message that reached a person
     * rather than the classifier. Same signal as an SMS "yes", so the same
     * rules decide what it clears.
     *
     * @return list<array{code:ReasonCode,atMillis:int,detail:string}>
     */
    private function staffRecordedSignals(string $orderId): array
    {
        $signals = [];
        foreach ($this->orders->events($orderId, 200) as $event) {
            if ($event->type !== self::STAFF_CONFIRMATION_EVENT) {
                continue;
            }
            $signals[] = [
                'code' => ReasonCode::CUSTOMER_CONFIRMED_DETAILS,
                'atMillis' => $event->occurredAtMillis,
                'detail' => $event->detail,
            ];
        }

        return $signals;
    }

    /**
     * Corrections the customer has asked for that nobody has applied.
     *
     * `PENDING` and `APPROVED` both count: approving a change says a person
     * agreed with it, not that the parcel is now going to the right place. The
     * risk only lifts when the value is actually on the order.
     *
     * @return list<array{code:ReasonCode,atMillis:int,detail:string}>
     */
    private function pendingCorrections(string $orderId): array
    {
        if ($this->changes === null) {
            return [];
        }

        $pending = [];
        foreach ($this->changes->forOrder($orderId) as $request) {
            if ($request->status !== ChangeStatus::PENDING && $request->status !== ChangeStatus::APPROVED) {
                continue;
            }

            $code = match ($request->field) {
                ChangeField::ADDRESS_LINE,
                ChangeField::BARANGAY,
                ChangeField::CITY_MUNICIPALITY,
                ChangeField::PROVINCE => ReasonCode::ADDRESS_CORRECTION_PENDING,
                ChangeField::CONTACT_NUMBER => ReasonCode::CONTACT_CORRECTION_PENDING,
                ChangeField::RECIPIENT_NAME => ReasonCode::RECIPIENT_CORRECTION_PENDING,
                ChangeField::CANCELLATION => ReasonCode::CANCELLATION_REQUESTED,
                // An items change is a real ask with no reason code of its own
                // in §10.3. Inventing one would be inventing a signal; the
                // request still sits in the approval queue where it belongs.
                ChangeField::ITEMS => null,
            };

            if ($code === null) {
                continue;
            }

            $pending[] = [
                'code' => $code,
                'atMillis' => $request->createdAtMillis,
                'detail' => sprintf('%s: waiting to be applied', $request->field->label()),
            ];
        }

        return $pending;
    }

    /**
     * When a correction was actually applied to this order - not merely asked
     * for (CLAUDE.md §10.3).
     *
     * `APPLIED` and nothing else. A `PENDING` or even `APPROVED` request means
     * the fix has not landed, and the order is still heading to the old
     * address; saying otherwise would clear the pending signal while the
     * problem it describes is still true.
     */
    private function correctionAppliedAt(string $orderId): ?int
    {
        if ($this->changes === null) {
            return null;
        }

        // §10.3 says CORRECTION_APPLIED clears "the matching"
        // `*_CORRECTION_PENDING`. The scorer clears by reason code, which is
        // blunter than that: an applied barangay change would otherwise also
        // clear the phone correction still sitting in the queue, and the score
        // would say the order was fixed while it was not.
        //
        // So while **any** correction for this order is still outstanding, the
        // resolving signal is withheld. That errs toward showing risk rather
        // than hiding it, which is the direction the cost asymmetry demands: an
        // unnecessary flag costs an operator a glance, a hidden one costs a
        // parcel.
        if ($this->pendingCorrections($orderId) !== []) {
            return null;
        }

        $latest = null;
        foreach ($this->changes->forOrder($orderId) as $request) {
            if ($request->status !== ChangeStatus::APPLIED) {
                continue;
            }
            $at = $request->decidedAtMillis ?? $request->updatedAtMillis;
            $latest = $latest === null ? $at : max($latest, $at);
        }

        return $latest;
    }

    /**
     * Whether the platform actively asked for action and got none (§6.6).
     *
     * Four conditions, all required, and the first is the one that keeps the
     * model coherent:
     *
     *  1. The order is in `ORDER_REVIEW_REQUIRED`. **Silence on any other order
     *     is not a signal** - the awareness SMS tells the customer no action is
     *     needed, and penalising them for believing it would be incoherent,
     *     unfair, and would swamp the flagged population with satisfied
     *     customers who did exactly as they were told.
     *  2. A review token was actually issued, so a question really was asked.
     *  3. The window since it was issued has elapsed.
     *  4. No submission arrived.
     *
     * A customer reply by SMS also counts as an answer, and it clears this
     * signal through `CUSTOMER_CONFIRMED_DETAILS` / `ORDER_REVIEWED` rather
     * than here (§10.3's clears() table).
     */
    private function reviewWentUnanswered(Order $order, int $nowMillis): bool
    {
        if ($order->lifecycleState !== LifecycleState::ORDER_REVIEW_REQUIRED) {
            return false;
        }
        if ($this->reviewTokens === null || $this->submissions === null) {
            return false;
        }

        $askedAt = $this->reviewAskedAt($order->orderId);
        if ($askedAt === null) {
            return false;
        }
        if (($nowMillis - $askedAt) < $this->reviewWindowMillis) {
            return false;
        }

        return !$this->submissions->hasSubmissionForOrder($order->orderId);
    }

    /** When the platform first asked - the earliest token issued for this order. */
    private function reviewAskedAt(string $orderId): ?int
    {
        if ($this->reviewTokens === null) {
            return null;
        }

        $earliest = null;
        foreach ($this->reviewTokens->forOrder($orderId) as $token) {
            $earliest = $earliest === null
                ? $token->issuedAtMillis
                : min($earliest, $token->issuedAtMillis);
        }

        return $earliest;
    }

    private function gather(Order $order, int $nowMillis): OrderFacts
    {
        $customer = $this->customers->find($order->customerId);
        $failures = $this->orders->deliveryFailureHistory($order->orderId);
        $receipts = $this->messages->deliveryOutcomesForOrder($order->orderId);
        $applied = $this->correctionAppliedAt($order->orderId);

        $addressFindings = $order->addressFindings();
        $missingParts = $order->missingAddressParts();
        if ($missingParts === [] && AddressCheck::hasMissing($addressFindings)) {
            $missingParts = ['a real street line (it is placeholder text)'];
        }

        return new OrderFacts(
            lifecycleState: $order->lifecycleState,
            addressComplete: !AddressCheck::hasMissing($addressFindings),
            missingAddressParts: $missingParts,
            // A missing customer record is treated as an unusable number rather
            // than as a valid one. Failing closed here costs an operator a
            // glance; failing open sends a message into the void.
            phoneWellFormed: $customer?->hasWellFormedPhone() ?? false,
            deliveryReceiptFailed: $receipts['failed'],
            deliveryReceiptConfirmed: $receipts['confirmed'],
            failedDeliveryAttempts: $failures['count'],
            createdAtMillis: $order->createdAtMillis,
            nowMillis: $nowMillis,
            lastDeliveryFailureAtMillis: $failures['lastAtMillis'],
            deliveryConfirmedAtMillis: $receipts['confirmedAtMillis'],
            inboundSignals: [...$this->inboundSignals($order->orderId), ...$this->staffRecordedSignals($order->orderId)],
            pendingCorrections: $this->pendingCorrections($order->orderId),
            hasAppliedCorrection: $applied !== null,
            correctionAppliedAtMillis: $applied,
            activeReviewUnanswered: $this->reviewWentUnanswered($order, $nowMillis),
            reviewAskedAtMillis: $this->reviewAskedAt($order->orderId),
            unclearAddressDetails: AddressCheck::messages($addressFindings, 'unclear'),
        );
    }
}
