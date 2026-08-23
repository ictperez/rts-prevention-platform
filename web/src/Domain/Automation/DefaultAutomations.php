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
 * Only one is defined here, and only because §6.2 specifies it exactly: the
 * awareness SMS at ORDER_CREATED. Inventing further automations would be
 * inventing business rules.
 */
final class DefaultAutomations
{
    public const AWARENESS_ON_ORDER_CREATED = 'auto_awareness_order_created';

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
