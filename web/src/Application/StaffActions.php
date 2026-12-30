<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Conversation\Conversation;
use Rts\Domain\Conversation\ConversationState;
use Rts\Domain\Order\Customer;
use Rts\Domain\Messaging\OutboundMessage;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Domain\Order\OrderEvent;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Staff\StaffUser;
use Rts\Domain\Store\Store;
use Rts\Domain\Template\ExpectedReplyContext;
use Rts\Domain\Template\SmsTemplate;
use Rts\Domain\Template\StatusUpdateTemplates;
use Rts\Domain\Template\TemplateCategory;
use Rts\Domain\Template\SmsText;
use Rts\Domain\Template\TemplateRenderer;
use Rts\Domain\Template\TemplateVariable;
use Rts\Domain\Template\TextLanguage;

/**
 * Everything a person can change from the operator screens.
 *
 * One class, so that every button goes through the same three checks in the
 * same order: **may this role do it**, **is the thing in a state where it
 * makes sense**, and **write the audit row**. Nothing here opens a gate: a
 * text a person sends still goes through the dispatcher, so `SMS_ALLOW_SEND`,
 * the recipient scope and opt-outs decide whether it leaves, exactly as for
 * an automated text.
 */
final class StaffActions
{
    /** How soon the same order may be asked to confirm again. */
    public const CONFIRMATION_REQUEST_GAP_MILLIS = 12 * 3600 * 1000;

    /** At most this many confirmation requests per order, ever. */
    public const MAX_CONFIRMATION_REQUESTS = 3;

    public const MAX_REPLY_LENGTH = 300;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Texts the customer the confirmation request (owner, 2026-12-14).
     *
     * A reply of OO / YES is read as a confirmation because the text declares
     * ORDER_DETAILS_CONFIRMATION, and a confirmation brings the risk back to
     * NONE (ReasonCode::clearsIfObservedBefore).
     */
    public function requestConfirmation(StaffUser $actor, string $orderId, int $now): ActionResult
    {
        return $this->askCustomer($actor, $orderId, TemplateCategory::ORDER_REVIEW, $now);
    }

    /**
     * Texts the customer the address check (owner, 2026-12-15): the delivery
     * address alone, for an order whose address a rider may not find. Same
     * limits as the confirmation request, counted on their own.
     */
    public function requestAddressCheck(StaffUser $actor, string $orderId, int $now): ActionResult
    {
        return $this->askCustomer($actor, $orderId, TemplateCategory::ADDRESS_CHECK, $now);
    }

    /** The message id prefix of the texts each button sends. */
    public const BUTTON_PREFIXES = [
        'ORDER_REVIEW' => 'msg_CONFIRM_',
        'ADDRESS_CHECK' => 'msg_ADDRCHECK_',
    ];

    /**
     * The texts sent with one button for an order, newest first.
     *
     * @return list<array<string,mixed>>
     */
    public function sentByButton(string $orderId, TemplateCategory $category): array
    {
        $prefix = self::BUTTON_PREFIXES[$category->value] ?? null;
        if ($prefix === null) {
            return [];
        }

        return array_values(array_filter(
            $this->app->messages->outboxForOrder($orderId),
            static fn (array $m): bool => str_starts_with((string) $m['message_id'], $prefix),
        ));
    }

    private function askCustomer(StaffUser $actor, string $orderId, TemplateCategory $category, int $now): ActionResult
    {
        $address = $category === TemplateCategory::ADDRESS_CHECK;
        $what = $address ? 'address check' : 'confirmation request';
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        $order = $this->app->orders->find($orderId);
        if ($order === null) {
            return ActionResult::refused('No such order.');
        }
        if ($order->lifecycleState->isTerminal()) {
            return ActionResult::refused('This order is closed (' . $order->lifecycleState->label() . '); there is nothing to confirm.');
        }
        $customer = $this->app->customers->find($order->customerId);
        if ($customer === null) {
            return ActionResult::refused('This order has no customer record.');
        }
        if ($customer->suppressed) {
            return ActionResult::refused('This customer asked not to be texted. Call them instead.');
        }

        $previous = $this->sentByButton($orderId, $category);
        if (count($previous) >= self::MAX_CONFIRMATION_REQUESTS) {
            return ActionResult::refused(sprintf('This order has already been sent the %s %d times. Call the customer instead.', $what, count($previous)));
        }
        foreach ($previous as $m) {
            if ($now - (int) $m['created_at'] < self::CONFIRMATION_REQUEST_GAP_MILLIS) {
                return ActionResult::refused(sprintf('The %s was sent less than 12 hours ago. Give the customer time to reply.', $what));
            }
        }

        $template = $this->app->templates->activeFor($category, 'fil-PH') ?? $this->app->templates->activeFor($category, 'en-PH');
        if ($template === null) {
            return ActionResult::refused($address
                ? 'The "Address check (sent by staff)" text is off or was removed. A supervisor can switch it on, or bring it back, under SMS templates.'
                : 'The "Confirmation request (sent by staff)" text is off or was removed. A supervisor can switch it on, or bring it back, under SMS templates.');
        }
        $messageId = sprintf('%s%s_%d', self::BUTTON_PREFIXES[$category->value], $orderId, count($previous) + 1);
        $result = $this->app->messaging->sendTemplatedAs($order, $category, $messageId, $now);
        if (!$result->rendered) {
            return ActionResult::refused(sprintf('The %s could not be prepared: %s', $what, FirstTexts::plain($result->reason)));
        }

        $this->app->orders->appendEvent(new OrderEvent(
            'evt_' . bin2hex(random_bytes(8)),
            $orderId,
            $address ? 'ADDRESS_CHECK_REQUESTED' : 'CONFIRMATION_REQUESTED',
            $what . ' texted by staff',
            'STAFF',
            $actor->email,
            $now,
        ));
        $conversation = $this->app->conversations->findFor($order->customerId, $orderId)
            ?? new Conversation(
                conversationId: 'conv_' . bin2hex(random_bytes(8)),
                customerId: $order->customerId,
                orderId: $orderId,
                state: ConversationState::PENDING_CUSTOMER,
                createdAtMillis: $now,
                updatedAtMillis: $now,
            );
        $conversation->recordOutbound($now, ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION->value);
        if ($conversation->state !== ConversationState::RESOLVED) {
            $conversation->state = ConversationState::PENDING_CUSTOMER;
        }
        $this->app->conversations->save($conversation);
        $this->app->staffAudit->record($actor, $address ? 'REQUEST_ADDRESS_CHECK' : 'REQUEST_CONFIRMATION', 'order', $orderId, $messageId, $now);

        return ActionResult::ok($this->sendSummary($result->send?->outcome, $address ? 'Address check' : 'Confirmation request'));
    }

    /** A saved text sent by hand at most this often per order and text. */
    public const HAND_SEND_GAP_MILLIS = 10 * 60 * 1000;

    /**
     * Sends one saved text to an order's customer by hand, for when an
     * automation did not (owner, 2026-12-15). Same pipeline and gates as any
     * text: test mode or Live, opt-outs, the phone's pace. The confirmation
     * request has its own button and limits, so it is not sent this way.
     */
    public function sendSavedText(StaffUser $actor, string $orderId, string $templateId, int $now): ActionResult
    {
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        $order = $this->app->orders->find($orderId);
        if ($order === null) {
            return ActionResult::refused('No such order.');
        }
        $customer = $this->app->customers->find($order->customerId);
        if ($customer === null) {
            return ActionResult::refused('This order has no customer record.');
        }
        if ($customer->suppressed) {
            return ActionResult::refused('This customer asked not to be texted.');
        }
        $template = $this->app->messaging->wordingForHand($order, $templateId);
        if ($template === null) {
            return ActionResult::refused('That text no longer exists.');
        }
        if (($button = $template->category->sentByButton()) !== null) {
            return ActionResult::refused(sprintf('Use "%s" on the order page for this text: it has its own limits.', $button));
        }
        $group = TextLanguage::groupOf($template->templateId);
        foreach ($this->app->messages->outboxForOrder($orderId) as $m) {
            if (str_starts_with((string) $m['message_id'], 'msg_HAND_')
                && TextLanguage::groupOf((string) ($m['template_id'] ?? '')) === $group
                && $now - (int) $m['created_at'] < self::HAND_SEND_GAP_MILLIS) {
                return ActionResult::refused('This text was sent to this order a few minutes ago. Check Messages before sending it again.');
            }
        }

        $messageId = 'msg_HAND_' . bin2hex(random_bytes(8));
        $result = $this->app->messaging->sendForHand($order, $template->templateId, $messageId, $now);
        if (!$result->rendered) {
            return ActionResult::refused('The text could not be made: ' . FirstTexts::plain($result->reason));
        }

        $conversation = $this->app->conversations->findFor($order->customerId, $orderId)
            ?? new Conversation(
                conversationId: 'conv_' . bin2hex(random_bytes(8)),
                customerId: $order->customerId,
                orderId: $orderId,
                state: ConversationState::PENDING_CUSTOMER,
                createdAtMillis: $now,
                updatedAtMillis: $now,
            );
        $conversation->recordOutbound($now, $template->expectedReplyContext->value);
        if ($conversation->state !== ConversationState::RESOLVED) {
            $conversation->state = ConversationState::PENDING_CUSTOMER;
        }
        $this->app->conversations->save($conversation);
        $this->app->orders->appendEvent(new OrderEvent(
            'evt_' . bin2hex(random_bytes(8)),
            $orderId,
            'TEXT_SENT_BY_HAND',
            sprintf('"%s" sent by hand', $template->name),
            'STAFF',
            $actor->email,
            $now,
        ));
        $this->app->staffAudit->record($actor, 'SEND_SAVED_TEXT', 'order', $orderId, $template->templateId . ' ' . $messageId, $now);

        return ActionResult::ok($this->sendSummary($result->send?->outcome, '"' . $template->name . '"'));
    }

    /**
     * Teaches the reply reader a word or phrase (owner, 2026-12-15: "add
     * keyword creation"). A fixed list of meanings; nothing a built-in word
     * already means can be changed here, so a new word can only add
     * understanding, never turn an existing one into something else.
     */
    public function addKeyword(StaffUser $actor, string $phrase, string $meaning, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can add reply keywords.');
        }
        $kind = \Rts\Domain\Inbound\KeywordMeaning::tryFrom($meaning);
        if ($kind === null) {
            return ActionResult::refused('Pick what the word means.');
        }
        $phrase = trim((string) preg_replace('/\s+/u', ' ', $phrase));
        $normalized = \Rts\Domain\Inbound\Rule::unstretch(rtrim((new \Rts\Domain\Inbound\Normalizer())->normalize($phrase)->normalized, ' .!?,'));
        if ($normalized === '' || preg_match('/\p{L}/u', $normalized) !== 1) {
            return ActionResult::refused('Type a word or a short phrase.');
        }
        if (mb_strlen($normalized) < 2 || mb_strlen($normalized) > 40 || count(explode(' ', $normalized)) > 6) {
            return ActionResult::refused('Keep it to 2–40 letters and at most 6 words.');
        }
        if (TemplateRenderer::containsLink($normalized, true)) {
            return ActionResult::refused('A web address is not a reply keyword.');
        }
        $existing = $this->app->replyKeywords->findPhrase($normalized);
        if ($existing !== null) {
            return ActionResult::refused(sprintf('"%s" is already on the list as "%s".', mb_strtolower($normalized), $existing['meaning']->label()));
        }

        $read = (new \Rts\Domain\Inbound\Classifier())->classify($phrase, new \Rts\Domain\Inbound\ClassificationContext());
        $builtIn = $read->primaryIntent;
        $understood = !in_array($builtIn, [\Rts\Domain\Inbound\Intent::UNKNOWN, \Rts\Domain\Inbound\Intent::OTHER,
            \Rts\Domain\Inbound\Intent::NEEDS_HUMAN_REVIEW, \Rts\Domain\Inbound\Intent::GENERAL_QUESTION], true);
        $target = $kind->intent();
        if ($target !== null && $understood) {
            return ActionResult::refused($builtIn === $target
                ? sprintf('The platform already understands "%s": %s.', $phrase, strtolower($builtIn->describe()))
                : sprintf('The platform already reads "%s" as: %s. Built-in words cannot be changed here.', $phrase, strtolower($builtIn->describe())));
        }
        if ($kind === \Rts\Domain\Inbound\KeywordMeaning::NO_REPLY_NEEDED) {
            if (\Rts\Domain\Inbound\Acknowledgement::asksSomething($phrase, $this->app->replyKeywords->phrases(\Rts\Domain\Inbound\KeywordMeaning::QUESTION))) {
                return ActionResult::refused(sprintf('"%s" has a question word in it, so it always needs an answer.', $phrase));
            }
            if ($understood && $builtIn !== \Rts\Domain\Inbound\Intent::ORDER_INFORMATION_CORRECT) {
                return ActionResult::refused(sprintf('The platform reads "%s" as: %s. It cannot be filed as needing no answer.', $phrase, strtolower($builtIn->describe())));
            }
            if (\Rts\Domain\Inbound\Acknowledgement::isPlain($phrase, $this->app->replyKeywords->phrases(\Rts\Domain\Inbound\KeywordMeaning::NO_REPLY_NEEDED))) {
                return ActionResult::refused(sprintf('The platform already files "%s" as needing no answer.', $phrase));
            }
        }
        if ($kind === \Rts\Domain\Inbound\KeywordMeaning::QUESTION
            && \Rts\Domain\Inbound\Acknowledgement::asksSomething($phrase, $this->app->replyKeywords->phrases(\Rts\Domain\Inbound\KeywordMeaning::QUESTION))) {
            return ActionResult::refused(sprintf('The platform already reads "%s" as a question.', $phrase));
        }

        $id = $this->app->replyKeywords->add($normalized, $kind, $actor->email, $now);
        $this->app->staffAudit->record($actor, 'ADD_KEYWORD', 'keyword', $id, $kind->value . ': ' . mb_strtolower($normalized), $now);

        return ActionResult::ok(sprintf('Added: "%s" now means "%s". It applies to replies from now on.', mb_strtolower($normalized), $kind->label()));
    }

    public function removeKeyword(StaffUser $actor, string $keywordId, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can remove reply keywords.');
        }
        $keyword = $this->app->replyKeywords->find($keywordId);
        if ($keyword === null) {
            return ActionResult::refused('That keyword is no longer on the list.');
        }
        $this->app->replyKeywords->remove($keywordId);
        $this->app->staffAudit->record($actor, 'REMOVE_KEYWORD', 'keyword', $keywordId, $keyword['meaning']->value . ': ' . mb_strtolower($keyword['phrase']), $now);

        return ActionResult::ok(sprintf('Removed "%s".', mb_strtolower($keyword['phrase'])));
    }

    /** The customer confirmed to a person - on a call, in person, by chat. */
    public function recordConfirmation(StaffUser $actor, string $orderId, string $how, int $now): ActionResult
    {
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        $order = $this->app->orders->find($orderId);
        if ($order === null) {
            return ActionResult::refused('No such order.');
        }
        if ($order->lifecycleState->isTerminal()) {
            return ActionResult::refused('This order is closed; its risk no longer matters.');
        }
        $how = in_array($how, ['call', 'sms', 'chat', 'other'], true) ? $how : 'other';
        $label = ['call' => 'on a phone call', 'sms' => 'by text', 'chat' => 'by chat', 'other' => 'to staff'][$how];

        $this->app->orders->appendEvent(new OrderEvent(
            'evt_' . bin2hex(random_bytes(8)),
            $orderId,
            RiskAssessmentService::STAFF_CONFIRMATION_EVENT,
            sprintf('customer confirmed the order %s (recorded by %s)', $label, $actor->email),
            'STAFF',
            $actor->email,
            $now,
        ));
        $assessment = $this->app->risk->assess($order, $now);
        $this->app->staffAudit->record($actor, 'RECORD_CONFIRMATION', 'order', $orderId, $label, $now);

        return ActionResult::ok(sprintf('Recorded. Risk is now %s.', $assessment->level->value));
    }

    /** A free-text reply. Still gated, still no links. */
    public function reply(StaffUser $actor, string $conversationId, string $text, int $now): ActionResult
    {
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        $conversation = $this->app->conversations->find($conversationId);
        if ($conversation === null) {
            return ActionResult::refused('No such conversation.');
        }
        $customer = $this->app->customers->find($conversation->customerId);
        if ($customer === null) {
            return ActionResult::refused('No customer record for this conversation.');
        }

        return $this->sendReply($actor, $customer, $conversation, $text, $now);
    }

    /**
     * A text to a customer who has not texted us (owner, 2026-12-15:
     * "messaging should be allowed to all messages even if they haven't
     * replied yet"). Starts the conversation about their latest order, or
     * uses the one already there; same checks and gates as any reply. The
     * conversation is made only once the text has passed every check.
     */
    public function replyToCustomer(StaffUser $actor, string $customerId, string $text, int $now): ActionResult
    {
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        $customer = $this->app->customers->find($customerId);
        if ($customer === null) {
            return ActionResult::refused('No such customer.');
        }
        $latest = null;
        foreach ($this->app->orders->forCustomer($customer->customerId) as $o) {
            if ($latest === null || $o->createdAtMillis > $latest->createdAtMillis) {
                $latest = $o;
            }
        }
        $conversation = $this->app->conversations->findFor($customer->customerId, $latest?->orderId)
            ?? new Conversation(
                conversationId: 'conv_' . bin2hex(random_bytes(8)),
                customerId: $customer->customerId,
                orderId: $latest?->orderId,
                state: ConversationState::PENDING_CUSTOMER,
                createdAtMillis: $now,
                updatedAtMillis: $now,
            );

        return $this->sendReply($actor, $customer, $conversation, $text, $now);
    }

    private function sendReply(StaffUser $actor, Customer $customer, Conversation $conversation, string $text, int $now): ActionResult
    {
        $conversationId = $conversation->conversationId;
        if ($customer->suppressed) {
            return ActionResult::refused('This customer asked not to be texted.');
        }

        // Paragraphs typed into the reply box stay (owner, 2026-12-30), as in a template.
        $text = SmsText::tidy((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text));
        if ($text === '') {
            return ActionResult::refused('Write a reply first.');
        }
        if (TemplateRenderer::containsLink($text, true)) {
            return ActionResult::refused('Links are not allowed in texts. Remove the web address and send again.');
        }

        $brand = $conversation->orderId !== null
            ? $this->app->messaging->brandFor($conversation->orderId)
            : $this->app->messaging->brandFor('');
        // The brand leads every text: the customer sees a mobile number, not a sender name (§7.4).
        if (!str_starts_with(mb_strtolower($text), mb_strtolower($brand))) {
            $text = $brand . ': ' . $text;
        }
        if (mb_strlen($text) > self::MAX_REPLY_LENGTH) {
            return ActionResult::refused(sprintf('Keep replies under %d characters (this one is %d).', self::MAX_REPLY_LENGTH, mb_strlen($text)));
        }

        $messageId = 'msg_STAFF_' . bin2hex(random_bytes(8));
        $send = $this->app->sms->dispatch(
            new OutboundMessage($messageId, $customer->phoneE164, $text, $now, $now + 86_400_000),
            $conversation->orderId,
            $customer->customerId,
            ['expectedReplyContext' => ExpectedReplyContext::NONE->value],
        );

        $conversation->recordOutbound($now);
        if ($conversation->state !== ConversationState::RESOLVED) {
            $conversation->state = ConversationState::PENDING_CUSTOMER;
        }
        $conversation->assignee = $actor->email;
        $this->app->conversations->save($conversation);
        $this->app->staffAudit->record($actor, 'REPLY', 'conversation', $conversationId, $messageId, $now);

        return ActionResult::ok($this->sendSummary($send->outcome, 'Reply'));
    }

    public function setConversationState(StaffUser $actor, string $conversationId, bool $resolved, int $now): ActionResult
    {
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        $conversation = $this->app->conversations->find($conversationId);
        if ($conversation === null) {
            return ActionResult::refused('No such conversation.');
        }
        if ($resolved) {
            $conversation->resolve($actor->email, $now);
        } else {
            $conversation->state = ConversationState::PENDING_STAFF;
            $conversation->assignee = $actor->email;
            $conversation->updatedAtMillis = $now;
        }
        $this->app->conversations->save($conversation);
        $this->app->staffAudit->record($actor, $resolved ? 'RESOLVE_CONVERSATION' : 'REOPEN_CONVERSATION', 'conversation', $conversationId, '', $now);

        return ActionResult::ok($resolved ? 'Marked as done.' : 'Reopened.');
    }

    /**
     * Batch actions on Messages › Outbox (owner, 2026-12-15: "batch actions for
     * the queued messages"; "send it right away via a button"). `send` gives
     * the ticked texts to the phone now, through the same pipeline and gates;
     * `stop` cancels them. A text the phone already has goes at the phone's
     * own pace and cannot be called back; the result says how many.
     *
     * @param list<string> $messageIds
     */
    public function outboxBatch(StaffUser $actor, string $action, array $messageIds, int $now): ActionResult
    {
        $messageIds = array_values(array_unique(array_filter($messageIds, static fn ($id): bool => is_string($id) && preg_match('/^msg_[A-Za-z0-9_\-]{1,120}$/', $id) === 1)));
        if ($messageIds === []) {
            return ActionResult::refused('Tick at least one text first.');
        }
        if ($action === 'send') {
            if (!$actor->role->canConfigure()) {
                return ActionResult::refused('Only a supervisor or admin can send texts from the Outbox.');
            }
            $r = $this->app->queuedTexts->sendNow($messageIds, $now);
            $given = $r['handed'] + $r['reissued'] + $r['reworded'];
            $parts = [$given === 1 ? '1 text given to the phone.' : $given . ' texts given to the phone.'];
            $words = [
                'expired' => '%d old reply or question marked expired, not sent.',
                'stopped' => '%d stopped (text off, order moved on, or opted out).',
            ];
            foreach ($words as $key => $w) {
                if ($r[$key] > 0) {
                    $parts[] = sprintf($w, $r[$key]);
                }
            }
            $held = $r['held'];
            foreach ([
                QueuedTexts::ON_PHONE => '%d already on the phone, sending in turn.',
                QueuedTexts::TEST_MODE => '%d held by test mode.',
                QueuedTexts::SENDING_OFF => '%d held because sending is off.',
                QueuedTexts::NO_PHONE => '%d held because no phone is connected.',
            ] as $key => $w) {
                if (($held[$key] ?? 0) > 0) {
                    $parts[] = sprintf($w, $held[$key]);
                }
            }
            $this->app->staffAudit->record($actor, 'OUTBOX_SEND_NOW', 'outbox', '', sprintf('%d ticked, %d given to the phone', count($messageIds), $given), $now);

            return ActionResult::ok(implode(' ', $parts));
        }
        if ($action === 'stop') {
            if (!$actor->role->canAct()) {
                return ActionResult::refused('Your role can look but not act.');
            }
            $r = $this->app->queuedTexts->stop($messageIds, $actor->email);
            $this->app->staffAudit->record($actor, 'OUTBOX_STOP', 'outbox', '', sprintf('%d ticked, %d stopped, %d already on the phone', count($messageIds), $r['stopped'], $r['onPhone']), $now);

            return ActionResult::ok(($r['stopped'] === 1 ? '1 text will not be sent.' : $r['stopped'] . ' texts will not be sent.')
                . ($r['onPhone'] > 0 ? sprintf(' %d already on the phone could not be called back.', $r['onPhone']) : ''));
        }

        return ActionResult::refused('Unknown action.');
    }

    /** The customer asked a person to stop texting them. Permanent for staff (§9.4). */
    public function optOut(StaffUser $actor, string $customerId, int $now): ActionResult
    {
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        $customer = $this->app->customers->find($customerId);
        if ($customer === null) {
            return ActionResult::refused('No such customer.');
        }
        if ($customer->suppressed) {
            return ActionResult::ok('This customer was already opted out.');
        }
        $cancelled = $this->app->suppression->suppress($customer, $now, 'customer asked staff to stop texting');
        $this->app->staffAudit->record($actor, 'OPT_OUT', 'customer', $customerId, sprintf('%d queued text(s) cancelled', $cancelled), $now);

        return ActionResult::ok(sprintf('Opted out. No more texts will go to this customer (%d waiting text(s) cancelled).', $cancelled));
    }

    public function closeIntervention(StaffUser $actor, string $interventionId, bool $resolved, string $note, int $now): ActionResult
    {
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        $note = mb_substr(trim($note), 0, 300);
        if ($note === '') {
            $note = $resolved ? 'resolved by staff' : 'could not be resolved';
        }
        $intervention = $this->app->interventions->find($interventionId);
        if ($intervention === null) {
            return ActionResult::refused('No such case.');
        }
        if (!$intervention->isOpen()) {
            return ActionResult::refused('This case is already closed.');
        }
        $resolved
            ? $this->app->interventionService->resolve($interventionId, $actor->email, $note, $now)
            : $this->app->interventionService->fail($interventionId, $actor->email, $note, $now);
        $this->app->staffAudit->record($actor, $resolved ? 'RESOLVE_CASE' : 'FAIL_CASE', 'intervention', $interventionId, $note, $now);

        return ActionResult::ok($resolved ? 'Case resolved.' : 'Case closed as not resolved.');
    }

    /**
     * Saves an edited template as a new version.
     *
     * Checked by rendering it with sample values first: a template that would
     * fail to render - an unknown placeholder, a link, too long - is never
     * saved, so a typo cannot silently stop a category of texts.
     */
    public function editTemplate(StaffUser $actor, string $templateId, string $body, bool $enabled, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can edit templates.');
        }
        $template = $this->app->templates->find($templateId);
        if ($template === null) {
            return ActionResult::refused('No such template.');
        }
        $body = SmsText::tidy($body);
        if ($body === '') {
            return ActionResult::refused('The text cannot be empty.');
        }

        $check = self::previewTemplate($template, $body);
        if (!$check['ok']) {
            return ActionResult::refused('Not saved: ' . $check['message']);
        }
        if ($body === $template->body && $enabled === $template->enabled) {
            return ActionResult::ok('No changes.');
        }

        $next = $body === $template->body ? $template : $template->withBody($body, $actor->email, $now);
        if ($enabled !== $template->enabled) {
            $next = $next->withEnabled($enabled, $actor->email, $now);
            // withBody and withEnabled each bump the version; one edit is one version.
            $next = new SmsTemplate(
                $next->templateId, $next->category, $next->name, $next->description, $next->language, $next->body,
                $next->variables, $next->messageClass, $next->expectedReplyContext, $next->enabled, $next->maxLength,
                $template->version + 1, $next->createdAtMillis, $now, $actor->email,
            );
        }
        $this->app->templates->save($next);
        if ($enabled !== $template->enabled) {
            $this->switchWordings($templateId, $enabled, $actor->email, $now); // one switch for both wordings
        }
        $this->app->staffAudit->record($actor, 'EDIT_TEMPLATE', 'template', $templateId, sprintf('v%d, %s', $next->version, $next->enabled ? 'on' : 'off'), $now);

        return ActionResult::ok($next->enabled ? 'Saved. New texts use this wording.' : 'Saved. This text is off and will not be sent.');
    }

    /** The variables a staff-written text may use, with what each holds. */
    public const CUSTOM_VARIABLES = [
        'store_name' => 'The store name. Every text starts with it: customers see only a mobile number',
        'customer_name' => 'The customer\'s name',
        'order_number' => 'The order number the customer knows',
        'item_summary' => 'What was ordered ("1 item" for a store that hides product names)',
        'total_payable' => 'Cash due at the door, like PHP 1499.00',
        'delivery_address' => 'Barangay, city and province',
        'full_address' => 'Street line, barangay, city and province',
        'tracking_number' => 'The J&T tracking number. The text is not sent until the order has one',
        'support_contact' => 'How to get help ("reply HELP")',
    ];

    /**
     * A new text written on the SMS templates screen (owner, 2026-12-15),
     * with a Tagalog wording for Luzon and an English one for the Visayas and
     * Mindanao; either may be left out, and then everyone gets the other. It
     * is sent only by an automation that names it, so it can never take the
     * place of a built-in text. The same checks as an edit: the store name
     * first, no links, only the variables listed, GSM-7 characters.
     */
    public function createTemplate(StaffUser $actor, string $name, string $tagalog, string $english, bool $enabled, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can add texts.');
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 60) {
            return ActionResult::refused('Give the text a name of 1-60 characters, so staff can pick it in an automation.');
        }
        foreach ($this->app->templates->all() as $t) {
            if (mb_strtolower($t->name) === mb_strtolower($name)) {
                return ActionResult::refused('A text with that name already exists.');
            }
        }
        $bodies = array_filter([
            TextLanguage::TAGALOG => self::tidyWording($tagalog),
            TextLanguage::ENGLISH => self::tidyWording($english),
        ], static fn (string $b): bool => $b !== '');
        if ($bodies === []) {
            return ActionResult::refused('Write the Tagalog wording, the English wording, or both.');
        }
        $group = 'tpl_c_' . bin2hex(random_bytes(4));
        $made = [];
        foreach ($bodies as $language => $body) {
            $template = $this->customWording($group, $name, $language, $body, $enabled, $actor->email, $now);
            if (!$template instanceof SmsTemplate) {
                return ActionResult::refused(TextLanguage::label($language) . ' wording: ' . $template);
            }
            $made[] = $template;
        }
        foreach ($made as $template) {
            $this->app->templates->save($template);
        }
        $this->app->staffAudit->record($actor, 'ADD_TEMPLATE', 'template', $group,
            sprintf('%s (%s), %s', $name, implode(' and ', array_map(TextLanguage::label(...), array_keys($bodies))), $enabled ? 'on' : 'off'), $now);
        $only = count($bodies) === 1
            ? sprintf(' It has only the %s wording, so every customer gets that one.', TextLanguage::label((string) array_key_first($bodies)))
            : '';

        return ActionResult::created(sprintf('"%s" added.%s To send it, make an automation that uses it.', $name, $only), $made[0]->templateId);
    }

    /**
     * The missing wording of a text: English for one written only in Tagalog,
     * or the other way round. It starts on or off as the text is.
     */
    public function addWording(StaffUser $actor, string $templateId, string $language, string $body, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can edit texts.');
        }
        $existing = $this->app->templates->find($templateId);
        if ($existing === null) {
            return ActionResult::refused('No such text.');
        }
        if (!isset(TextLanguage::ALL[$language])) {
            return ActionResult::refused('Pick Tagalog or English.');
        }
        $group = TextLanguage::groupOf($templateId);
        $id = TextLanguage::idFor($group, $language);
        if ($this->app->templates->find($id) !== null) {
            return ActionResult::refused('This text already has a ' . TextLanguage::label($language) . ' wording. Edit that one instead.');
        }
        $body = self::tidyWording($body);
        if ($body === '') {
            return ActionResult::refused('The text cannot be empty.');
        }
        if ($existing->category === TemplateCategory::CUSTOM) {
            $template = $this->customWording($group, $existing->name, $language, $body, $existing->enabled, $actor->email, $now);
            if (!$template instanceof SmsTemplate) {
                return ActionResult::refused('Not saved: ' . $template);
            }
        } else {
            $template = new SmsTemplate(
                $id, $existing->category, $existing->name, $existing->description, $language, $body,
                $existing->variables, $existing->messageClass, $existing->expectedReplyContext, $existing->enabled,
                $existing->maxLength, 1, $now, $now, $actor->email,
            );
            $check = self::previewTemplate($template);
            if (!$check['ok']) {
                return ActionResult::refused('Not saved: ' . $check['message']);
            }
        }
        $this->app->templates->save($template);
        $this->app->staffAudit->record($actor, 'ADD_TEMPLATE', 'template', $id, $existing->name . ', ' . TextLanguage::label($language) . ' wording', $now);

        return ActionResult::created(sprintf('%s wording added to "%s".', TextLanguage::label($language), $existing->name), $id);
    }

    /**
     * One wording of a staff-written text, or why it cannot be one.
     */
    private function customWording(string $group, string $name, string $language, string $body, bool $enabled, string $by, int $now): SmsTemplate|string
    {
        if (!str_starts_with($body, '{{store_name}}')) {
            return 'Start the text with {{store_name}}: customers see only a mobile number, so the store name tells them who is texting.';
        }
        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $body, $m);
        $used = array_values(array_unique($m[1]));
        $unknown = array_diff($used, array_keys(self::CUSTOM_VARIABLES));
        if ($unknown !== []) {
            return sprintf('Unknown variable %s. Use only the ones listed.', '{{' . implode('}}, {{', $unknown) . '}}');
        }
        $template = new SmsTemplate(
            templateId: TextLanguage::idFor($group, $language),
            category: TemplateCategory::CUSTOM,
            name: $name,
            description: 'Written by ' . $by . '. Sent only by an automation that uses it.',
            language: $language,
            body: $body,
            variables: array_map(static fn (string $v): TemplateVariable => TemplateVariable::required($v, self::CUSTOM_VARIABLES[$v]), $used),
            messageClass: \Rts\Domain\Template\MessageClass::TRANSACTIONAL,
            expectedReplyContext: ExpectedReplyContext::NONE,
            enabled: $enabled,
            maxLength: 480,
            version: 1,
            createdAtMillis: $now,
            updatedAtMillis: $now,
            updatedBy: $by,
        );
        $check = self::previewTemplate($template);

        return $check['ok'] ? $template : $check['message'];
    }

    /** The wording as typed, line breaks kept (owner, 2026-12-30); see SmsText. */
    private static function tidyWording(string $body): string
    {
        return SmsText::tidy($body);
    }

    /** @return list<SmsTemplate> every wording of the text this template belongs to */
    public function wordingsOf(string $templateId): array
    {
        $group = TextLanguage::groupOf($templateId);
        $found = [];
        foreach ($this->app->templates->all() as $t) {
            if (TextLanguage::groupOf($t->templateId) === $group) {
                $found[] = $t;
            }
        }

        return $found;
    }

    private function switchWordings(string $templateId, bool $enabled, string $by, int $now): void
    {
        foreach ($this->wordingsOf($templateId) as $t) {
            if ($t->templateId !== $templateId && $t->enabled !== $enabled) {
                $this->app->templates->save($t->withEnabled($enabled, $by, $now));
            }
        }
    }

    /** The on/off switch on the SMS templates list: both wordings at once. */
    public function setTemplateEnabled(StaffUser $actor, string $templateId, bool $enabled, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can switch texts on or off.');
        }
        $template = $this->app->templates->find($templateId);
        if ($template === null) {
            return ActionResult::refused('No such text.');
        }
        $changed = false;
        foreach ($this->wordingsOf($templateId) as $t) {
            if ($t->enabled !== $enabled) {
                $this->app->templates->save($t->withEnabled($enabled, $actor->email, $now));
                $changed = true;
            }
        }
        if (!$changed) {
            return ActionResult::ok('Nothing to change.');
        }
        $this->app->staffAudit->record($actor, 'EDIT_TEMPLATE', 'template', $templateId, $enabled ? 'switched on' : 'switched off', $now);

        return ActionResult::ok(sprintf('"%s" is %s.', $template->name, $enabled ? 'on' : 'off'));
    }

    /** @return list<string> names of the automations that send this text */
    public function automationsUsing(SmsTemplate $template): array
    {
        return array_map(static fn ($a): string => $a->name, $this->automationsSending($template));
    }

    /** @return list<\Rts\Domain\Automation\Automation> the automations that send this text, on or off */
    public function automationsSending(SmsTemplate $template): array
    {
        $group = TextLanguage::groupOf($template->templateId);
        $found = [];
        foreach ($this->app->automations->all() as $a) {
            foreach ($a->actions as $action) {
                $byId = (string) $action->parameter('template_id', '');
                $byCategory = (string) $action->parameter('template_category', '');
                if (($byId !== '' && TextLanguage::groupOf($byId) === $group)
                    || ($byId === '' && $template->category !== TemplateCategory::CUSTOM && $byCategory === $template->category->value)) {
                    $found[] = $a;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Moves a text, both wordings, to the recycle bin (owner, 2026-12-15:
     * "function where we can delete an sms template and automation"; "the
     * turned off sms templates can't be deleted... create a recycle bin").
     * Not while a switched-on automation sends it. Switched-off automations
     * that send it go to the bin with it, as one entry, so nothing is left
     * pointing at a text that is gone, and restoring brings both back. A
     * built-in text is remembered as removed, so `install` does not add it
     * back while it is in the bin. Texts already sent keep their record.
     */
    public function deleteTemplate(StaffUser $actor, string $templateId, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can remove texts.');
        }
        $template = $this->app->templates->find($templateId);
        if ($template === null) {
            return ActionResult::refused('No such text.');
        }
        $senders = $this->automationsSending($template);
        $on = array_values(array_filter($senders, static fn ($a): bool => $a->enabled));
        if ($on !== []) {
            return ActionResult::refused(sprintf(
                'The automation%s %s %s on and send%s this text. Switch %s off or remove %s first.',
                count($on) === 1 ? '' : 's',
                '"' . implode('", "', array_map(static fn ($a): string => $a->name, $on)) . '"',
                count($on) === 1 ? 'is' : 'are',
                count($on) === 1 ? 's' : '',
                count($on) === 1 ? 'it' : 'them',
                count($on) === 1 ? 'it' : 'them',
            ));
        }
        $wordings = $this->wordingsOf($templateId);
        $rows = ['sms_templates' => [], 'automations' => []];
        foreach ($wordings as $t) {
            $rows['sms_templates'][] = $this->app->recycleBin->rowOf('sms_templates', $t->templateId);
        }
        foreach ($senders as $a) {
            $rows['automations'][] = $this->app->recycleBin->rowOf('automations', $a->automationId);
        }
        $rows = array_map(static fn (array $list): array => array_values(array_filter($list)), $rows);
        $this->app->recycleBin->put(\Rts\Infrastructure\Persistence\RecycleBin::TEXT, $template->name, array_filter($rows), $actor->email, $now);

        foreach ($wordings as $t) {
            $this->app->templates->delete($t->templateId);
            if ($t->category !== TemplateCategory::CUSTOM) {
                $this->app->removedDefaults->add($t->templateId, \Rts\Infrastructure\Persistence\RemovedDefaults::TEXT, $actor->email, $now);
            }
        }
        foreach ($senders as $a) {
            $this->app->automations->delete($a->automationId);
            if (!str_starts_with($a->automationId, 'auto_c_')) {
                $this->app->removedDefaults->add($a->automationId, \Rts\Infrastructure\Persistence\RemovedDefaults::AUTOMATION, $actor->email, $now);
            }
        }
        $with = $senders === [] ? '' : sprintf(
            ', with the switched-off automation%s %s that sent it',
            count($senders) === 1 ? '' : 's',
            '"' . implode('", "', array_map(static fn ($a): string => $a->name, $senders)) . '"',
        );
        $this->app->staffAudit->record($actor, 'DELETE_TEMPLATE', 'template', TextLanguage::groupOf($templateId), $template->name . $with, $now);
        $note = ($button = $template->category->sentByButton()) !== null
            ? sprintf(' The "%s" button will say so until it is restored.', $button)
            : '';

        return ActionResult::ok(sprintf('"%s" moved to the recycle bin%s.%s', $template->name, $with, $note));
    }

    /** Removes one wording of a text that has both; everyone then gets the other. */
    public function deleteWording(StaffUser $actor, string $templateId, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can remove texts.');
        }
        $template = $this->app->templates->find($templateId);
        if ($template === null) {
            return ActionResult::refused('No such text.');
        }
        if (count($this->wordingsOf($templateId)) < 2) {
            return ActionResult::refused('This is the text\'s only wording. Remove the whole text instead.');
        }
        $this->app->recycleBin->put(
            \Rts\Infrastructure\Persistence\RecycleBin::TEXT,
            sprintf('%s (%s wording)', $template->name, TextLanguage::label($template->language)),
            ['sms_templates' => [$this->app->recycleBin->rowOf('sms_templates', $templateId)]],
            $actor->email,
            $now,
        );
        $this->app->templates->delete($templateId);
        if ($template->category !== TemplateCategory::CUSTOM) {
            $this->app->removedDefaults->add($templateId, \Rts\Infrastructure\Persistence\RemovedDefaults::TEXT, $actor->email, $now);
        }
        $this->app->staffAudit->record($actor, 'DELETE_TEMPLATE', 'template', $templateId, $template->name . ', ' . TextLanguage::label($template->language) . ' wording', $now);

        return ActionResult::ok(sprintf('%s wording of "%s" moved to the recycle bin. Every customer now gets the %s one.',
            TextLanguage::label($template->language), $template->name, TextLanguage::label(TextLanguage::other($template->language))));
    }

    /**
     * Brings back, as first shipped, the built-in texts or automations that
     * were deleted for good (or removed before the recycle bin existed).
     * Ones still in the bin are left there: restore those from the bin.
     */
    public function restoreRemoved(StaffUser $actor, string $kind, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can bring texts back.');
        }
        if (!in_array($kind, [\Rts\Infrastructure\Persistence\RemovedDefaults::TEXT, \Rts\Infrastructure\Persistence\RemovedDefaults::AUTOMATION], true)) {
            return ActionResult::refused('Nothing to bring back.');
        }
        $ids = $this->deletedForGood($kind);
        if ($ids === []) {
            return ActionResult::ok('Nothing was deleted for good.');
        }
        foreach ($ids as $id) {
            $this->app->removedDefaults->forget($id);
        }
        (new TestOrders($this->app))->installDefaults($now);
        $what = $kind === \Rts\Infrastructure\Persistence\RemovedDefaults::TEXT ? 'text wording' : 'automation';
        $this->app->staffAudit->record($actor, 'RESTORE_DEFAULTS', strtolower($kind), implode(',', $ids), sprintf('%d %s(s)', count($ids), $what), $now);

        return ActionResult::ok(sprintf('%d built-in %s(s) brought back as first shipped.', count($ids), $what));
    }

    /** Built-in ids removed and no longer in the recycle bin. @return list<string> */
    public function deletedForGood(string $kind): array
    {
        $held = $this->app->recycleBin->heldIds();

        return array_values(array_diff($this->app->removedDefaults->ids($kind), $held));
    }

    /**
     * Puts a recycle-bin entry back as it was when removed. An automation
     * whose text is also in the bin brings that text back with it.
     */
    public function restoreFromBin(StaffUser $actor, string $binId, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can restore.');
        }
        $entry = $this->app->recycleBin->find($binId);
        if ($entry === null) {
            return ActionResult::refused('It is no longer in the recycle bin.');
        }
        $restored = $this->app->recycleBin->restore($binId);
        if (is_string($restored)) {
            return ActionResult::refused($restored);
        }
        $names = [$entry['name']];
        // An automation needs its text: bring back a text it sends from the bin too.
        foreach ($entry['rows']['automations'] ?? [] as $row) {
            $a = $this->app->automations->find((string) $row['automation_id']);
            foreach ($a?->actions ?? [] as $action) {
                $id = (string) $action->parameter('template_id', '');
                if ($id === '' || $this->app->templates->find($id) !== null) {
                    continue;
                }
                $holder = $this->app->recycleBin->findHolding($id);
                if ($holder !== null && is_array($more = $this->app->recycleBin->restore($holder['binId']))) {
                    $restored = array_merge($restored, $more);
                    $names[] = $holder['name'];
                }
            }
        }
        foreach ($restored as $id) {
            $this->app->removedDefaults->forget($id);
        }
        $this->app->staffAudit->record($actor, 'RESTORE_FROM_BIN', strtolower($entry['kind']), implode(',', $restored), implode(', ', $names), $now);

        return ActionResult::ok(sprintf('"%s" restored%s.', $entry['name'],
            count($names) > 1 ? ', with its text "' . implode('", "', array_slice($names, 1)) . '"' : ''));
    }

    /**
     * Empties one recycle-bin entry for good. A built-in text or automation
     * stays removed (`install` does not add it back) until "bring back as
     * first shipped".
     */
    public function deleteForever(StaffUser $actor, string $binId, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can delete for good.');
        }
        $entry = $this->app->recycleBin->find($binId);
        if ($entry === null || !$this->app->recycleBin->forget($binId)) {
            return ActionResult::refused('It is no longer in the recycle bin.');
        }
        $this->app->staffAudit->record($actor, 'DELETE_FOREVER', strtolower($entry['kind']), implode(',', $entry['ids']), $entry['name'], $now);

        return ActionResult::ok(sprintf('"%s" deleted for good.', $entry['name']));
    }

    /**
     * The wording one island group gets (owner, 2026-12-15: "a switcher if we
     * want to switch back to tagalog dialect for non-luzon customers and
     * vice-versa"). Wording only: who is texted is unchanged. The province
     * exceptions and a per-customer choice still win over it.
     */
    public function setAreaLanguage(StaffUser $actor, string $group, string $language, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can change which wording an area gets.');
        }
        if (!isset(TextLanguage::DEFAULT_AREAS[$group]) || !isset(TextLanguage::ALL[$language])) {
            return ActionResult::refused('Pick an area and Tagalog or English.');
        }
        if (($this->app->areaLanguages->all()[$group] ?? null) === $language) {
            return ActionResult::ok('Nothing to change.');
        }
        $this->app->areaLanguages->set($group, $language, $actor->email, $now);
        $this->app->staffAudit->record($actor, 'AREA_TEXT_LANGUAGE', 'area', $group, TextLanguage::label($language), $now);

        return ActionResult::ok(sprintf('Customers in %s now get the %s wording. Texts already waiting keep theirs.', $group === 'Luzon' ? 'Luzon' : 'the ' . $group, TextLanguage::label($language)));
    }

    /**
     * The wording one customer's texts use (owner, 2026-12-15): by their
     * delivery province, or Tagalog or English whatever the province, for
     * a customer who replied in the other language.
     */
    public function setCustomerLanguage(StaffUser $actor, string $customerId, string $language, int $now): ActionResult
    {
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        $customer = $this->app->customers->find($customerId);
        if ($customer === null) {
            return ActionResult::refused('No such customer.');
        }
        if ($language !== '' && !isset(TextLanguage::ALL[$language])) {
            return ActionResult::refused('Pick by area, Tagalog or English.');
        }
        $value = $language === '' ? null : $language;
        if ($value === $customer->textLanguage) {
            return ActionResult::ok('Nothing to change.');
        }
        $this->app->customers->setTextLanguage($customerId, $value);
        $label = $value === null ? 'by area' : TextLanguage::label($value);
        $this->app->staffAudit->record($actor, 'CUSTOMER_TEXT_LANGUAGE', 'customer', $customerId, $label, $now);

        return ActionResult::ok($value === null
            ? 'This customer\'s texts follow their delivery province again.'
            : sprintf('This customer\'s texts are now in %s.', $label));
    }

    /**
     * Switches a customer's Priority marker (owner, 2026-12-21): 'on', 'off',
     * or 'auto' to follow their delivered orders again. Logged.
     */
    public function setCustomerPriority(StaffUser $actor, string $customerId, string $choice, int $now): ActionResult
    {
        if (!$actor->role->canAct()) {
            return ActionResult::refused('Your role can look but not act.');
        }
        if ($this->app->customers->find($customerId) === null) {
            return ActionResult::refused('No such customer.');
        }
        $value = match ($choice) {
            'on' => true,
            'off' => false,
            'auto' => null,
            default => 'bad',
        };
        if ($value === 'bad') {
            return ActionResult::refused('Choose on, off or automatic.');
        }
        if ($this->app->priority->status($customerId)['chosen'] === $value) {
            return ActionResult::ok('Nothing to change.');
        }
        $this->app->priority->set($customerId, $value);
        $this->app->staffAudit->record($actor, 'CUSTOMER_PRIORITY', 'customer', $customerId, $choice, $now);
        $status = $this->app->priority->status($customerId);

        return ActionResult::ok(match (true) {
            $value === true => 'Marked as a priority customer.',
            $value === false => 'No longer a priority customer.',
            default => $status['on'] ? 'Priority is automatic again: on, for a past buyer.' : 'Priority is automatic again: off until they have a delivered order.',
        });
    }

    /**
     * The text a template would produce for a sample order.
     *
     * @return array{ok:bool,message:string,body:string,segments:int}
     */
    public static function previewTemplate(SmsTemplate $template, ?string $body = null): array
    {
        $candidate = new SmsTemplate(
            $template->templateId, $template->category, $template->name, $template->description, $template->language,
            $body ?? $template->body, $template->variables, $template->messageClass, $template->expectedReplyContext,
            true, $template->maxLength, $template->version, $template->createdAtMillis, $template->updatedAtMillis, $template->updatedBy,
        );
        $render = (new TemplateRenderer())->render($candidate, self::SAMPLE_VALUES);
        if (!$render->ok) {
            return ['ok' => false, 'message' => $render->failureReason, 'body' => '', 'segments' => 0];
        }

        return ['ok' => true, 'message' => '', 'body' => $render->body, 'segments' => $render->segments?->segments ?? 0];
    }

    /** Made-up values for previews. Not a real customer. */
    public const SAMPLE_VALUES = [
        'store_name' => 'VELOTIX',
        'customer_name' => 'Juan',
        'order_number' => '127480',
        'item_summary' => 'Rice cooker 1.8L and 1 more',
        'total_payable' => 'PHP 1499.00',
        'delivery_address' => 'San Isidro, Quezon City, Metro Manila',
        'full_address' => 'Blk 5 Lot 12 Phase 2, San Isidro, Quezon City, Metro Manila',
        'support_contact' => 'reply HELP',
        'tracking_number' => '7801234567890',
    ];

    // --- stores -----------------------------------------------------------

    public function saveStore(StaffUser $actor, ?string $storeId, string $name, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can manage stores.');
        }
        $valid = Store::validName($name);
        if ($valid === null) {
            return ActionResult::refused('Use 1-40 letters, numbers, spaces, & \' - or _. No dots: a store name must not look like a web address.');
        }
        $existing = $storeId !== null && $storeId !== '' ? $this->app->stores->find($storeId) : null;
        foreach ($this->app->stores->all() as $other) {
            if (mb_strtolower($other->name) === mb_strtolower($valid) && $other->storeId !== $existing?->storeId) {
                return ActionResult::refused('A store with that name already exists.');
            }
        }
        $store = new Store(
            $existing?->storeId ?? 'sto_' . bin2hex(random_bytes(6)),
            $valid,
            $existing?->sourceKeys ?? [],
            $existing?->createdAtMillis ?? $now,
            $now,
            $actor->email,
            $existing?->hideItems ?? false,
        );
        $this->app->stores->save($store);
        $this->app->staffAudit->record($actor, $existing === null ? 'ADD_STORE' : 'RENAME_STORE', 'store', $store->storeId, $valid, $now);

        return ActionResult::ok($existing === null ? 'Store added. Now link its order sources below.' : 'Store renamed.');
    }

    /**
     * The store's privacy switch: its texts say "1 item" instead of naming the
     * product. Applies to texts rendered from now on; one already queued keeps
     * its wording.
     */
    public function setStoreHidesItems(StaffUser $actor, string $storeId, bool $hide, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can manage stores.');
        }
        $store = $this->app->stores->find($storeId);
        if ($store === null) {
            return ActionResult::refused('No such store.');
        }
        if ($store->hideItems === $hide) {
            return ActionResult::ok($hide ? 'Product names are already hidden.' : 'Product names are already shown.');
        }
        $this->app->stores->save(new Store(
            $store->storeId,
            $store->name,
            $store->sourceKeys,
            $store->createdAtMillis,
            $now,
            $actor->email,
            $hide,
        ));
        $this->app->staffAudit->record(
            $actor,
            'STORE_PRIVATE_TEXTS',
            'store',
            $store->storeId,
            $store->name . ($hide ? ': product names hidden in texts' : ': product names shown in texts'),
            $now,
        );

        return ActionResult::ok($hide
            ? sprintf('%s texts now say "1 item" instead of the product name.', $store->name)
            : sprintf('%s texts name the product again.', $store->name));
    }

    public function deleteStore(StaffUser $actor, string $storeId, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can manage stores.');
        }
        $store = $this->app->stores->find($storeId);
        if ($store === null) {
            return ActionResult::refused('No such store.');
        }
        $this->app->stores->delete($storeId);
        $this->app->staffAudit->record($actor, 'DELETE_STORE', 'store', $storeId, $store->name, $now);

        return ActionResult::ok('Store removed. Its orders go back to "no store".');
    }

    public function linkSource(StaffUser $actor, string $sourceKey, string $storeId, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can manage stores.');
        }
        if (!array_key_exists($sourceKey, $this->app->stores->orderCountsByKey())) {
            return ActionResult::refused('That source has not been seen on any order.');
        }
        if ($storeId === '') {
            $this->app->stores->unassignKey($sourceKey);
            $this->app->staffAudit->record($actor, 'UNLINK_SOURCE', 'store', $sourceKey, '', $now);

            return ActionResult::ok('Source unlinked.');
        }
        $store = $this->app->stores->find($storeId);
        if ($store === null) {
            return ActionResult::refused('No such store.');
        }
        $this->app->stores->assignKey($sourceKey, $storeId);
        $this->app->staffAudit->record($actor, 'LINK_SOURCE', 'store', $storeId, $sourceKey, $now);

        return ActionResult::ok(sprintf('Linked to %s. New texts for these orders start with "%s:".', $store->name, $store->name));
    }

    /**
     * Clears the platform's copy of every order from one page/account name,
     * for a checkout name that is no longer used. Admin only. Pancake is not
     * touched; orders with real customer contact stay (see SourceOrderPurge).
     */
    public function clearSourceOrders(StaffUser $actor, string $sourceKey, int $now): ActionResult
    {
        if (!$actor->role->canAdminister()) {
            return ActionResult::refused('Only an admin can clear stored orders.');
        }
        if (!array_key_exists($sourceKey, $this->app->stores->orderCountsByKey())) {
            return ActionResult::refused('No stored order comes from that page.');
        }
        $result = $this->app->sourcePurge->purge([$sourceKey], 'staff:' . $actor->email, $now);
        $this->app->staffAudit->record(
            $actor,
            'CLEAR_SOURCE_ORDERS',
            'source',
            $sourceKey,
            sprintf('%d cleared, %d kept, %d customers removed', $result['cleared'], $result['kept'], $result['customersRemoved']),
            $now,
        );

        return ActionResult::ok(sprintf(
            'Cleared %d order%s from %s.%s Nothing was changed in Pancake.',
            $result['cleared'],
            $result['cleared'] === 1 ? '' : 's',
            \Rts\Infrastructure\Http\Template::source($sourceKey),
            $result['kept'] > 0 ? sprintf(' %d kept because the customer was texted or replied.', $result['kept']) : '',
        ));
    }

    // --- automations ------------------------------------------------------

    /**
     * Saves an automation's on/off and its extra rules (owner, 2026-12-14).
     * Supervisor or admin. The shipped rules stay; one save is one new
     * version, and the run log names the version that ran.
     *
     * @param array<string,mixed> $input the posted form
     */
    public function saveAutomation(StaffUser $actor, string $automationId, array $input, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can change automations.');
        }
        $a = $this->app->automations->find($automationId);
        if ($a === null) {
            return ActionResult::refused('No such automation.');
        }
        // Only the on/off switch sends `enabled`; saving rules leaves it as it is.
        $enabled = array_key_exists('enabled', $input) ? $input['enabled'] === '1' : $a->enabled;
        $conditions = isset($input['rules']) ? AutomationRules::apply(
            $a->conditions,
            $input,
            array_map(static fn ($s): string => $s->storeId, $this->app->stores->all()),
        ) : $a->conditions;
        if (is_string($conditions)) {
            return ActionResult::refused($conditions);
        }
        $same = $enabled === $a->enabled
            && json_encode(array_map(static fn ($c) => $c->toArray(), $conditions)) === json_encode(array_map(static fn ($c) => $c->toArray(), $a->conditions));
        if ($same) {
            return ActionResult::ok('Nothing to change.');
        }

        $this->app->automations->save(new \Rts\Domain\Automation\Automation(
            $a->automationId, $a->name, $a->description, $enabled, $a->trigger, $conditions, $a->actions,
            $a->delay, $a->priority, $a->maxRetries, $a->retryBackoff, $a->rateLimit, $a->idempotencyKeyTemplate,
            $a->version + 1, $a->createdAtMillis, $now, 'staff:' . $actor->email,
        ));
        $extra = count(array_filter($conditions, AutomationRules::isEditable(...)));
        $this->app->staffAudit->record($actor, 'EDIT_AUTOMATION', 'automation', $a->automationId,
            sprintf('%s, %d extra rule%s', $enabled ? 'on' : 'off', $extra, $extra === 1 ? '' : 's'), $now);

        return ActionResult::ok(sprintf('Saved. %s is %s.', $a->name, $enabled ? 'on' : 'off'));
    }

    /**
     * The statuses an automation made on the screen can start from: the ones
     * the Pancake sync actually reaches. Statuses only a courier feed would
     * report (on its way, out for delivery, failed attempt) are left out
     * until there is one, so nobody builds an automation that never runs.
     */
    public const CREATABLE_TRIGGERS = [
        'ORDER_CREATED', 'ORDER_CONFIRMED', 'ORDER_PROCESSING', 'ORDER_PACKED',
        'COURIER_HANDOVER', 'DELIVERED', 'RTS', 'ORDER_CANCELLED',
    ];

    /**
     * A new automation made on the Automations screen (owner, 2026-12-15):
     * when an order reaches a status, send one text. It carries the rules
     * every built-in one does - never to someone who opted out; after the
     * first text, only orders that got it; a cancelled text never to someone
     * who said they did not order - and the send gates still decide whether a
     * text leaves. More rules are added on its own page.
     */
    public function createAutomation(StaffUser $actor, string $name, string $trigger, string $templateId, bool $enabled, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can add automations.');
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 60) {
            return ActionResult::refused('Give the automation a name of 1-60 characters.');
        }
        $when = \Rts\Domain\Automation\AutomationTrigger::tryFrom($trigger);
        if ($when === null || !in_array($when->value, self::CREATABLE_TRIGGERS, true)) {
            return ActionResult::refused('Pick when it should run from the list.');
        }
        $template = $this->app->templates->find($templateId);
        if ($template === null) {
            return ActionResult::refused('Pick a text from the list.');
        }
        if ($template->expectedReplyContext !== ExpectedReplyContext::NONE) {
            return ActionResult::refused(sprintf('"%s" asks the customer a question and is sent only by a person. Pick another text.', $template->name));
        }

        $conditions = [new \Rts\Domain\Automation\Condition('customer.suppressed', \Rts\Domain\Automation\ConditionOperator::EQ, false)];
        if ($when !== \Rts\Domain\Automation\AutomationTrigger::ORDER_CREATED) {
            $conditions[] = new \Rts\Domain\Automation\Condition('order.awareness_issued', \Rts\Domain\Automation\ConditionOperator::EQ, true);
        }
        if ($when === \Rts\Domain\Automation\AutomationTrigger::ORDER_CANCELLED) {
            $conditions[] = new \Rts\Domain\Automation\Condition('order.customer_denied_order', \Rts\Domain\Automation\ConditionOperator::EQ, false);
        }
        $automation = new \Rts\Domain\Automation\Automation(
            automationId: 'auto_c_' . bin2hex(random_bytes(4)),
            name: $name,
            description: sprintf('Made by %s: sends "%s" at %s.', $actor->email, $template->name, $when->value),
            enabled: $enabled,
            trigger: $when,
            conditions: $conditions,
            actions: [new \Rts\Domain\Automation\Action(\Rts\Domain\Automation\ActionType::SEND_SMS, ['template_id' => $template->templateId])],
            delay: 'PT0S',
            priority: 30,
            maxRetries: 3,
            retryBackoff: 'PT1M',
            rateLimit: [],
            idempotencyKeyTemplate: \Rts\Domain\Automation\Automation::DEFAULT_IDEMPOTENCY_TEMPLATE,
            version: 1,
            createdAtMillis: $now,
            updatedAtMillis: $now,
            updatedBy: 'staff:' . $actor->email,
        );
        $this->app->automations->save($automation);
        $this->app->staffAudit->record($actor, 'ADD_AUTOMATION', 'automation', $automation->automationId,
            sprintf('%s: %s -> "%s", %s', $name, $when->value, $template->name, $enabled ? 'on' : 'off'), $now);

        $note = $template->enabled ? '' : sprintf(' The text "%s" is off, so nothing is sent until it is switched on.', $template->name);

        return ActionResult::created(sprintf('"%s" added%s.%s', $name, $enabled ? ' and on' : ', off', $note), $automation->automationId);
    }

    /**
     * Removes an automation (owner, 2026-12-15), built-in ones included; a
     * built-in one is remembered as removed so `install` does not add it
     * back, and "Bring back" restores it. Its past runs stay in the log.
     */
    public function deleteAutomation(StaffUser $actor, string $automationId, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can remove automations.');
        }
        $a = $this->app->automations->find($automationId);
        if ($a === null) {
            return ActionResult::refused('No such automation.');
        }
        $this->app->recycleBin->put(\Rts\Infrastructure\Persistence\RecycleBin::AUTOMATION, $a->name,
            ['automations' => [$this->app->recycleBin->rowOf('automations', $automationId)]], $actor->email, $now);
        $this->app->automations->delete($automationId);
        if (!str_starts_with($a->automationId, 'auto_c_')) {
            // A built-in one: remembered, so `install` does not add it back.
            $this->app->removedDefaults->add($automationId, \Rts\Infrastructure\Persistence\RemovedDefaults::AUTOMATION, $actor->email, $now);
        }
        $this->app->staffAudit->record($actor, 'DELETE_AUTOMATION', 'automation', $automationId, $a->name, $now);

        return ActionResult::ok(sprintf('"%s" moved to the recycle bin. Its past runs stay in the log.', $a->name));
    }

    // --- safety switches --------------------------------------------------

    /** What each switch's values mean, in the words the Safety screen uses. */
    public const SWITCH_WORDS = [
        GateSettings::SMS_ALLOW_SEND => ['Sending texts', ['true' => 'on', 'false' => 'off']],
        GateSettings::PANCAKE_ALLOW_READS => ['Reading orders from Pancake', ['true' => 'on', 'false' => 'off']],
        GateSettings::SMS_RECIPIENT_SCOPE => ['Texts go to', [Gates::SCOPE_ALLOWLIST => 'test phones only (test mode)', Gates::SCOPE_ALL_CUSTOMERS => 'customers']],
    ];

    /** The value of each switch that lets something happen. Setting it is an admin's call. */
    private const OPENING_VALUE = [
        GateSettings::SMS_ALLOW_SEND => 'true',
        GateSettings::PANCAKE_ALLOW_READS => 'true',
        GateSettings::SMS_RECIPIENT_SCOPE => Gates::SCOPE_ALL_CUSTOMERS,
    ];

    /**
     * Flips one safety switch (owner, 2026-12-14). Switching something **off**
     * is open to a supervisor, so anyone senior can stop texts at once;
     * switching something **on** is an admin's call and needs the person to
     * confirm it. Every change is written to the activity log.
     */
    public function setSafetySwitch(StaffUser $actor, string $name, string $value, bool $confirmed, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can change safety switches.');
        }
        if (!isset(self::SWITCH_WORDS[$name]) || GateSettings::validate($name, $value) === null) {
            return ActionResult::refused('That switch cannot be set from here.');
        }
        [$label, $words] = self::SWITCH_WORDS[$name];
        $current = $this->currentSwitchValue($name);
        if ($current === $value) {
            return ActionResult::ok($label . ' is already ' . $words[$value] . '.');
        }
        $opening = self::OPENING_VALUE[$name] === $value;
        if ($opening && !$actor->role->canAdminister()) {
            return ActionResult::refused('Only an admin can switch this on. Anyone senior can switch it off.');
        }
        if ($opening && !$confirmed) {
            return ActionResult::refused('Nothing changed. Tick the box to confirm first.');
        }

        $this->app->gateSettings->set($name, $value, 'staff:' . $actor->email, $now);
        $this->app->staffAudit->record($actor, 'SAFETY_SWITCH', 'switch', $name, sprintf('%s: %s → %s', $label, $words[$current] ?? $current, $words[$value]), $now);

        return ActionResult::ok($label . ': ' . $words[$value] . '.');
    }

    public const MODE_LIVE = 'LIVE';
    public const MODE_TEST = 'TEST';

    /**
     * The one choice on the Safety screen (owner, 2026-12-14: "it should just
     * have Live and Test Mode. Live is for all customers. Test Mode is for the
     * staff phone").
     *
     * Live: sending on, to every customer. Admin only, confirmed by typing.
     * Test mode: sending on, to the test phones only. Leaving Live for test
     * mode narrows who is reached, so a supervisor may; starting to send at
     * all (from a setup where sending was off) is an admin's call.
     *
     * The recipient scope is always written before sending is opened, so
     * there is no instant at which sending is on with the wider scope by
     * accident.
     */
    public function setTextMode(StaffUser $actor, string $mode, bool $confirmed, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can change this.');
        }
        if ($mode !== self::MODE_LIVE && $mode !== self::MODE_TEST) {
            return ActionResult::refused('That is not a choice here.');
        }
        $gates = $this->app->currentGates();
        $live = $gates->smsAllowSend && $gates->smsToAllCustomers;
        $testing = $gates->smsAllowSend && !$gates->smsToAllCustomers;
        $by = 'staff:' . $actor->email;
        $before = $live ? 'live' : ($testing ? 'test mode' : 'paused');

        if ($mode === self::MODE_LIVE) {
            if ($live) {
                return ActionResult::ok('Texts are already live.');
            }
            if (!$actor->role->canAdminister()) {
                return ActionResult::refused('Only an admin can go live.');
            }
            if (!$confirmed) {
                return ActionResult::refused('Nothing changed. Type LIVE in the box to confirm.');
            }
            $this->app->gateSettings->set(GateSettings::SMS_RECIPIENT_SCOPE, Gates::SCOPE_ALL_CUSTOMERS, $by, $now);
            $this->app->gateSettings->set(GateSettings::SMS_ALLOW_SEND, 'true', $by, $now);
            $this->app->staffAudit->record($actor, 'SAFETY_SWITCH', 'switch', 'TEXT_MODE', sprintf('Texts: %s → live (all customers)', $before), $now);

            return ActionResult::ok('Live. Customers now get their texts.');
        }

        if ($testing) {
            return ActionResult::ok('Test mode is already on.');
        }
        if (!$gates->smsAllowSend && !$actor->role->canAdminister()) {
            return ActionResult::refused('Only an admin can start sending texts.');
        }
        $this->app->gateSettings->set(GateSettings::SMS_RECIPIENT_SCOPE, Gates::SCOPE_ALLOWLIST, $by, $now);
        $this->app->gateSettings->set(GateSettings::SMS_ALLOW_SEND, 'true', $by, $now);
        $this->app->staffAudit->record($actor, 'SAFETY_SWITCH', 'switch', 'TEXT_MODE', sprintf('Texts: %s → test mode (test phones only)', $before), $now);

        return ActionResult::ok('Test mode. Texts go only to the test phones; customers get nothing.');
    }

    /** Adds a test phone: in test mode, texts go only to these. Admin only. */
    public function addStaffNumber(StaffUser $actor, string $raw, int $now): ActionResult
    {
        if (!$actor->role->canAdminister()) {
            return ActionResult::refused('Only an admin can add a number.');
        }
        $e164 = \Rts\Domain\Order\PhoneNumber::normalize(trim($raw));
        if ($e164 === null || !\Rts\Domain\Order\PhoneNumber::isValid($e164)) {
            return ActionResult::refused('That is not a Philippine mobile number. Type it like 0917 123 4567.');
        }
        $numbers = $this->app->currentGates()->recipientAllowlist;
        if (in_array($e164, $numbers, true)) {
            return ActionResult::ok(\Rts\Domain\Order\PhoneNumber::mask($e164) . ' is already on the list.');
        }
        if (count($numbers) >= GateSettings::MAX_STAFF_NUMBERS) {
            return ActionResult::refused(sprintf('The list holds at most %d numbers. Remove one first.', GateSettings::MAX_STAFF_NUMBERS));
        }
        if ($this->app->customers->findByPhone($e164) !== null) {
            return ActionResult::refused('That number belongs to a customer. Only test phones go on this list.');
        }
        $numbers[] = $e164;
        $this->app->gateSettings->set(GateSettings::SMS_RECIPIENT_ALLOWLIST, implode(',', $numbers), 'staff:' . $actor->email, $now);
        $masked = \Rts\Domain\Order\PhoneNumber::mask($e164);
        $this->app->staffAudit->record($actor, 'SAFETY_SWITCH', 'switch', GateSettings::SMS_RECIPIENT_ALLOWLIST, 'Test phone added: ' . $masked, $now);

        return ActionResult::ok($masked . ' added. In test mode, texts go to this phone.');
    }

    /** Removes a test phone. A supervisor may: it only narrows who texts reach. */
    public function removeStaffNumber(StaffUser $actor, string $numberId, int $now): ActionResult
    {
        if (!$actor->role->canConfigure()) {
            return ActionResult::refused('Only a supervisor or admin can remove a number.');
        }
        $numbers = $this->app->currentGates()->recipientAllowlist;
        $keep = array_values(array_filter($numbers, static fn (string $n): bool => !hash_equals(self::numberId($n), $numberId)));
        if (count($keep) === count($numbers)) {
            return ActionResult::refused('That number is not on the list.');
        }
        $removed = array_values(array_diff($numbers, $keep))[0];
        $this->app->gateSettings->set(GateSettings::SMS_RECIPIENT_ALLOWLIST, implode(',', $keep), 'staff:' . $actor->email, $now);
        $masked = \Rts\Domain\Order\PhoneNumber::mask($removed);
        $this->app->staffAudit->record($actor, 'SAFETY_SWITCH', 'switch', GateSettings::SMS_RECIPIENT_ALLOWLIST, 'Test phone removed: ' . $masked, $now);

        return ActionResult::ok($masked . ' removed.');
    }

    /** A stand-in for a number in a form, so the page never carries it in full. */
    public static function numberId(string $e164): string
    {
        return substr(hash('sha256', 'staff-phone:' . $e164), 0, 16);
    }

    private function currentSwitchValue(string $name): string
    {
        $gates = $this->app->currentGates();

        return match ($name) {
            GateSettings::SMS_ALLOW_SEND => $gates->smsAllowSend ? 'true' : 'false',
            GateSettings::PANCAKE_ALLOW_READS => $gates->pancakeAllowReads ? 'true' : 'false',
            GateSettings::SMS_RECIPIENT_SCOPE => $gates->smsToAllCustomers ? Gates::SCOPE_ALL_CUSTOMERS : Gates::SCOPE_ALLOWLIST,
            default => '',
        };
    }

    // --- staff accounts ---------------------------------------------------

    public function addStaff(StaffUser $actor, string $email, string $roleName, string $password, int $now): ActionResult
    {
        if (!$actor->role->canAdminister()) {
            return ActionResult::refused('Only an admin can manage staff accounts.');
        }
        $role = StaffRole::tryFrom($roleName);
        if ($role === null) {
            return ActionResult::refused('Choose a role.');
        }
        if ($this->app->staff->findByEmail(strtolower(trim($email))) !== null) {
            return ActionResult::refused('That email already has an account. Use "Reset password" on it instead.');
        }
        try {
            $user = $this->app->staffAuth->setPassword($email, $password, $role);
        } catch (\InvalidArgumentException $e) {
            return ActionResult::refused(ucfirst($e->getMessage()) . '.');
        }
        $this->app->staffAudit->record($actor, 'ADD_STAFF', 'staff', $user->staffId, $user->email . ' as ' . $role->value, $now);

        return ActionResult::ok(sprintf('Account created for %s. They can change the password under "My account".', $user->email));
    }

    public function updateStaff(StaffUser $actor, string $staffId, string $roleName, bool $active, int $now): ActionResult
    {
        if (!$actor->role->canAdminister()) {
            return ActionResult::refused('Only an admin can manage staff accounts.');
        }
        $user = $this->app->staff->find($staffId);
        $role = StaffRole::tryFrom($roleName);
        if ($user === null || $role === null) {
            return ActionResult::refused('No such account or role.');
        }
        if ($user->staffId === $actor->staffId && ($role !== StaffRole::ADMIN || !$active)) {
            return ActionResult::refused('You cannot remove your own admin access or disable yourself. Ask another admin.');
        }
        $this->app->staff->save(new \Rts\Domain\Staff\StaffUser(
            $user->staffId, $user->email, $user->passwordHash, $role, $active, $user->createdAtMillis, $user->lastLoginAtMillis,
        ));
        if (!$active || $role !== $user->role) {
            // A changed role takes effect at the next sign-in; a disabled account is out now.
            $this->app->staff->revokeSessionsFor($user->staffId, $now);
        }
        $this->app->staffAudit->record($actor, 'UPDATE_STAFF', 'staff', $staffId, sprintf('%s, %s', $role->value, $active ? 'active' : 'disabled'), $now);

        return ActionResult::ok('Saved. Their sessions were ended so the change applies at once.');
    }

    public function resetStaffPassword(StaffUser $actor, string $staffId, string $password, int $now): ActionResult
    {
        if (!$actor->role->canAdminister()) {
            return ActionResult::refused('Only an admin can manage staff accounts.');
        }
        $user = $this->app->staff->find($staffId);
        if ($user === null) {
            return ActionResult::refused('No such account.');
        }
        try {
            $this->app->staffAuth->setPassword($user->email, $password, $user->role);
        } catch (\InvalidArgumentException $e) {
            return ActionResult::refused(ucfirst($e->getMessage()) . '.');
        }
        if (!$user->active) {
            $this->app->staff->save(($this->app->staff->find($staffId) ?? $user)->withActive(false));
        }
        $this->app->staffAudit->record($actor, 'RESET_PASSWORD', 'staff', $staffId, $user->email, $now);

        return ActionResult::ok('Password reset. They have been signed out everywhere.');
    }

    public function changeOwnPassword(StaffUser $actor, string $current, string $new, int $now): ActionResult
    {
        if (!password_verify($current, $actor->passwordHash)) {
            return ActionResult::refused('Your current password is not right.');
        }
        try {
            $this->app->staffAuth->setPassword($actor->email, $new, $actor->role);
        } catch (\InvalidArgumentException $e) {
            return ActionResult::refused(ucfirst($e->getMessage()) . '.');
        }
        $this->app->staffAudit->record($actor, 'CHANGE_OWN_PASSWORD', 'staff', $actor->staffId, '', $now);

        return ActionResult::ok('Password changed. Sign in again with the new one.');
    }

    private function sendSummary(?SendOutcome $outcome, string $what): string
    {
        return match ($outcome) {
            SendOutcome::ACCEPTED, SendOutcome::QUEUED_FOR_DEVICE => $what . ' sent to the phone gateway.',
            SendOutcome::BLOCKED_BY_GATE => $what . ' saved but NOT sent: sending is closed, or this number is not allowed yet. It stays in the outbox.',
            SendOutcome::DUPLICATE_IGNORED => $what . ' was already sent.',
            null => $what . ' not sent.',
            default => $what . ' could not be sent (' . $outcome->value . ').',
        };
    }
}
