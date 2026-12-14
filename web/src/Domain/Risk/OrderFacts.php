<?php

declare(strict_types=1);

namespace Rts\Domain\Risk;

use Rts\Domain\Order\LifecycleState;

/**
 * Everything the derivation rules are allowed to look at.
 *
 * A single flat input, gathered once by an adapter, so the rules themselves
 * stay pure: same facts in, same signals out, no repository reachable from
 * inside a rule. It is also the honest boundary of the slice - if a fact is not
 * on this object, no rule can accidentally depend on it.
 *
 * Nothing here describes where the customer lives beyond whether the address is
 * complete. There is no barangay-level statistic, no postcode history, no
 * customer segment. The fairness constraint in §10.3 is kept by having nothing
 * to reach for.
 */
final readonly class OrderFacts
{
    /**
     * @param bool $addressComplete every required component present
     * @param list<string> $missingAddressParts named for the operator, not scored
     * @param bool $phoneWellFormed passes E.164 PH validation
     * @param bool $deliveryReceiptFailed a receipt reported the handset unreachable
     * @param bool $deliveryReceiptConfirmed a receipt confirmed the handset received a message
     * @param int $failedDeliveryAttempts counted from the order's own timeline
     * @param int $createdAtMillis when the order was placed
     * @param int $nowMillis evaluation time - a parameter, never the ambient clock
     * @param bool $hasAppliedCorrection a change request reached APPLIED - the
     *        correction is on the order, not merely asked for
     * @param bool $activeReviewUnanswered the platform entered
     *        ORDER_REVIEW_REQUIRED, issued a token, the window elapsed, and the
     *        customer neither opened the form nor replied
     * @param list<array{code:ReasonCode,atMillis:int,detail:string}> $pendingCorrections
     *        corrections the customer has asked for and nobody has applied yet
     * @param list<array{code:ReasonCode,atMillis:int,detail:string}> $inboundSignals
     *        signals the customer's own replies produced, already classified.
     *        They arrive pre-formed rather than as raw text because
     *        classification is a separate pure step (catalogue §10) - a rule in
     *        here that read message bodies would be a second, unaudited
     *        classifier.
     */
    public function __construct(
        public LifecycleState $lifecycleState,
        public bool $addressComplete,
        public array $missingAddressParts,
        public bool $phoneWellFormed,
        public bool $deliveryReceiptFailed,
        public bool $deliveryReceiptConfirmed,
        public int $failedDeliveryAttempts,
        public int $createdAtMillis,
        public int $nowMillis,
        public ?int $lastDeliveryFailureAtMillis = null,
        public ?int $deliveryConfirmedAtMillis = null,
        public array $inboundSignals = [],
        public array $pendingCorrections = [],
        public bool $hasAppliedCorrection = false,
        public ?int $correctionAppliedAtMillis = null,
        public bool $activeReviewUnanswered = false,
        public ?int $reviewAskedAtMillis = null,
        /** @var list<string> what makes a complete address hard to find (AddressCheck) */
        public array $unclearAddressDetails = [],
    ) {
    }
}
