<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

use Rts\Domain\Risk\ReasonCode;

/**
 * What a customer's reply appears to want (INBOUND_SMS_INTENT_CATALOG.md §2).
 *
 * Exactly the fourteen customer intents and two meta-intents the catalogue
 * lists. `READY_TO_RECEIVE` and `DELIVERY_PROBLEM` are deliberately absent -
 * §2.3 records them as deferred for a later tuning pass, and adding either here
 * would settle that decision by writing code.
 *
 * **An intent is a description, never a permission.** Nothing on this enum
 * authorises anything; the action policy decides, separately, with the order's
 * state in hand (§10).
 */
enum Intent: string
{
    // --- customer intents (§2.1) ---
    case ORDER_INFORMATION_CORRECT = 'ORDER_INFORMATION_CORRECT';
    case ADDRESS_CORRECTION = 'ADDRESS_CORRECTION';
    case PHONE_CORRECTION = 'PHONE_CORRECTION';
    case RECIPIENT_CORRECTION = 'RECIPIENT_CORRECTION';
    case CANCELLATION_REQUEST = 'CANCELLATION_REQUEST';
    case ORDER_STATUS = 'ORDER_STATUS';
    case TRACKING_REQUEST = 'TRACKING_REQUEST';
    case CUSTOMER_UNAVAILABLE = 'CUSTOMER_UNAVAILABLE';
    case DELIVERY_SCHEDULING = 'DELIVERY_SCHEDULING';
    case CALL_REQUEST = 'CALL_REQUEST';
    case DID_NOT_ORDER = 'DID_NOT_ORDER';
    case OPT_OUT = 'OPT_OUT';
    case GENERAL_QUESTION = 'GENERAL_QUESTION';
    case OTHER = 'OTHER';

    // --- meta-intents (§2.2) ---
    /** We did not understand. A rising rate means the dictionaries need work. */
    case UNKNOWN = 'UNKNOWN';
    /** We understood, and a person must decide. A different queue, a different signal. */
    case NEEDS_HUMAN_REVIEW = 'NEEDS_HUMAN_REVIEW';

    /**
     * Conflict-resolution rank (§6.1). Lower wins.
     *
     * The ordering is biased toward the cheaper error. Reading a confirmation
     * as a correction costs one staff review; reading a correction as a
     * confirmation ships a parcel to an address the customer already told us
     * was wrong.
     */
    public function rank(): int
    {
        return match ($this) {
            self::OPT_OUT => 1,
            self::DID_NOT_ORDER => 2,
            self::CANCELLATION_REQUEST => 3,
            self::ADDRESS_CORRECTION, self::PHONE_CORRECTION, self::RECIPIENT_CORRECTION => 4,
            self::CUSTOMER_UNAVAILABLE, self::DELIVERY_SCHEDULING, self::CALL_REQUEST => 5,
            self::ORDER_STATUS, self::TRACKING_REQUEST => 6,
            self::ORDER_INFORMATION_CORRECT => 7,
            self::GENERAL_QUESTION, self::OTHER => 8,
            // Meta-intents rank last: they are what is left when nothing else
            // resolved, never something that outranks a real match.
            self::NEEDS_HUMAN_REVIEW => 9,
            self::UNKNOWN => 10,
        };
    }

    /**
     * The two Layer 0 safety overrides (§4, §5.10, §5.11).
     *
     * These are the intents where being late or wrong costs most: one is a
     * compliance breach, the other a guaranteed return. They must resolve with
     * no AI available at all, and nothing may override them.
     */
    public function isLayerZero(): bool
    {
        return $this === self::OPT_OUT || $this === self::DID_NOT_ORDER;
    }

    /**
     * High-stakes intents route to a human **regardless of confidence** (§8).
     *
     * High confidence justifies urgency, never autonomy.
     */
    public function isHighStakes(): bool
    {
        return match ($this) {
            self::DID_NOT_ORDER,
            self::CANCELLATION_REQUEST,
            self::ADDRESS_CORRECTION,
            self::PHONE_CORRECTION,
            self::RECIPIENT_CORRECTION => true,
            default => false,
        };
    }

    /** True for the two meta-intents, which permit no automated action at all. */
    public function isMeta(): bool
    {
        return $this === self::UNKNOWN || $this === self::NEEDS_HUMAN_REVIEW;
    }

    public function isCorrection(): bool
    {
        return match ($this) {
            self::ADDRESS_CORRECTION, self::PHONE_CORRECTION, self::RECIPIENT_CORRECTION => true,
            default => false,
        };
    }

    /**
     * The risk reason code this intent contributes (catalogue §11).
     *
     * `null` means the intent is neutral - engagement, not risk. `OPT_OUT` is
     * null on purpose and it is the most important null here: withdrawing
     * consent to messaging says nothing about willingness to accept the parcel,
     * and scoring it would penalise a customer for exercising a right.
     */
    public function reasonCode(): ?ReasonCode
    {
        return match ($this) {
            self::DID_NOT_ORDER => ReasonCode::DID_NOT_ORDER,
            self::CANCELLATION_REQUEST => ReasonCode::CANCELLATION_REQUESTED,
            self::CUSTOMER_UNAVAILABLE => ReasonCode::CUSTOMER_UNAVAILABLE,
            self::ADDRESS_CORRECTION => ReasonCode::ADDRESS_CORRECTION_PENDING,
            self::PHONE_CORRECTION => ReasonCode::CONTACT_CORRECTION_PENDING,
            self::RECIPIENT_CORRECTION => ReasonCode::RECIPIENT_CORRECTION_PENDING,
            self::ORDER_INFORMATION_CORRECT => ReasonCode::CUSTOMER_CONFIRMED_DETAILS,
            default => null,
        };
    }

    /** Operator-facing text. */
    public function describe(): string
    {
        return match ($this) {
            self::ORDER_INFORMATION_CORRECT => 'Customer says the details are correct',
            self::ADDRESS_CORRECTION => 'Customer says the address is wrong',
            self::PHONE_CORRECTION => 'Customer says the contact number is wrong',
            self::RECIPIENT_CORRECTION => 'Customer says the recipient is wrong',
            self::CANCELLATION_REQUEST => 'Customer asked to cancel',
            self::ORDER_STATUS => 'Customer is asking where the order is',
            self::TRACKING_REQUEST => 'Customer is asking for tracking details',
            self::CUSTOMER_UNAVAILABLE => 'Customer will not be there to receive it',
            self::DELIVERY_SCHEDULING => 'Customer is proposing a delivery time',
            self::CALL_REQUEST => 'Customer asked to be phoned',
            self::DID_NOT_ORDER => 'Customer denies placing this order',
            self::OPT_OUT => 'Customer withdrew consent to messaging',
            self::GENERAL_QUESTION => 'Customer asked a question needing a person',
            self::OTHER => 'Understood; no action implied',
            self::UNKNOWN => 'Not understood',
            self::NEEDS_HUMAN_REVIEW => 'Understood, but not safe to act on',
        };
    }

    public static function parse(?string $value): ?self
    {
        return self::tryFrom((string) $value);
    }
}
