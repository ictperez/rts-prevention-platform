<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * The awareness SMS (CLAUDE.md §6.3).
 *
 * The single highest-leverage RTS intervention: making the customer aware the
 * order exists, and what it will cost at the door, before it is packed. Most
 * returns from wrong addresses, wrong numbers and accidental orders are
 * preventable right here.
 *
 * §6.3 lists what it must convey. Eight of the ten are carried in slice 3:
 *
 *  1. that an order was placed, and with whom  → the brand leads the body
 *  2. the customer's name                      → `customer_name`
 *  3. an order number                          → `order_number`
 *  4. what was ordered                         → `item_summary`
 *  5. the total payable on delivery            → `total_payable`
 *  6. the delivery address, abbreviated        → `delivery_address`
 *  7. that no action is needed if correct      → fixed text
 *  8. an invitation to reply                   → fixed text
 *  9. how to get help                          → `support_contact`
 * 10. a secure review link                     → **slice 6**, with the form
 *
 * The link is the one element deliberately absent, and its absence is safe:
 * §7.4 requires that a link is never a critical dependency and that every
 * correction path works by plain-text reply alone. An empty or placeholder URL
 * would be worse than none.
 *
 * **The brand leads the body** because the MVP transport sends from an ordinary
 * mobile number with no branded sender ID (§7.4). Without the brand in the
 * first characters, the customer sees an unknown number telling them to prepare
 * cash - which reads exactly like a scam, and gets the parcel refused.
 *
 * Cancellation is deliberately not advertised (§7.4). The platform still acts
 * on a customer who asks to cancel; it does not suggest the idea.
 */
final class OrderConfirmationTemplate
{
    public const TEMPLATE_ID = 'tpl_order_confirmation_en_ph';

    /** The Tagalog wording, for Luzon (owner, 2026-12-15). */
    public const TAGALOG_ID = 'tpl_order_confirmation_fil_ph';

    /** As many SMS parts as the English one: the owner's rule for every rewording. */
    public const BODY_TAGALOG = '{{store_name}}: Hello {{customer_name}}, natanggap na po namin ang order '
        . '{{order_number}} ({{item_summary}}). Pakihanda po ang {{total_payable}} '
        . 'pagdating sa {{delivery_address}}. '
        . 'Kung tama po ang lahat, wala na pong kailangang gawin. '
        . 'Kung may babaguhin, mag-reply lang po. '
        . 'Para sa tanong, {{support_contact}}.';

    /**
     * "Received", not "confirmed": the owner's wording (2026-12-14). At this
     * point the shop has only received the order; "confirmed" is a later
     * step with its own text, and saying it first would make that text
     * meaningless.
     */
    public const BODY = '{{store_name}}: Hello {{customer_name}}, we have received your order '
        . '{{order_number}} ({{item_summary}}). Please prepare {{total_payable}} '
        . 'for payment on delivery to {{delivery_address}}. '
        . 'If all details are correct, no action is needed. '
        . 'To change anything, just reply here. '
        . 'For questions, {{support_contact}}.';

    /**
     * The version 2 default, the first "received" wording (2026-12-14).
     * Reworded the next day (owner: "more professional but still friendly to
     * all ages"). Kept only so that `install` can recognise an unedited copy
     * of it and upgrade it.
     */
    public const BODY_V2 = '{{store_name}}: Hi {{customer_name}}, we received your order {{order_number}} '
        . '({{item_summary}}). Please prepare {{total_payable}} '
        . 'for payment on delivery to {{delivery_address}}. '
        . 'If everything is correct, no action is needed. '
        . 'You can reply to this message if anything needs to change. '
        . 'Questions: {{support_contact}}';

    /**
     * The version 1 default, which said "is confirmed". Kept only so that
     * `install` can recognise an unedited copy of it and upgrade it.
     */
    public const BODY_V1 = '{{store_name}}: Hi {{customer_name}}, your order {{order_number}} '
        . '({{item_summary}}) is confirmed. Please prepare {{total_payable}} '
        . 'for payment on delivery to {{delivery_address}}. '
        . 'If everything is correct, no action is needed. '
        . 'You can reply to this message if anything needs to change. '
        . 'Questions: {{support_contact}}';

    /**
     * The default English template.
     *
     * A starting point stored as data on first run, not a hard-coded message:
     * an administrator edits it in the repository from then on, and the version
     * travels with every message it produces.
     */
    public static function default(int $nowMillis): SmsTemplate
    {
        return new SmsTemplate(
            templateId: self::TEMPLATE_ID,
            category: TemplateCategory::ORDER_CONFIRMATION,
            name: 'Order confirmation (awareness)',
            description: 'Sent once at ORDER_CREATED. Awareness without requiring a click - '
                . 'the customer must be able to recognise the order without opening anything.',
            language: 'en-PH',
            body: self::BODY,
            variables: [
                TemplateVariable::required('store_name', 'The store name, first in the text: customers see only a mobile number, not a sender name'),
                TemplateVariable::required('customer_name', 'So the customer knows it is for them'),
                TemplateVariable::required('order_number', 'So they can refer to it when they reply'),
                TemplateVariable::required('item_summary', 'What was ordered - truncated deterministically'),
                TemplateVariable::required('total_payable', 'Cash due at the door, with currency'),
                TemplateVariable::required('delivery_address', 'Abbreviated - never the full address'),
                TemplateVariable::required('support_contact', 'How to reach a human'),
            ],
            messageClass: MessageClass::TRANSACTIONAL,
            // Declared even though the message asks for nothing: if a customer
            // volunteers "tama po", that is a real confirmation (INBOUND_SMS §7).
            expectedReplyContext: ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION,
            enabled: true,
            // Generous but bounded. Ten content elements will not fit one
            // segment (§22 U15); the cap is here to catch a template edit that
            // runs away, not to force brevity.
            maxLength: 480,
            version: 1,
            createdAtMillis: $nowMillis,
            updatedAtMillis: $nowMillis,
            updatedBy: 'system',
        );
    }

    /** The same text in Tagalog, for customers in Luzon (owner, 2026-12-15). */
    public static function tagalog(int $nowMillis, bool $enabled = true): SmsTemplate
    {
        $english = self::default($nowMillis);

        return new SmsTemplate(
            self::TAGALOG_ID, $english->category, $english->name, $english->description, TextLanguage::TAGALOG,
            self::BODY_TAGALOG, $english->variables, $english->messageClass, $english->expectedReplyContext,
            $enabled, $english->maxLength, 1, $nowMillis, $nowMillis, 'system',
        );
    }
}
