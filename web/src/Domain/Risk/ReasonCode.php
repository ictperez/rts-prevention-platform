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
    case ADDRESS_UNCLEAR = 'ADDRESS_UNCLEAR';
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
            self::ADDRESS_UNCLEAR => 'The address may be hard for a rider to find',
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
            self::CUSTOMER_CONFIRMED_DETAILS => 'The customer confirmed the order',
            self::ORDER_REVIEWED => 'The customer confirmed the details on the form',
            self::RESCHEDULE_CONFIRMED => 'A workable delivery time was agreed',
            self::CORRECTION_APPLIED => 'The requested correction has been applied',
            self::SMS_DELIVERED => 'A message reached the handset',
        };
    }

    /**
     * What a person working the order should do about this signal, in plain
     * words. Shown on the order screen under "What to do next". Empty for the
     * risk-reducing signals: there is nothing to do about good news.
     *
     * The platform never writes to Pancake (PANCAKE_ALLOW_WRITES is closed),
     * so a step that changes the order says to do it in Pancake.
     */
    public function nextStep(bool $shipped = false): string
    {
        // Once the parcel is with J&T there is nothing to cancel or hold in
        // Pancake: the step is with the customer and the courier (owner's
        // feedback, 2026-12-21).
        if ($shipped) {
            $afterShipping = match ($this) {
                self::CANCELLATION_REQUESTED => 'It has shipped: call the customer, then ask J&T to stop the delivery and return it.',
                self::DID_NOT_ORDER => 'It has shipped: ask J&T to stop the delivery and return it.',
                self::ADDRESS_CORRECTION_PENDING => 'It has shipped: decide on the new address in Corrections and tell J&T.',
                default => null,
            };
            if ($afterShipping !== null) {
                return $afterShipping;
            }
        }

        return match ($this) {
            self::NOT_CONFIRMED => 'Ask the customer to confirm the order.',
            self::INVALID_PHONE => 'Call the number. If it is wrong, fix it in Pancake.',
            self::INCOMPLETE_ADDRESS => 'Ask the customer for the missing part of the address, then fix it in Pancake.',
            self::ADDRESS_UNCLEAR => 'Ask the customer to confirm the address.',
            self::ADDRESS_CORRECTION_PENDING => 'Decide on the new address in Corrections before it ships.',
            self::CONTACT_CORRECTION_PENDING => 'Decide on the new contact number in Corrections.',
            self::RECIPIENT_CORRECTION_PENDING => 'Decide on the new recipient in Corrections.',
            self::ACTIVE_REVIEW_UNANSWERED => 'Call the customer: they did not answer our text.',
            self::CANCELLATION_REQUESTED => 'Cancel the order in Pancake POS before it ships.',
            self::DID_NOT_ORDER => 'Do not ship. Cancel the order in Pancake POS.',
            self::CUSTOMER_UNAVAILABLE => 'Agree a delivery day with the customer and tell J&T.',
            self::DELIVERY_FAILED_ONCE => 'Contact the customer today, before the next delivery attempt.',
            self::DELIVERY_FAILED_REPEAT => 'Call the customer now: last chance before it comes back.',
            self::COMMS_INDICATE_DIFFICULTY => 'Read the customer\'s message and reply.',
            self::NO_RESPONSE_TO_CRITICAL => 'Call the customer: they did not answer a delivery text.',
            default => '',
        };
    }

    /**
     * The order-page action that does this step, if there is one: "ask" with
     * what to ask ("order" or "address"), "changes" or "messages".
     */
    public function stepAction(): ?string
    {
        return match ($this) {
            self::NOT_CONFIRMED, self::ACTIVE_REVIEW_UNANSWERED, self::NO_RESPONSE_TO_CRITICAL => 'ask:order',
            self::INCOMPLETE_ADDRESS, self::ADDRESS_UNCLEAR => 'ask:address',
            self::ADDRESS_CORRECTION_PENDING, self::CONTACT_CORRECTION_PENDING, self::RECIPIENT_CORRECTION_PENDING => 'changes',
            self::COMMS_INDICATE_DIFFICULTY, self::CUSTOMER_UNAVAILABLE => 'messages',
            default => null,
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

    /**
     * Signals this one clears **only if they were observed before it**.
     *
     * A customer who confirms the order, by SMS reply or to staff on a call,
     * has answered every question the platform had up to that moment: the
     * address looked unclear, a text bounced, a delivery attempt failed. The
     * owner's rule (2026-12-14): a confirmation brings the risk back to NONE.
     *
     * Time-ordered on purpose. A delivery failure *after* the confirmation is
     * news, and it raises the risk again. And some things a "yes" never
     * answers, so they are not on this list: a customer who said they did not
     * order or asked to cancel needs a person to decide which message to
     * believe; a correction stays pending until it is applied; and an address
     * with a required part missing is still missing that part.
     *
     * @return list<self>
     */
    public function clearsIfObservedBefore(): array
    {
        return match ($this) {
            self::CUSTOMER_CONFIRMED_DETAILS => [
                self::ADDRESS_UNCLEAR,
                self::INVALID_PHONE,
                self::ACTIVE_REVIEW_UNANSWERED,
                self::NO_RESPONSE_TO_CRITICAL,
                self::CUSTOMER_UNAVAILABLE,
                self::COMMS_INDICATE_DIFFICULTY,
                self::DELIVERY_FAILED_ONCE,
                self::DELIVERY_FAILED_REPEAT,
            ],
            default => [],
        };
    }

    public function isRiskReducing(): bool
    {
        return $this->clears() !== [];
    }
}
