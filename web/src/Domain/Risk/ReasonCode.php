<?php

declare(strict_types=1);

namespace Rts\Domain\Risk;

/**
 * The signal catalogue (CLAUDE.md §10.3).
 *
 * Every one of these is a fact about **this order and this customer's own
 * behaviour**. None is a proxy for where someone lives or what they earn - the
 * fairness constraint in §10.3 rules out scoring by barangay or postcode, and
 * the way to keep that promise is to have no such signal to reach for.
 *
 * Two codes that used to exist are deliberately absent: REVIEW_LINK_UNOPENED
 * and REVIEW_REMINDER_IGNORED. The awareness SMS tells the customer no action
 * is needed (§6.3); scoring them for taking none would be incoherent, and would
 * bury genuinely at-risk orders under satisfied ones.
 */
enum ReasonCode: string
{
    // --- risk-increasing ---
    case NOT_CONFIRMED = 'NOT_CONFIRMED';
    case INVALID_PHONE = 'INVALID_PHONE';
    case INCOMPLETE_ADDRESS = 'INCOMPLETE_ADDRESS';
    case ADDRESS_CORRECTION_PENDING = 'ADDRESS_CORRECTION_PENDING';
    case CONTACT_CORRECTION_PENDING = 'CONTACT_CORRECTION_PENDING';
    case RECIPIENT_CORRECTION_PENDING = 'RECIPIENT_CORRECTION_PENDING';
    case ACTIVE_REVIEW_UNANSWERED = 'ACTIVE_REVIEW_UNANSWERED';
    case CANCELLATION_REQUESTED = 'CANCELLATION_REQUESTED';
    case DID_NOT_ORDER = 'DID_NOT_ORDER';
    case CUSTOMER_UNAVAILABLE = 'CUSTOMER_UNAVAILABLE';
    case DELIVERY_FAILED_ONCE = 'DELIVERY_FAILED_ONCE';
    case DELIVERY_FAILED_REPEAT = 'DELIVERY_FAILED_REPEAT';
    case COMMS_INDICATE_DIFFICULTY = 'COMMS_INDICATE_DIFFICULTY';
    case NO_RESPONSE_TO_CRITICAL = 'NO_RESPONSE_TO_CRITICAL';

    // --- risk-reducing (a model that only adds risk flags everything) ---
    case CUSTOMER_CONFIRMED_DETAILS = 'CUSTOMER_CONFIRMED_DETAILS';
    case ORDER_REVIEWED = 'ORDER_REVIEWED';
    case RESCHEDULE_CONFIRMED = 'RESCHEDULE_CONFIRMED';
    case CORRECTION_APPLIED = 'CORRECTION_APPLIED';
    case SMS_DELIVERED = 'SMS_DELIVERED';

    /**
     * Operator-facing text.
     *
     * Phrased so that accidental disclosure is neither harmful nor accusatory
     * (§10.5.4). "No confirmation yet", not "customer is unreliable".
     */
    public function explain(): string
    {
        return match ($this) {
            self::NOT_CONFIRMED => 'No confirmation of the order yet',
            self::INVALID_PHONE => 'The contact number could not be reached',
            self::INCOMPLETE_ADDRESS => 'The delivery address is missing details',
            self::ADDRESS_CORRECTION_PENDING => 'An address correction is waiting to be applied',
            self::CONTACT_CORRECTION_PENDING => 'A contact-number correction is waiting to be applied',
            self::RECIPIENT_CORRECTION_PENDING => 'A recipient correction is waiting to be applied',
            self::ACTIVE_REVIEW_UNANSWERED => 'We asked the customer something and have had no reply',
            self::CANCELLATION_REQUESTED => 'The customer asked to cancel',
            self::DID_NOT_ORDER => 'The customer says they did not place this order',
            self::CUSTOMER_UNAVAILABLE => 'The customer told us they will not be available',
            self::DELIVERY_FAILED_ONCE => 'One delivery attempt did not succeed',
            self::DELIVERY_FAILED_REPEAT => 'Two or more delivery attempts did not succeed',
            self::COMMS_INDICATE_DIFFICULTY => 'The customer mentioned a delivery difficulty',
            self::NO_RESPONSE_TO_CRITICAL => 'No reply to an important delivery message',
            self::CUSTOMER_CONFIRMED_DETAILS => 'The customer confirmed the details by SMS',
            self::ORDER_REVIEWED => 'The customer confirmed the details on the form',
            self::RESCHEDULE_CONFIRMED => 'A workable delivery time was agreed',
            self::CORRECTION_APPLIED => 'The requested correction has been applied',
            self::SMS_DELIVERED => 'A message reached the handset',
        };
    }

    /** Which signals this one cancels outright (§10.5.6 - resolved, not offset). */
    public function clears(): array
    {
        return match ($this) {
            self::CUSTOMER_CONFIRMED_DETAILS => [self::NOT_CONFIRMED],
            self::ORDER_REVIEWED => [self::NOT_CONFIRMED, self::ACTIVE_REVIEW_UNANSWERED],
            self::RESCHEDULE_CONFIRMED => [self::CUSTOMER_UNAVAILABLE],
            self::CORRECTION_APPLIED => [
                self::ADDRESS_CORRECTION_PENDING,
                self::CONTACT_CORRECTION_PENDING,
                self::RECIPIENT_CORRECTION_PENDING,
            ],
            self::SMS_DELIVERED => [self::INVALID_PHONE],
            default => [],
        };
    }

    public function isRiskReducing(): bool
    {
        return $this->clears() !== [];
    }
}
