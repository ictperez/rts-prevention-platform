<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

use Rts\Domain\Order\LifecycleState;

/**
 * Template categories (CLAUDE.md §7.2).
 *
 * Each exists to prevent a specific way an order comes back. That column is not
 * decoration: §2 requires every feature to answer "how does this stop an order
 * becoming RTS?", and a category that cannot answer it should not be sent.
 */
enum TemplateCategory: string
{
    case ORDER_CONFIRMATION = 'ORDER_CONFIRMATION';
    case ORDER_REVIEW = 'ORDER_REVIEW';
    /**
     * Asks the customer to confirm only the delivery address (owner,
     * 2026-12-15), for orders whose address looks hard to find. Sent by staff
     * from the order page; never by an automation.
     */
    case ADDRESS_CHECK = 'ADDRESS_CHECK';
    case ORDER_REVIEW_REMINDER = 'ORDER_REVIEW_REMINDER';
    case ORDER_PROCESSING = 'ORDER_PROCESSING';
    case ORDER_PACKED = 'ORDER_PACKED';
    case COURIER_RECEIVED = 'COURIER_RECEIVED';
    case IN_TRANSIT = 'IN_TRANSIT';
    case OUT_FOR_DELIVERY = 'OUT_FOR_DELIVERY';
    case DELIVERY_FAILED = 'DELIVERY_FAILED';
    case RTS_WARNING = 'RTS_WARNING';
    case DELIVERED = 'DELIVERED';
    case ORDER_CANCELLED = 'ORDER_CANCELLED';
    /**
     * A text staff wrote on the SMS templates screen (owner, 2026-12-15).
     * Never picked by category: only an automation that names the template
     * sends it, so a new text cannot take the place of a built-in one.
     */
    case CUSTOM = 'CUSTOM';

    /** Why this message is worth a customer's attention and the seller's money. */
    public function rtsPurpose(): string
    {
        return match ($this) {
            self::ORDER_CONFIRMATION => 'Awareness without requiring a click; catches "I did not order this" early',
            self::ORDER_REVIEW => 'Asks for the specific thing the platform needs - an exception path, not the default',
            self::ADDRESS_CHECK => 'Confirms an address a rider may not find, while it can still be fixed before the parcel ships',
            self::ORDER_REVIEW_REMINDER => 'Recovers orders where the platform asked a question and got no answer',
            self::ORDER_PROCESSING => 'Sets expectations; the last easy cancellation point',
            self::ORDER_PACKED => 'Commitment reinforcement',
            self::COURIER_RECEIVED => 'Introduces the courier and tracking; prevents "unknown parcel" refusals',
            self::IN_TRANSIT => 'Arrival window awareness',
            self::OUT_FOR_DELIVERY => 'The highest-value coordination message - be available, prepare payment',
            self::DELIVERY_FAILED => 'Recovery - reschedule before attempts run out',
            self::RTS_WARNING => 'Last-chance intervention',
            self::DELIVERED => 'Closure, dispute reduction',
            self::ORDER_CANCELLED => 'Closure: the customer is not left expecting a parcel, and a rider is not sent to a door that will refuse it',
            self::CUSTOM => 'Written by staff; sent only by an automation that names it',
        };
    }

    /**
     * The lifecycle state that fires this category (§7.2).
     *
     * `ORDER_REVIEW_REMINDER` has no state of its own - it fires when a review
     * window elapses on an order that was actually asked something (§6.6).
     */
    public function firesAt(): ?LifecycleState
    {
        return match ($this) {
            self::ORDER_CONFIRMATION => LifecycleState::ORDER_CREATED,
            self::ORDER_REVIEW => LifecycleState::ORDER_REVIEW_REQUIRED,
            self::ORDER_PROCESSING => LifecycleState::ORDER_PROCESSING,
            self::ORDER_PACKED => LifecycleState::ORDER_PACKED,
            self::COURIER_RECEIVED => LifecycleState::COURIER_HANDOVER,
            self::IN_TRANSIT => LifecycleState::IN_TRANSIT,
            self::OUT_FOR_DELIVERY => LifecycleState::OUT_FOR_DELIVERY,
            self::DELIVERY_FAILED => LifecycleState::DELIVERY_FAILED,
            self::DELIVERED => LifecycleState::DELIVERED,
            self::ORDER_CANCELLED => LifecycleState::ORDER_CANCELLED,
            self::ORDER_REVIEW_REMINDER, self::RTS_WARNING, self::CUSTOM, self::ADDRESS_CHECK => null,
        };
    }

    /**
     * The button that sends a text of this category, for the texts a person
     * sends with a button of their own (and its own limits), or null for a
     * text an automation or "Send a saved text" sends.
     */
    public function sentByButton(): ?string
    {
        return match ($this) {
            self::ORDER_REVIEW => 'Ask customer to confirm',
            self::ADDRESS_CHECK => 'Ask customer to confirm the address',
            default => null,
        };
    }
}
