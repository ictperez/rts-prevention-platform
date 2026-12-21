<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\PhoneNumber;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\OrderConfirmationTemplate;

/**
 * Test orders for the live-loop test (slice 9).
 *
 * Before Pancake is connected there are no real orders, so the loop is
 * proved with an order addressed to a **staff phone**. It goes through the
 * real ingest path - ORDER_CREATED, the automation engine, the awareness
 * message, the send pipeline and its gates - so what the test shows is what
 * a real order will do.
 *
 * The phone must already be on `SMS_RECIPIENT_ALLOWLIST`. That is the whole
 * safety argument: a test order can only ever be addressed to a number the
 * send gate would allow anyway, so there is no route by which this command
 * puts a message in front of a customer.
 */
final class TestOrders
{
    public const ORDER_PREFIX = 'ord_test_';

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Stores the default template and automation if they are missing.
     * Idempotent: an administrator's edits to either are never overwritten.
     */
    public function installDefaults(int $nowMillis): void
    {
        $this->renameBrandToStore($nowMillis);
        $removed = $this->app->removedDefaults;
        $awareness = $this->app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID);
        if ($awareness === null) {
            if (!$removed->has(OrderConfirmationTemplate::TEMPLATE_ID)) {
                $this->app->templates->save(OrderConfirmationTemplate::default($nowMillis));
            }
        } elseif (in_array($awareness->body, [OrderConfirmationTemplate::BODY_V1, OrderConfirmationTemplate::BODY_V2, OrderConfirmationTemplate::BODY_V3], true)) {
            // An earlier default, never edited (the "is confirmed" wording,
            // or the first "received" wording): reword it as a new version.
            // Any other body is an administrator's edit and is left alone.
            $current = OrderConfirmationTemplate::default($nowMillis);
            $this->app->templates->save(new \Rts\Domain\Template\SmsTemplate(
                $awareness->templateId, $awareness->category, $awareness->name, $awareness->description,
                $awareness->language, OrderConfirmationTemplate::BODY, $current->variables, $awareness->messageClass,
                $awareness->expectedReplyContext, $awareness->enabled, $awareness->maxLength,
                $awareness->version + 1, $awareness->createdAtMillis, $nowMillis, 'system',
            ));
        }
        if ($this->app->templates->find(OrderConfirmationTemplate::TAGALOG_ID) === null
            && !$removed->has(OrderConfirmationTemplate::TAGALOG_ID)) {
            // The Tagalog wording (owner, 2026-12-15), on or off as the
            // English one is.
            $english = $this->app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID);
            $this->app->templates->save(OrderConfirmationTemplate::tagalog($nowMillis, $english?->enabled ?? true));
        }
        $this->addressOnlyFirstText($nowMillis);
        if ($this->app->automations->find(DefaultAutomations::AWARENESS_ON_ORDER_CREATED) === null
            && !$removed->has(DefaultAutomations::AWARENESS_ON_ORDER_CREATED)) {
            $this->app->automations->save(DefaultAutomations::awarenessOnOrderCreated($nowMillis));
        }
        // Added only when missing: an administrator's edit is never overwritten.
        foreach (\Rts\Domain\Template\StatusUpdateTemplates::all($nowMillis) as $template) {
            if ($removed->has($template->templateId)) {
                continue; // a person removed it
            }
            $stored = $this->app->templates->find($template->templateId);
            if ($stored === null) {
                // A new wording of a text that is already there (the English
                // ones, 2026-12-15) starts on or off as that text is.
                $sibling = $this->app->templates->find(\Rts\Domain\Template\TextLanguage::idFor(
                    \Rts\Domain\Template\TextLanguage::groupOf($template->templateId),
                    \Rts\Domain\Template\TextLanguage::other($template->language),
                ));
                $this->app->templates->save($sibling === null ? $template : $template->startingAs($sibling->enabled));
                continue;
            }
            if ((\Rts\Domain\Template\StatusUpdateTemplates::SUPERSEDED[$stored->body] ?? null) === $template->templateId) {
                // An unedited earlier default (the shipped text before "wait
                // for J&T", the cancelled text that named a website). Reword
                // it as a new version, with the current variables.
                $stored = new \Rts\Domain\Template\SmsTemplate(
                    $stored->templateId, $stored->category, $template->name, $template->description,
                    $stored->language, $template->body, $template->variables, $stored->messageClass,
                    $stored->expectedReplyContext, $stored->enabled, $stored->maxLength,
                    $stored->version + 1, $stored->createdAtMillis, $nowMillis, 'system',
                );
                $this->app->templates->save($stored);
            }
            if ($stored->updatedBy === 'system' && $stored->enabled && !$template->enabled) {
                // A default the owner has since turned off (2026-12-15: only
                // the first text and the shipped text stay on), never touched
                // by staff: turn it off here too. One a person switched on or
                // edited is left as they set it.
                $this->app->templates->save($stored->withEnabled(false, 'system', $nowMillis));
            }
            if ($stored->updatedBy === 'system' && !$stored->enabled && $template->enabled
                && \Rts\Domain\Template\TextLanguage::groupOf($stored->templateId) === \Rts\Domain\Template\TextLanguage::groupOf(\Rts\Domain\Template\StatusUpdateTemplates::CONFIRMATION_REQUEST)) {
                // The text staff send with "Ask customer to confirm" was
                // switched off with the automatic texts on 2026-12-15, which
                // made the button fail. Nobody switched it off by hand: on again.
                $this->app->templates->save($stored->withEnabled(true, 'system', $nowMillis));
            }
        }
        foreach (DefaultAutomations::statusUpdates($nowMillis) as $automation) {
            if ($removed->has($automation->automationId)) {
                continue;
            }
            $stored = $this->app->automations->find($automation->automationId);
            if ($stored === null) {
                $this->app->automations->save($automation);
            } elseif ($stored->updatedBy === 'system' && $stored->enabled && !$automation->enabled) {
                // A default the owner has since turned off (Confirmed and
                // Delivered texts, 2026-12-14), still as installed: turn it
                // off here too. One an administrator changed is left alone.
                $this->app->automations->save(new \Rts\Domain\Automation\Automation(
                    $stored->automationId, $stored->name, $stored->description, false, $stored->trigger,
                    $stored->conditions, $stored->actions, $stored->delay, $stored->priority,
                    $stored->maxRetries, $stored->retryBackoff, $stored->rateLimit,
                    $stored->idempotencyKeyTemplate, $stored->version + 1, $stored->createdAtMillis,
                    $nowMillis, 'system',
                ));
            }
        }
    }

    public const ADDRESS_ONLY_DONE = 'install.first_text_address_only';

    /**
     * The owner's feedback of 2026-12-21: the first text drops the item
     * summary and asks about the address alone, in every store and both
     * wordings, edited ones included. Done once (recorded in
     * `integration_state`), so a wording staff write afterwards is theirs.
     * Each change is a new version by 'system'; waiting texts follow it
     * through `QueuedTexts::refresh`.
     */
    private function addressOnlyFirstText(int $nowMillis): void
    {
        $state = new \Rts\Infrastructure\Persistence\PancakeStateStore($this->app->db);
        if ($state->get(self::ADDRESS_ONLY_DONE) !== null) {
            return;
        }
        foreach ([OrderConfirmationTemplate::TEMPLATE_ID, OrderConfirmationTemplate::TAGALOG_ID] as $id) {
            $stored = $this->app->templates->find($id);
            if ($stored === null) {
                continue;
            }
            $body = $stored->body === OrderConfirmationTemplate::BODY_TAGALOG_V1
                ? OrderConfirmationTemplate::BODY_TAGALOG
                : OrderConfirmationTemplate::addressOnly($stored->body);
            $variables = array_map(
                static fn (\Rts\Domain\Template\TemplateVariable $v): \Rts\Domain\Template\TemplateVariable => $v->name === 'item_summary'
                    ? \Rts\Domain\Template\TemplateVariable::optional($v->name, $v->description)
                    : $v,
                $stored->variables,
            );
            if ($body === null && $variables == $stored->variables) {
                continue;
            }
            $this->app->templates->save(new \Rts\Domain\Template\SmsTemplate(
                $stored->templateId, $stored->category, $stored->name, $stored->description,
                $stored->language, $body ?? $stored->body, $variables, $stored->messageClass,
                $stored->expectedReplyContext, $stored->enabled, $stored->maxLength,
                $stored->version + 1, $stored->createdAtMillis, $nowMillis, 'system',
            ));
        }
        $state->set(self::ADDRESS_ONLY_DONE, (string) $nowMillis, $nowMillis);
    }

    /**
     * `{{brand_name}}` became `{{store_name}}` (owner, 2026-12-14: "brand name
     * should be changed to the store name"). Every stored template that still
     * uses the old name gets the new one, as a new version; nothing else in
     * the wording changes, edited wording included.
     */
    private function renameBrandToStore(int $nowMillis): void
    {
        foreach ($this->app->templates->all() as $t) {
            $declares = array_filter($t->variables, static fn ($v): bool => $v->name === 'brand_name') !== [];
            if (!$declares && !str_contains($t->body, '{{brand_name}}')) {
                continue;
            }
            $variables = array_map(
                static fn ($v) => $v->name === 'brand_name'
                    ? new \Rts\Domain\Template\TemplateVariable('store_name', $v->required, 'The store name, first in the text: customers see only a mobile number, not a sender name')
                    : $v,
                $t->variables,
            );
            $this->app->templates->save(new \Rts\Domain\Template\SmsTemplate(
                $t->templateId, $t->category, $t->name, $t->description, $t->language,
                str_replace('{{brand_name}}', '{{store_name}}', $t->body), array_values($variables),
                $t->messageClass, $t->expectedReplyContext, $t->enabled, $t->maxLength,
                $t->version + 1, $t->createdAtMillis, $nowMillis, $t->updatedBy,
            ));
        }
    }

    /**
     * @return array{order:Order,customer:Customer}
     * @throws \InvalidArgumentException when the number is unreadable or not on the staff allowlist
     */
    public function create(string $rawPhone, string $name, int $nowMillis): array
    {
        $phone = PhoneNumber::normalize($rawPhone);
        if ($phone === null || !PhoneNumber::isValid($phone)) {
            throw new \InvalidArgumentException('not a PH mobile number');
        }
        if (!$this->app->gates->allowsRecipient($phone)) {
            throw new \InvalidArgumentException(
                'refused: ' . PhoneNumber::mask($phone) . ' is not on SMS_RECIPIENT_ALLOWLIST. '
                . 'Test orders may only be addressed to listed staff numbers.',
            );
        }

        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60) {
            throw new \InvalidArgumentException('name must be 1-60 characters');
        }

        $this->installDefaults($nowMillis);

        // One customer per number: inbound matching is by number, and two
        // customer records sharing one would make every reply ambiguous.
        $customer = $this->app->customers->findByPhone($phone);
        if ($customer === null) {
            $customer = new Customer('cus_staff_' . bin2hex(random_bytes(5)), $name, $phone);
            $this->app->customers->save($customer);
        }

        $order = new Order(
            orderId: self::ORDER_PREFIX . bin2hex(random_bytes(4)),
            customerId: $customer->customerId,
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: '1.00',
            currency: 'PHP',
            addressLine: 'TEST ORDER - do not dispatch',
            barangay: 'Test',
            cityMunicipality: 'Test',
            province: 'Test',
            createdAtMillis: $nowMillis,
            items: [['sku' => 'TEST-1', 'name' => 'Test item', 'qty' => 1, 'unitPrice' => '1.00']],
        );

        // The real path: ORDER_CREATED fires the automation engine, which
        // renders the awareness SMS and hands it to the send pipeline. The
        // gates decide whether it is transmitted.
        $this->app->orderService->recordNewOrder($order, $nowMillis, 'test_' . $order->orderId);
        $this->app->risk->assess($order, $nowMillis);

        return ['order' => $order, 'customer' => $customer];
    }
}
