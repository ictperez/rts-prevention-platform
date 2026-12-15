<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Repository\StoreRepository;

use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Order\Order;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\TemplateRepository;
use Rts\Domain\Template\SmsTemplate;
use Rts\Domain\Template\TemplateCategory;
use Rts\Domain\Template\TemplateRenderer;

/**
 * Renders a template for an order and hands it to the send pipeline.
 *
 * Generalised from the awareness service so an automation can name any
 * category, while the responsibilities stay where they were:
 *
 *  - this decides **what to say**;
 *  - `SmsDispatcher` decides **whether it may be sent**;
 *  - the transport decides **nothing**.
 *
 * Nothing here consults a gate. An automation that could reach a transport
 * directly would be a second place for a safety rule to live, and the second
 * place is always the one missing a check.
 */
final class MessagingService
{
    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly CustomerRepository $customers,
        private readonly SmsDispatcher $dispatcher,
        private readonly TemplateRenderer $renderer = new TemplateRenderer(),
        private readonly string $brandName = 'VELOTIX',
        private readonly string $supportContact = 'reply HELP',
        private readonly int $validitySeconds = 86_400,
        /**
         * Languages in order of preference. The owner chose Taglish for
         * customer texts (2026-12-14); a category with no Taglish template
         * falls back to the English one rather than sending nothing.
         *
         * @var list<string>
         */
        private readonly array $languages = ['fil-PH', 'en-PH'],
        private readonly ?StoreRepository $stores = null,
    ) {
    }

    /**
     * Renders the active template for a category and dispatches it.
     *
     * The message id is derived from the order and the category, so re-running
     * this can only ever produce `DUPLICATE_IGNORED`. A confirmation sent twice
     * is a customer wondering whether they ordered twice.
     */
    public function sendTemplated(Order $order, TemplateCategory $category, int $nowMillis): AwarenessResult
    {
        return $this->sendTemplatedAs(
            $order,
            $category,
            sprintf('msg_%s_%s', $category->value, $order->orderId),
            $nowMillis,
        );
    }

    /** The brand that leads this order's texts: its store's name, or the default. */
    public function brandFor(string $orderId): string
    {
        return $this->stores?->storeNameForOrder($orderId) ?? $this->brandName;
    }

    /**
     * As sendTemplated, under a message id the caller chose - for a text a
     * person may send more than once, such as a confirmation request. The
     * caller owns the rate limit.
     */
    public function sendTemplatedAs(Order $order, TemplateCategory $category, string $messageId, int $nowMillis): AwarenessResult
    {
        $template = null;
        foreach ($this->languages as $language) {
            $template = $this->templates->activeFor($category, $language);
            if ($template !== null) {
                break;
            }
        }
        if ($template === null) {
            return AwarenessResult::notSent(sprintf('no enabled %s template', $category->value));
        }

        return $this->sendWith($template, $order, $messageId, $nowMillis);
    }

    /**
     * One named template, as an automation made on the screen sends it
     * (owner, 2026-12-15). Off means not sent. The message id is per template
     * for a staff-written text and per category for a built-in one, so an
     * automation that repeats a built-in text cannot send it twice.
     */
    public function sendTemplateById(Order $order, string $templateId, int $nowMillis): AwarenessResult
    {
        $template = $this->templates->find($templateId);
        if ($template === null) {
            return AwarenessResult::notSent(sprintf('the text %s no longer exists', $templateId));
        }
        if (!$template->enabled) {
            return AwarenessResult::notSent(sprintf('the "%s" text is off', $template->name));
        }
        $key = $template->category === TemplateCategory::CUSTOM ? $template->templateId : $template->category->value;

        return $this->sendWith($template, $order, sprintf('msg_%s_%s', $key, $order->orderId), $nowMillis);
    }

    private function sendWith(SmsTemplate $template, Order $order, string $messageId, int $nowMillis): AwarenessResult
    {
        $customer = $this->customers->find($order->customerId);
        if ($customer === null) {
            return AwarenessResult::notSent('no customer record for this order');
        }

        $render = $this->renderer->render($template, [
            'store_name' => $this->brandFor($order->orderId),
            // The old name, until `install` has renamed it in stored templates.
            'brand_name' => $this->brandFor($order->orderId),
            'customer_name' => $customer->name,
            'order_number' => $order->pancakeOrderId ?? $order->orderId,
            'item_summary' => $this->stores?->hidesItemsForOrder($order->orderId) === true
                ? $order->privateItemSummary()
                : $order->itemSummary(),
            'total_payable' => $order->totalPayable(),
            'delivery_address' => $order->shortAddress(),
            'support_contact' => $this->supportContact,
            'tracking_number' => $order->waybillNo,
            'full_address' => trim($order->addressLine . ', ' . $order->shortAddress(), ', '),
        ]);

        if (!$render->ok) {
            // The render failed, so the send fails with it (§7.4).
            return AwarenessResult::renderFailed($render);
        }

        $message = new OutboundMessage(
            messageId: $messageId,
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
