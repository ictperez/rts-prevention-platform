<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Repository\StoreRepository;

use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Domain\Messaging\SendResult;
use Rts\Domain\Order\Order;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\TemplateRepository;
use Rts\Domain\Template\RenderResult;
use Rts\Domain\Template\TemplateCategory;
use Rts\Domain\Template\TemplateRenderer;
use Rts\Domain\Template\TextLanguage;

/**
 * Fires the awareness SMS at ORDER_CREATED (CLAUDE.md §6.2).
 *
 * The order of responsibilities is the point:
 *
 *  1. this service decides **what to say** - which template, which values;
 *  2. `SmsDispatcher` decides **whether it may be sent** - gates now,
 *     suppression and consent as they arrive;
 *  3. the transport decides **nothing**.
 *
 * A template system that could authorise a send would be a second place for a
 * safety rule to live, and the second place is always the one that is missing a
 * check. So nothing here consults a gate: it renders, hands the result to the
 * dispatcher, and records what came back.
 */
final class AwarenessMessageService
{
    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly CustomerRepository $customers,
        private readonly SmsDispatcher $dispatcher,
        private readonly TemplateRenderer $renderer = new TemplateRenderer(),
        private readonly string $brandName = 'VELOTIX',
        private readonly string $supportContact = 'reply HELP',
        private readonly int $validitySeconds = 86_400,
        private readonly ?StoreRepository $stores = null,
        /** The wording each island group gets, read at send time; null: the owner's starting choice. */
        private readonly ?\Closure $areaLanguages = null,
    ) {
    }

    /** @return array<string,string> */
    private function areas(): array
    {
        return $this->areaLanguages !== null ? ($this->areaLanguages)() : TextLanguage::DEFAULT_AREAS;
    }

    /**
     * Renders and dispatches the confirmation for one order.
     *
     * Idempotent by construction: the message id is derived from the order and
     * the category, so re-running this can only ever produce
     * `DUPLICATE_IGNORED`. An order confirmation sent twice is a customer
     * wondering whether they ordered twice.
     */
    public function sendOrderConfirmation(Order $order, int $nowMillis): AwarenessResult
    {
        $customer = $this->customers->find($order->customerId);
        if ($customer === null) {
            return AwarenessResult::notSent('no customer record for this order');
        }

        // Tagalog in Luzon, English elsewhere (owner, 2026-12-15); the other
        // wording when the customer's is off or missing.
        $language = TextLanguage::choose($order->province, $order->cityMunicipality, $customer->textLanguage, $this->areas())['language'];
        $template = $this->templates->activeFor(TemplateCategory::ORDER_CONFIRMATION, $language)
            ?? $this->templates->activeFor(TemplateCategory::ORDER_CONFIRMATION, TextLanguage::other($language));
        if ($template === null) {
            return AwarenessResult::notSent('no enabled ORDER_CONFIRMATION template');
        }

        $render = $this->renderer->render($template, [
            'store_name' => $this->stores?->storeNameForOrder($order->orderId) ?? $this->brandName,
            // The old name, until `install` has renamed it in stored templates.
            'brand_name' => $this->stores?->storeNameForOrder($order->orderId) ?? $this->brandName,
            'customer_name' => $customer->name,
            'order_number' => $order->pancakeOrderId ?? $order->orderId,
            'item_summary' => $this->stores?->hidesItemsForOrder($order->orderId) === true
                ? $order->privateItemSummary()
                : $order->itemSummary(),
            'total_payable' => $order->totalPayable(),
            'delivery_address' => $order->shortAddress(),
            'support_contact' => $this->supportContact,
        ]);

        if (!$render->ok) {
            // The render failed, so the send fails with it (§7.4). No partial
            // message, no placeholder, no blank where the amount should be.
            return AwarenessResult::renderFailed($render);
        }

        $message = new OutboundMessage(
            messageId: sprintf('msg_%s_%s', TemplateCategory::ORDER_CONFIRMATION->value, $order->orderId),
            toE164: $customer->phoneE164,
            body: $render->body,
            createdAtMillis: $nowMillis,
            expiresAtMillis: $nowMillis + $this->validitySeconds * 1000,
        );

        $result = $this->dispatcher->dispatch($message, $order->orderId, $order->customerId, [
            'templateId' => $render->templateId,
            'templateVersion' => $render->templateVersion,
            'expectedReplyContext' => $render->expectedReplyContext->value,
        ]);

        return AwarenessResult::dispatched($render, $result);
    }
}

/** What happened, in enough detail for an operator to act on it. */
final readonly class AwarenessResult
{
    private function __construct(
        public bool $rendered,
        public string $body,
        public ?SendResult $send,
        public string $reason,
        public int $segments,
    ) {
    }

    public static function dispatched(RenderResult $render, SendResult $send): self
    {
        return new self(true, $render->body, $send, '', $render->segments?->segments ?? 0);
    }

    public static function renderFailed(RenderResult $render): self
    {
        return new self(false, '', null, $render->failureReason, 0);
    }

    public static function notSent(string $reason): self
    {
        return new self(false, '', null, $reason, 0);
    }

    /** True when the pipeline ran and the gate held it - the expected state. */
    public function blockedByGate(): bool
    {
        return $this->send?->outcome === SendOutcome::BLOCKED_BY_GATE;
    }
}
