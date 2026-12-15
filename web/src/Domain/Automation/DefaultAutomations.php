<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

use Rts\Domain\Template\TemplateCategory;

/**
 * The automations the platform ships with.
 *
 * Stored as records on first run, then owned by whoever administers the system.
 * They are a starting point, not a hard-coded behaviour: §8.1's whole purpose is
 * that operational behaviour can be tuned without a code change.
 *
 * The awareness SMS at ORDER_CREATED, which §6.2 specifies exactly, and the
 * status updates the owner asked for on 2026-12-14: confirmed, packed, shipped
 * and delivered. Anything beyond these would be inventing business rules.
 */
final class DefaultAutomations
{
    public const AWARENESS_ON_ORDER_CREATED = 'auto_awareness_order_created';
    public const STATUS_ON_CONFIRMED = 'auto_status_order_confirmed';
    public const STATUS_ON_PROCESSING = 'auto_status_order_processing';
    public const STATUS_ON_PACKED = 'auto_status_order_packed';
    public const STATUS_ON_COURIER_HANDOVER = 'auto_status_courier_handover';
    public const STATUS_ON_DELIVERED = 'auto_status_delivered';
    public const STATUS_ON_CANCELLED = 'auto_status_order_cancelled';

    /**
     * The status-update automations.
     *
     * Confirmed and processing share one template: Pancake may move an order
     * through either or both, and the message id is per category and order, so
     * the customer gets "confirmed na po" once whichever comes first.
     *
     * Each is bound to `order.awareness_issued`: only an order whose awareness
     * text was issued - one created after the Pancake sync was started - gets
     * status updates. An order imported as history is never texted out of the
     * blue that it shipped. And as for every message, the send gates decide
     * whether it leaves at all.
     *
     * @return list<Automation>
     */
    public static function statusUpdates(int $nowMillis): array
    {
        return [
            // The owner's list (2026-12-14): New -> received (the awareness
            // automation), Pending Shipment -> packed, Shipped -> shipped with
            // the J&T number, then J&T's own texts take over. Confirmed and
            // Delivered are kept but off; an administrator can turn them on.
            self::statusUpdate(self::STATUS_ON_CONFIRMED, 'Status text: order confirmed', AutomationTrigger::ORDER_CONFIRMED, TemplateCategory::ORDER_PROCESSING, $nowMillis, [], false),
            self::statusUpdate(self::STATUS_ON_PROCESSING, 'Status text: order being prepared', AutomationTrigger::ORDER_PROCESSING, TemplateCategory::ORDER_PROCESSING, $nowMillis, [], false),
            // Owner, 2026-12-15: "if we only have 2 then retain that" - only the
            // first text and the shipped text are on. Packed and cancelled ship off.
            self::statusUpdate(self::STATUS_ON_PACKED, 'Status text: order packed', AutomationTrigger::ORDER_PACKED, TemplateCategory::ORDER_PACKED, $nowMillis, [], false),
            self::statusUpdate(self::STATUS_ON_COURIER_HANDOVER, 'Status text: shipped', AutomationTrigger::COURIER_HANDOVER, TemplateCategory::COURIER_RECEIVED, $nowMillis),
            self::statusUpdate(self::STATUS_ON_DELIVERED, 'Status text: delivered', AutomationTrigger::DELIVERED, TemplateCategory::DELIVERED, $nowMillis, [], false),
            // The closing text. Not to a customer who said they never placed
            // the order: "order again any time" is the wrong thing to say to
            // someone whose number was used without their knowledge.
            self::statusUpdate(self::STATUS_ON_CANCELLED, 'Status text: order cancelled', AutomationTrigger::ORDER_CANCELLED, TemplateCategory::ORDER_CANCELLED, $nowMillis, [
                new Condition('order.customer_denied_order', ConditionOperator::EQ, false),
            ], false),
        ];
    }

    private static function statusUpdate(
        string $id,
        string $name,
        AutomationTrigger $trigger,
        TemplateCategory $category,
        int $nowMillis,
        array $extraConditions = [],
        bool $enabled = true,
    ): Automation {
        return new Automation(
            automationId: $id,
            name: $name,
            description: sprintf('Sends %s at %s, for orders whose awareness text was issued. %s.', $category->value, $trigger->value, $category->rtsPurpose()),
            enabled: $enabled,
            trigger: $trigger,
            conditions: [
                new Condition('customer.suppressed', ConditionOperator::EQ, false),
                new Condition('order.awareness_issued', ConditionOperator::EQ, true),
                ...$extraConditions,
            ],
            actions: [
                new Action(ActionType::SEND_SMS, ['template_category' => $category->value]),
            ],
            delay: 'PT0S',
            priority: 20,
            maxRetries: 3,
            retryBackoff: 'PT1M',
            rateLimit: [],
            idempotencyKeyTemplate: Automation::DEFAULT_IDEMPOTENCY_TEMPLATE,
            version: 1,
            createdAtMillis: $nowMillis,
            updatedAtMillis: $nowMillis,
            updatedBy: 'system',
        );
    }

    public static function awarenessOnOrderCreated(int $nowMillis): Automation
    {
        return new Automation(
            automationId: self::AWARENESS_ON_ORDER_CREATED,
            name: 'Awareness SMS on order creation',
            description: 'Sends ORDER_CONFIRMATION when an order is created (§6.2). The single '
                . 'highest-leverage RTS intervention: the customer learns the order exists, what '
                . 'is in it and what it costs, before it is packed.',
            enabled: true,
            trigger: AutomationTrigger::ORDER_CREATED,
            conditions: [
                // Suppression is enforced centrally in the send path (§13.3.3);
                // this condition exists so the run log records that the order
                // was eligible, not to be the control that stops the message.
                new Condition('customer.suppressed', ConditionOperator::EQ, false),
            ],
            actions: [
                new Action(ActionType::SEND_SMS, [
                    'template_category' => TemplateCategory::ORDER_CONFIRMATION->value,
                ]),
            ],
            delay: 'PT0S',
            priority: 10,
            maxRetries: 3,
            retryBackoff: 'PT1M',
            rateLimit: [],
            idempotencyKeyTemplate: Automation::DEFAULT_IDEMPOTENCY_TEMPLATE,
            version: 1,
            createdAtMillis: $nowMillis,
            updatedAtMillis: $nowMillis,
            updatedBy: 'system',
        );
    }
}
