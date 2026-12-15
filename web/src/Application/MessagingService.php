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
use Rts\Domain\Template\TextLanguage;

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
        $template = $this->templateFor($order, $category);
        if ($template === null) {
            return AwarenessResult::notSent(sprintf('no enabled %s template', $category->value));
        }

        return $this->sendWith($template, $order, $messageId, $nowMillis);
    }

    /**
     * What this order's text of this category would say if it were made now,
     * without sending anything: null when the text is off or cannot be made.
     * Lets a text still waiting to go be compared with today's wording.
     */
    public function wouldSay(Order $order, TemplateCategory $category): ?string
    {
        $template = $this->templateFor($order, $category);
        $render = $template !== null ? $this->renderFor($template, $order) : null;

        return $render !== null && $render->ok ? $render->body : null;
    }

    /** The customer's wording first; the other one when theirs is off or missing. */
    private function templateFor(Order $order, TemplateCategory $category): ?SmsTemplate
    {
        $language = $this->languageFor($order)['language'];

        return $this->templates->activeFor($category, $language)
            ?? $this->templates->activeFor($category, TextLanguage::other($language));
    }

    /**
     * Which wording this order's customer gets, and why (owner, 2026-12-15):
     * Tagalog in Luzon, English in the Visayas and Mindanao, unless staff
     * chose one for the customer. Wording only: who is texted is unchanged.
     *
     * @return array{language: string, reason: string}
     */
    public function languageFor(Order $order): array
    {
        $customer = $this->customers->find($order->customerId);

        return TextLanguage::choose($order->province, $order->cityMunicipality, $customer?->textLanguage, $this->areas());
    }

    /**
     * One named text, as an automation made on the screen sends it
     * (owner, 2026-12-15), in the customer's wording when the text has one.
     * Off means not sent. The message id is per text for a staff-written one
     * (both wordings share it) and per category for a built-in one, so an
     * automation that repeats a built-in text cannot send it twice.
     */
    public function sendTemplateById(Order $order, string $templateId, int $nowMillis): AwarenessResult
    {
        $named = $this->templates->find($templateId);
        $group = TextLanguage::groupOf($templateId);
        $language = $this->languageFor($order)['language'];
        $candidates = [
            $this->templates->find(TextLanguage::idFor($group, $language)),
            $named,
            $this->templates->find(TextLanguage::idFor($group, TextLanguage::other($language))),
        ];
        $existing = array_values(array_filter($candidates, static fn (?SmsTemplate $t): bool => $t !== null));
        if ($existing === []) {
            return AwarenessResult::notSent(sprintf('the text %s no longer exists', $templateId));
        }
        $template = null;
        foreach ($existing as $candidate) {
            if ($candidate->enabled) {
                $template = $candidate;
                break;
            }
        }
        if ($template === null) {
            return AwarenessResult::notSent(sprintf('the "%s" text is off', $existing[0]->name));
        }
        $key = $template->category === TemplateCategory::CUSTOM ? $group : $template->category->value;

        return $this->sendWith($template, $order, sprintf('msg_%s_%s', $key, $order->orderId), $nowMillis);
    }

    /**
     * The wording of a saved text that a person sends by hand (owner,
     * 2026-12-15: "send an sms template just in case automation fails"):
     * the customer's language first, whether or not the text is switched on
     * for automatic sending, since a person chose it for this order.
     */
    public function wordingForHand(Order $order, string $templateId): ?SmsTemplate
    {
        $group = TextLanguage::groupOf($templateId);
        $language = $this->languageFor($order)['language'];

        return ($this->templates->find(TextLanguage::idFor($group, $language))
            ?? $this->templates->find($templateId)
            ?? $this->templates->find(TextLanguage::idFor($group, TextLanguage::other($language))))?->asChosenByHand();
    }

    /** What a saved text would say to this order's customer: the preview staff see before sending. */
    public function previewForHand(Order $order, string $templateId): ?\Rts\Domain\Template\RenderResult
    {
        $template = $this->wordingForHand($order, $templateId);

        return $template !== null ? $this->renderFor($template, $order) : null;
    }

    public function sendForHand(Order $order, string $templateId, string $messageId, int $nowMillis): AwarenessResult
    {
        $template = $this->wordingForHand($order, $templateId);
        if ($template === null) {
            return AwarenessResult::notSent('that text no longer exists');
        }

        return $this->sendWith($template, $order, $messageId, $nowMillis);
    }

    /** How long a text may wait before it is no longer worth sending. */
    public function validityMillis(): int
    {
        return $this->validitySeconds * 1000;
    }

    private function sendWith(SmsTemplate $template, Order $order, string $messageId, int $nowMillis): AwarenessResult
    {
        $customer = $this->customers->find($order->customerId);
        if ($customer === null) {
            return AwarenessResult::notSent('no customer record for this order');
        }

        $render = $this->renderFor($template, $order);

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

    private function renderFor(SmsTemplate $template, Order $order): ?\Rts\Domain\Template\RenderResult
    {
        $customer = $this->customers->find($order->customerId);
        if ($customer === null) {
            return null;
        }

        return $this->renderer->render($template, [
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
    }
}
