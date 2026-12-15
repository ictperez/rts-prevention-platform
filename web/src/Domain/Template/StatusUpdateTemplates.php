<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * The status-update texts the owner asked for on 2026-12-14: one each when an
 * order is confirmed, packed, handed to the courier and delivered, in Taglish.
 *
 * Each is a default stored as data on `install`, then edited as data; none is a
 * hard-coded message (§7.1). Each answers §2's question in its own way:
 *
 *  - **Confirmed / being prepared** (`ORDER_PROCESSING`): sets expectations
 *    while a change is still cheap, and keeps the reply channel in view.
 *  - **Packed** (`ORDER_PACKED`): commitment reinforcement, and the first
 *    reminder of the cash due at the door.
 *  - **Shipped** (`COURIER_RECEIVED`): names the courier and the tracking
 *    number, so the parcel is not refused at the door as unknown - the biggest
 *    lever after the awareness message.
 *  - **Delivered** (`DELIVERED`): closure, fewer disputes.
 *  - **Cancelled** (`ORDER_CANCELLED`, D7, owner 2026-12-14): the last text
 *    an order gets. The customer is not left expecting a parcel, and the
 *    owner's wording invites them to order again by replying - no link, as
 *    for every text. That sentence is the one part of any text here that
 *    looks forward to a future purchase; whether it changes how the message
 *    is classified under Philippine rules is for the §13 review before
 *    customers are reached.
 *
 * Shared rules, as for the awareness message (§7.4): the brand leads the body,
 * because the SIM's number carries no sender ID; cancellation is not
 * advertised (the cancelled text confirms a cancellation that already
 * happened; it does not suggest one); GSM-7 characters only (no peso sign), so a text stays one or two
 * segments rather than tripling in UCS-2. None of them asks a question, so
 * none declares a reply context: a "yes" after one of these is not read as
 * agreement to anything.
 */
final class StatusUpdateTemplates
{
    // Owner, 2026-12-15: only the first text and the shipped text are on.
    // The others ship off; an administrator switches one on on its screen.

    public const PROCESSING = 'tpl_order_processing_fil_ph';
    public const PACKED = 'tpl_order_packed_fil_ph';
    public const COURIER_RECEIVED = 'tpl_courier_received_fil_ph';
    public const DELIVERED = 'tpl_delivered_fil_ph';
    public const CANCELLED = 'tpl_order_cancelled_fil_ph';

    /**
     * The shipped text. The owner (2026-12-14): after Shipped the next update
     * comes from J&T's own text, not from this platform - so it says so.
     */
    public const COURIER_RECEIVED_BODY = '{{store_name}}: Hello {{customer_name}}, naipadala na po ang inyong order '
        . '{{order_number}} sa J&T Express. Tracking number: {{tracking_number}}. Pakihanda po ang {{total_payable}} '
        . 'at sagutin ang tawag ng rider. Ang J&T na po ang magte-text ng susunod na update. Salamat po.';

    /**
     * Earlier default wordings, each with the template that replaced it.
     * `install` rewords a stored template only when its body is exactly one of
     * these - an unedited default. An administrator's edit is never touched.
     *
     * @var array<string,string> old body => template id
     */
    public const SUPERSEDED = [
        // Shipped, before "wait for J&T's text" (2026-12-14).
        '{{store_name}}: Hi {{customer_name}}, naipadala na po ang order {{order_number}} via J&T, '
            . 'tracking no. {{tracking_number}}. Pakihanda po ang {{total_payable}} '
            . 'at sagutin ang tawag ng rider. Salamat po!' => self::COURIER_RECEIVED,
        // Cancelled, when it named a website (release cd360e7).
        self::CANCELLED_BODY_WITH_WEBSITE => self::CANCELLED,
        // The first wordings, before the owner asked for texts "more
        // professional but still friendly to all ages" (2026-12-15).
        '{{store_name}}: Hi {{customer_name}}, naipadala na po ang order {{order_number}} via J&T, '
            . 'tracking no. {{tracking_number}}. Pakihanda po ang {{total_payable}} '
            . 'at sagutin ang tawag ng rider. Hintayin lang po ang text ng J&T para sa susunod na update. Salamat po!' => self::COURIER_RECEIVED,
        '{{store_name}}: Hi {{customer_name}}, confirmed na po ang order {{order_number}} '
            . 'at inihahanda na namin. Mag-reply lang po dito kung may kailangang baguhin.' => self::PROCESSING,
        '{{store_name}}: Hi {{customer_name}}, naka-pack na po ang order {{order_number}} '
            . 'at hinihintay na lang ang courier. Pakihanda po ang {{total_payable}} pagdating.' => self::PACKED,
        '{{store_name}}: Hi {{customer_name}}, na-deliver na po ang order {{order_number}}. '
            . 'Salamat po sa pagbili! May tanong? Mag-reply lang po dito.' => self::DELIVERED,
        '{{store_name}}: Hi {{customer_name}}, na-cancel na po ang order {{order_number}}. '
            . 'Kung magbago ang isip ninyo o gusto ninyong umorder ulit, mag-reply lang po dito. '
            . 'Salamat po!' => self::CANCELLED,
        '{{store_name}}: Hi {{customer_name}}, paki-confirm lang po ang order {{order_number}}: '
            . '{{item_summary}}, {{total_payable}} babayaran pagdating, ipapadala sa {{full_address}}. '
            . 'Kung tama po lahat, mag-reply lang ng OO o YES. Kung may mali, i-reply po ang tamang detalye. Salamat po!' => self::CONFIRMATION_REQUEST,
    ];

    /**
     * The first cancelled wording (release cd360e7, 2026-12-14), which named
     * the shop website. Replaced the same day: no links in texts. Kept only so
     * `install` can recognise an unedited copy and reword it.
     */
    public const CANCELLED_BODY_WITH_WEBSITE = '{{store_name}}: Hi {{customer_name}}, na-cancel na po ang order {{order_number}}. '
        . 'Kung magbago ang isip ninyo o gusto ninyong umorder ulit, bisitahin lang po ang '
        . '{{website}}. Salamat po!';

    /**
     * Every built-in status text, both wordings: Tagalog first, then the
     * English one for customers in the Visayas and Mindanao (owner,
     * 2026-12-15). The English wording of a text shares its name and its
     * on/off state.
     *
     * @return list<SmsTemplate>
     */
    public static function all(int $nowMillis): array
    {
        $tagalog = [
            self::processing($nowMillis),
            self::packed($nowMillis),
            self::courierReceived($nowMillis),
            self::delivered($nowMillis),
            self::cancelled($nowMillis),
            self::confirmationRequest($nowMillis),
            self::addressCheck($nowMillis),
        ];

        return array_merge($tagalog, array_map(self::english(...), $tagalog));
    }

    /**
     * The English wordings, as plain and polite as the Tagalog ones and no
     * longer in SMS parts. Keyed by the Tagalog template id.
     */
    public const ENGLISH_BODIES = [
        self::PROCESSING => '{{store_name}}: Hello {{customer_name}}, your order {{order_number}} is confirmed '
            . 'and we are now preparing it. If you need to change anything, just reply here.',
        self::PACKED => '{{store_name}}: Hello {{customer_name}}, your order {{order_number}} is packed '
            . 'and waiting for the courier. Please prepare {{total_payable}} for payment on delivery.',
        self::COURIER_RECEIVED => '{{store_name}}: Hello {{customer_name}}, your order {{order_number}} has been shipped '
            . 'with J&T Express. Tracking number: {{tracking_number}}. Please prepare {{total_payable}} '
            . 'and answer the rider\'s call. J&T will text you the next update. Thank you.',
        self::DELIVERED => '{{store_name}}: Hello {{customer_name}}, your order {{order_number}} has been delivered. '
            . 'Thank you very much for your purchase! For questions, just reply here.',
        self::CANCELLED => '{{store_name}}: Hello {{customer_name}}, your order {{order_number}} has been cancelled. '
            . 'If you would like to order again, just reply here. Thank you.',
        self::CONFIRMATION_REQUEST => '{{store_name}}: Hello {{customer_name}}, please confirm your order {{order_number}}: '
            . '{{item_summary}}, {{total_payable}} to pay on delivery, to be delivered to {{full_address}}. '
            . 'If everything is correct, reply YES. If something is wrong, reply with the correct details. Thank you.',
        self::ADDRESS_CHECK => self::ADDRESS_CHECK_ENGLISH,
    ];

    public static function english(SmsTemplate $tagalog): SmsTemplate
    {
        return new SmsTemplate(
            TextLanguage::idFor(TextLanguage::groupOf($tagalog->templateId), TextLanguage::ENGLISH),
            $tagalog->category, $tagalog->name, $tagalog->description, TextLanguage::ENGLISH,
            self::ENGLISH_BODIES[$tagalog->templateId], $tagalog->variables, $tagalog->messageClass,
            $tagalog->expectedReplyContext, $tagalog->enabled, $tagalog->maxLength, 1,
            $tagalog->createdAtMillis, $tagalog->updatedAtMillis, 'system',
        );
    }

    public const CONFIRMATION_REQUEST = 'tpl_order_review_fil_ph';

    /**
     * The text staff send from an order or a conversation to ask the customer
     * to confirm (owner, 2026-12-14). It declares ORDER_DETAILS_CONFIRMATION,
     * which is what lets an "OO" or "YES" back be read as a confirmation, and
     * a confirmation brings the order's risk back to NONE.
     *
     * Never sent by an automation: it is a person's decision, for an order a
     * person looked at. The full street line is shown, because the address is
     * usually the thing being checked.
     */
    public static function confirmationRequest(int $nowMillis): SmsTemplate
    {
        return new SmsTemplate(
            templateId: self::CONFIRMATION_REQUEST,
            category: TemplateCategory::ORDER_REVIEW,
            name: 'Confirmation request (sent by staff)',
            description: 'Sent when a staff member presses "Ask customer to confirm". A reply of OO or YES confirms the order and clears its risk.',
            language: 'fil-PH',
            body: '{{store_name}}: Hello {{customer_name}}, pakikumpirma po ang inyong order {{order_number}}: '
                . '{{item_summary}}, {{total_payable}} na babayaran pagdating, ihahatid sa {{full_address}}. '
                . 'Kung tama po ang lahat, mag-reply ng OO o YES. Kung may mali, i-reply po ang tamang detalye. Salamat po.',
            variables: [
                TemplateVariable::required('store_name', 'The store name, first in the text: customers see only a mobile number, not a sender name'),
                TemplateVariable::required('customer_name', 'So the customer knows it is for them'),
                TemplateVariable::required('order_number', 'The order number the customer knows'),
                TemplateVariable::required('item_summary', 'First item and how many more'),
                TemplateVariable::required('total_payable', 'Cash due at the door, with currency'),
                TemplateVariable::required('full_address', 'Street line, barangay, city and province'),
            ],
            messageClass: MessageClass::TRANSACTIONAL,
            expectedReplyContext: ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION,
            // On: it goes only when a person presses the button, so "off"
            // would only make the button fail (owner, 2026-12-15).
            enabled: true,
            maxLength: 480,
            version: 1,
            createdAtMillis: $nowMillis,
            updatedAtMillis: $nowMillis,
            updatedBy: 'system',
        );
    }

    public const ADDRESS_CHECK = 'tpl_address_check_fil_ph';

    public const ADDRESS_CHECK_ENGLISH = '{{store_name}}: Hello {{customer_name}}, please confirm the address of your order '
        . '{{order_number}}: {{full_address}}. If it is correct, reply YES. If something is missing or wrong, '
        . 'reply with the complete address and a landmark. Thank you.';

    /**
     * The address check (owner, 2026-12-15: "different to order
     * confirmation", for the to-do's orders with a suspicious address).
     *
     * Asks about the address only: no items, no amount, so it stays short and
     * the customer answers the one question that matters for these orders. A
     * YES is read against ORDER_DETAILS_CONFIRMATION, the details it shows, so
     * it clears ADDRESS_UNCLEAR observed before it as a confirmation does. It
     * never clears INCOMPLETE_ADDRESS: a missing part is still missing until
     * the address is fixed in Pancake (ReasonCode::clearsIfObservedBefore).
     * Sent only when a person presses the button; never by an automation.
     */
    public static function addressCheck(int $nowMillis): SmsTemplate
    {
        return new SmsTemplate(
            templateId: self::ADDRESS_CHECK,
            category: TemplateCategory::ADDRESS_CHECK,
            name: 'Address check (sent by staff)',
            description: 'Sent when a staff member presses "Ask customer to confirm the address", for an address a rider may not find. A reply of OO or YES confirms it; a reply with an address is for staff to fix in Pancake POS.',
            language: 'fil-PH',
            body: '{{store_name}}: Hello {{customer_name}}, pakikumpirma po ang address ng inyong order '
                . '{{order_number}}: {{full_address}}. Kung tama po, mag-reply ng OO o YES. Kung may kulang o mali, '
                . 'i-reply po ang buong address at landmark. Salamat po.',
            variables: [
                TemplateVariable::required('store_name', 'The store name, first in the text: customers see only a mobile number, not a sender name'),
                TemplateVariable::required('customer_name', 'So the customer knows it is for them'),
                TemplateVariable::required('order_number', 'The order number the customer knows'),
                TemplateVariable::required('full_address', 'Street line, barangay, city and province'),
            ],
            messageClass: MessageClass::TRANSACTIONAL,
            expectedReplyContext: ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION,
            // On: it goes only when a person presses the button.
            enabled: true,
            maxLength: 480,
            version: 1,
            createdAtMillis: $nowMillis,
            updatedAtMillis: $nowMillis,
            updatedBy: 'system',
        );
    }

    public static function processing(int $nowMillis): SmsTemplate
    {
        return self::make(
            self::PROCESSING,
            TemplateCategory::ORDER_PROCESSING,
            'Order confirmed (being prepared)',
            'Sent when Pancake confirms the order or starts preparing it - once per order.',
            '{{store_name}}: Hello {{customer_name}}, kumpirmado na po ang inyong order {{order_number}} '
                . 'at inihahanda na namin. Mag-reply lang po kung may nais baguhin.',
            [],
            $nowMillis,
            false,
        );
    }

    public static function packed(int $nowMillis): SmsTemplate
    {
        return self::make(
            self::PACKED,
            TemplateCategory::ORDER_PACKED,
            'Order packed',
            'Sent when Pancake marks the order packed or waiting for pickup.',
            '{{store_name}}: Hello {{customer_name}}, nakaempake na po ang inyong order {{order_number}} '
                . 'at hinihintay na ang courier. Pakihanda po ang {{total_payable}} pagdating.',
            [TemplateVariable::required('total_payable', 'Cash due at the door, with currency')],
            $nowMillis,
            false,
        );
    }

    public static function courierReceived(int $nowMillis): SmsTemplate
    {
        return self::make(
            self::COURIER_RECEIVED,
            TemplateCategory::COURIER_RECEIVED,
            'Shipped with J&T',
            'Sent when Pancake marks the order shipped. Not sent without a tracking number: '
                . 'a shipped text the customer cannot check is the "unknown parcel" it exists to prevent.',
            self::COURIER_RECEIVED_BODY,
            [
                TemplateVariable::required('tracking_number', 'The courier waybill number'),
                TemplateVariable::required('total_payable', 'Cash due at the door, with currency'),
            ],
            $nowMillis,
        );
    }

    public static function delivered(int $nowMillis): SmsTemplate
    {
        return self::make(
            self::DELIVERED,
            TemplateCategory::DELIVERED,
            'Delivered',
            'Sent when Pancake marks the order received or the cash collected.',
            '{{store_name}}: Hello {{customer_name}}, naihatid na po ang inyong order {{order_number}}. '
                . 'Maraming salamat po sa inyong pagbili! Para sa tanong, mag-reply lang po.',
            [],
            $nowMillis,
            false,
        );
    }

    public static function cancelled(int $nowMillis): SmsTemplate
    {
        return self::make(
            self::CANCELLED,
            TemplateCategory::ORDER_CANCELLED,
            'Order cancelled',
            'Sent once when Pancake marks the order cancelled - the last text the order gets. '
                . 'Not sent to a customer who said they never placed the order.',
            '{{store_name}}: Hello {{customer_name}}, kinansela na po ang inyong order {{order_number}}. '
                . 'Kung nais po ninyong umorder muli, mag-reply lang po. Salamat po.',
            [],
            $nowMillis,
            false,
        );
    }

    /** @param list<TemplateVariable> $extra */
    private static function make(
        string $id,
        TemplateCategory $category,
        string $name,
        string $description,
        string $body,
        array $extra,
        int $nowMillis,
        bool $enabled = true,
    ): SmsTemplate {
        return new SmsTemplate(
            templateId: $id,
            category: $category,
            name: $name,
            description: $description,
            language: 'fil-PH',
            body: $body,
            variables: array_merge([
                TemplateVariable::required('store_name', 'The store name, first in the text: customers see only a mobile number, not a sender name'),
                TemplateVariable::required('customer_name', 'So the customer knows it is for them'),
                TemplateVariable::required('order_number', 'The order number the customer knows'),
            ], $extra),
            messageClass: MessageClass::TRANSACTIONAL,
            expectedReplyContext: ExpectedReplyContext::NONE,
            enabled: $enabled,
            maxLength: 320,
            version: 1,
            createdAtMillis: $nowMillis,
            updatedAtMillis: $nowMillis,
            updatedBy: 'system',
        );
    }
}
