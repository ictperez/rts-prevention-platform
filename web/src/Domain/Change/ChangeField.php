<?php

declare(strict_types=1);

namespace Rts\Domain\Change;

/**
 * What a customer may ask to change (CLAUDE.md §6.4, §6.5).
 *
 * Exactly the four the specification names - address, contact number,
 * recipient, items - plus cancellation, which §6.4 lists as a request the form
 * must accept. Nothing else is here, because a field the enum cannot name is a
 * field the form cannot change.
 */
enum ChangeField: string
{
    /** House/unit and street - the detail-level part of an address. */
    case ADDRESS_LINE = 'ADDRESS_LINE';
    case BARANGAY = 'BARANGAY';
    case CITY_MUNICIPALITY = 'CITY_MUNICIPALITY';
    case PROVINCE = 'PROVINCE';
    case CONTACT_NUMBER = 'CONTACT_NUMBER';
    case RECIPIENT_NAME = 'RECIPIENT_NAME';
    case ITEMS = 'ITEMS';
    case CANCELLATION = 'CANCELLATION';

    /**
     * How §6.5 says this correction is handled by default.
     *
     * `AI_SAFE` marks a field as *eligible* for AI safe-correction **later**
     * (§6.5: "Eligible for AI safe-correction later"). It is a classification,
     * not a permission: the AI tool surface does not exist, `AI_ALLOW_ACTIONS`
     * defaults closed, and §18.4.3 makes "safe correction" a whitelist a human
     * configures rather than a judgement anything makes at runtime. **Nothing
     * in this slice is approved automatically.**
     */
    public function defaultRoute(): ReviewRoute
    {
        return match ($this) {
            // Low blast radius, high RTS value: a landmark, a unit number, a
            // spelling. It does not move the parcel to a different zone.
            self::ADDRESS_LINE => ReviewRoute::AI_SAFE,
            // A different barangay, city or province changes the shipping zone,
            // the cost, and possibly the courier.
            default => ReviewRoute::HUMAN,
        };
    }

    /**
     * Queue priority. Cancellation is highest: it prevents a certain return,
     * and every hour it waits is an hour closer to a parcel being packed.
     */
    public function priority(): string
    {
        return match ($this) {
            self::CANCELLATION => 'URGENT',
            self::BARANGAY, self::CITY_MUNICIPALITY, self::PROVINCE, self::ITEMS => 'HIGH',
            default => 'NORMAL',
        };
    }

    /** True where the change alters the address the parcel is going to. */
    public function isAddressComponent(): bool
    {
        return match ($this) {
            self::ADDRESS_LINE, self::BARANGAY, self::CITY_MUNICIPALITY, self::PROVINCE => true,
            default => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::ADDRESS_LINE => 'House / unit and street',
            self::BARANGAY => 'Barangay',
            self::CITY_MUNICIPALITY => 'City or municipality',
            self::PROVINCE => 'Province',
            self::CONTACT_NUMBER => 'Contact number',
            self::RECIPIENT_NAME => 'Who will receive it',
            self::ITEMS => 'Items or quantity',
            self::CANCELLATION => 'Cancellation',
        };
    }

    public static function parse(?string $value): ?self
    {
        return self::tryFrom((string) $value);
    }
}
