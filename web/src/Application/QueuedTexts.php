<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Messaging\SendOutcome;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Template\TemplateCategory;

/**
 * Keeps the texts still waiting to go in today's wording, without anyone
 * pressing a button (owner, 2026-12-15: "you just should have done it
 * internally. so all synced orders in pancake POS now should be sent with
 * the new SMS template").
 *
 * Run by `install` and after every `pancake:sync`. For each built-in text
 * that no phone has taken yet:
 *
 *  - same words as the current wording would give: left alone;
 *  - different words (a text edited, an area or a customer switched to the
 *    other language, a store renamed): cancelled, and the same text queued
 *    again in the current wording under a new id;
 *  - the text is off now: cancelled, because off means not sent;
 *  - the first text to an order already shipped or ended, or the shipped
 *    text to an order no longer shipped with a tracking number: cancelled, it
 *    would no longer be true.
 *
 * Texts cancelled by the old "Cancel all queued texts" button are queued
 * again in the current wording, once, under the same two rules.
 *
 * Nothing here decides who receives a text: the new one goes through the same
 * send pipeline, so test mode or Live, opt-outs and every gate still apply.
 * A text a phone has already taken is never touched. Staff replies,
 * confirmation requests and texts written on the screen keep their words.
 *
 * **Held texts are handed to the phone** (owner, 2026-12-15: "why some of the
 * messages are still in outbox and queued? can we send it manually"). A text
 * made while sending was off, in test mode to a customer, or while no phone
 * was connected stays on the server; before this nothing ever offered it
 * again. Now, once the gates let it through and a phone is connected, it is
 * handed over under the same id, through the same pipeline, if it is less
 * than a day old (the time a text stays worth sending). An older one waits
 * for staff to press "Send waiting texts now": an automatic text that still
 * fits is then queued again in the current wording, a reply or confirmation
 * request is marked expired, because a day-old answer is not what staff wrote
 * it for.
 */
final class QueuedTexts
{
    /** What the removed "Cancel all queued texts" wrote into every reason. */
    public const CLEARED_REASON = 'clearing queued texts';

    public const REWORDED = 'replaced by the current wording';
    public const TEXT_OFF = 'the text is off now';
    public const MOVED_ON = 'the order has moved on';
    public const HELD_TOO_LONG = 'held over a day, queued again in the current wording';
    public const STALE = 'not given to a phone within a day';

    /** Why a text is still in the Outbox, as staff read it. */
    public const WITH_PHONE = 'with_phone';
    /** The phone has taken it and sends it in turn, at its own pace. */
    public const ON_PHONE = 'on_phone';
    public const SENDING_OFF = 'sending_off';
    public const TEST_MODE = 'test_mode';
    public const NO_PHONE = 'no_phone';
    public const OLD = 'old';
    public const READY = 'ready';

    public function __construct(private readonly App $app)
    {
    }

    /**
     * @param bool $sendOlder staff pressed "Send waiting texts now": texts held
     *                        over a day are queued again or marked expired
     * @return array{reworded: int, stopped: int, requeued: int, handed: int, reissued: int, expired: int, held: array<string,int>}
     */
    public function refresh(int $nowMillis, bool $sendOlder = false): array
    {
        $requeued = $this->requeueCleared($nowMillis);
        $counts = ['reworded' => 0, 'stopped' => 0, 'handed' => 0, 'reissued' => 0, 'expired' => 0, 'held' => []];
        foreach ($this->app->messages->waitingToGo() as $row) {
            $this->process($row, $nowMillis, $sendOlder, $counts);
        }
        // First texts that could not be made, or were stopped because the
        // order moved on, made now where they still fit (owner, 2026-12-15).
        $requeued += $this->app->firstTexts->catchUp($nowMillis);
        ['reworded' => $reworded, 'stopped' => $stopped, 'handed' => $handed, 'reissued' => $reissued, 'expired' => $expired, 'held' => $held] = $counts;

        return [
            'reworded' => $reworded, 'stopped' => $stopped, 'requeued' => $requeued,
            'handed' => $handed, 'reissued' => $reissued, 'expired' => $expired, 'held' => $held,
        ];
    }

    /**
     * "Send now" on texts staff ticked in Messages › Outbox (owner,
     * 2026-12-15: "batch actions for the queued messages"). Each goes through
     * the same steps as the sync, at once, and one over a day old is dealt with
     * as the old button did. A text the phone already has is left to it.
     *
     * @param list<string> $messageIds
     * @return array{reworded: int, stopped: int, handed: int, reissued: int, expired: int, held: array<string,int>}
     */
    public function sendNow(array $messageIds, int $nowMillis): array
    {
        $wanted = array_flip($messageIds);
        $counts = ['reworded' => 0, 'stopped' => 0, 'handed' => 0, 'reissued' => 0, 'expired' => 0, 'held' => []];
        $taken = 0;
        foreach ($this->app->messages->waitingToGo() as $row) {
            if (!isset($wanted[(string) $row['message_id']])) {
                continue;
            }
            unset($wanted[(string) $row['message_id']]);
            $this->process($row, $nowMillis, true, $counts);
        }
        // What is left was ticked but is no longer waiting here: the phone has it.
        foreach (array_keys($wanted) as $id) {
            $row = $this->app->messages->outboxRow((string) $id);
            if ($row !== null && $row['status'] === 'QUEUED') {
                $taken++;
            }
        }
        if ($taken > 0) {
            $counts['held'][self::ON_PHONE] = ($counts['held'][self::ON_PHONE] ?? 0) + $taken;
        }

        return $counts;
    }

    /**
     * "Don't send" on texts staff ticked. A text the phone has already taken
     * cannot be called back and is left alone, so the count says so.
     *
     * @param list<string> $messageIds
     * @return array{stopped: int, onPhone: int}
     */
    public function stop(array $messageIds, string $byEmail): array
    {
        $stopped = 0;
        $onPhone = 0;
        foreach ($messageIds as $id) {
            $row = $this->app->messages->outboxRow((string) $id);
            if ($row === null || $row['status'] !== 'QUEUED') {
                continue;
            }
            if ($this->app->messages->cancelQueued((string) $id, 'not sent: stopped by ' . $byEmail)) {
                $stopped++;
            } else {
                $onPhone++;
            }
        }

        return ['stopped' => $stopped, 'onPhone' => $onPhone];
    }

    /**
     * One waiting text, through every rule: still fits, still on, current
     * wording, then handed to the phone where the gates allow.
     *
     * @param array<string,mixed> $row
     * @param array{reworded: int, stopped: int, handed: int, reissued: int, expired: int, held: array<string,int>} $counts
     */
    private function process(array $row, int $nowMillis, bool $sendOlder, array &$counts): void
    {
        $category = self::categoryOf((string) $row['message_id']);
        $order = $category !== null && $row['order_id'] !== null ? $this->app->orders->find((string) $row['order_id']) : null;
        if ($order === null) {
            // A reply, a confirmation request or a text written on the
            // screen: its words stay, it is only handed over.
            $this->count($this->handOver($row, $nowMillis, $sendOlder, null, null), $counts);

            return;
        }
        if (!self::stillFits($order, $category)) {
            $counts['stopped'] += (int) $this->app->messages->cancelQueued((string) $row['message_id'], self::MOVED_ON);

            return;
        }
        $wouldSay = $this->app->messaging->wouldSay($order, $category);
        if ($wouldSay === null) {
            $counts['stopped'] += (int) $this->app->messages->cancelQueued((string) $row['message_id'], self::TEXT_OFF);

            return;
        }
        if ($wouldSay === (string) $row['body']) {
            $this->count($this->handOver($row, $nowMillis, $sendOlder, $order, $category), $counts);

            return;
        }
        // Cancel first: if a phone took the old one meanwhile, it stays
        // and no second text is made.
        if (!$this->app->messages->cancelQueued((string) $row['message_id'], self::REWORDED)) {
            return;
        }
        $newId = $this->freshId($category, $order->orderId);
        $result = $this->app->messaging->sendTemplatedAs($order, $category, $newId, $nowMillis);
        if (self::made($result)) {
            $this->app->messages->appendLog($newId, 'REPLACES', (string) $row['message_id']);
            $counts['reworded']++;
        }
    }

    /** @param array{reworded: int, stopped: int, handed: int, reissued: int, expired: int, held: array<string,int>} $counts */
    private function count(string $outcome, array &$counts): void
    {
        if (in_array($outcome, ['handed', 'reissued', 'expired', 'stopped'], true)) {
            $counts[$outcome]++;

            return;
        }
        $counts['held'][$outcome] = ($counts['held'][$outcome] ?? 0) + 1;
    }

    /**
     * Why a text in the Outbox has not gone yet, one of the constants above.
     * Reads only; sends nothing.
     *
     * @param array<string,mixed> $row an sms_outbox row with status QUEUED
     */
    public function reasonFor(array $row, int $nowMillis): string
    {
        $state = array_key_exists('phone_state', $row)
            ? ($row['phone_state'] !== null ? (string) $row['phone_state'] : null)
            : $this->app->gatewayQueue->findByOutboxId((string) $row['message_id'])?->state->value;
        if ($state !== null && $state !== 'QUEUED') {
            return self::ON_PHONE;
        }
        if ($state !== null) {
            // On the phone's list. In test mode a customer's text there is
            // held by the phone's list too.
            return $this->app->gates->smsAllowSend
                && ($this->app->gates->smsToAllCustomers || $this->app->gates->allowsRecipient((string) $row['to_e164']))
                ? self::WITH_PHONE
                : ($this->app->gates->smsAllowSend ? self::TEST_MODE : self::SENDING_OFF);
        }
        if (!$this->app->gates->smsAllowSend) {
            return self::SENDING_OFF;
        }
        if ($this->app->gates->blocksSending((string) $row['to_e164']) !== null) {
            return self::TEST_MODE;
        }
        if (!$this->phoneConnected()) {
            return self::NO_PHONE;
        }
        if ($nowMillis >= (int) $row['created_at'] + $this->app->messaging->validityMillis()) {
            return self::OLD;
        }

        return self::READY;
    }

    /** A reason from reasonFor() in the words staff read. */
    public static function describe(string $why): string
    {
        return match ($why) {
            self::ON_PHONE => 'On the phone',
            self::WITH_PHONE => 'Phone picks it up next',
            self::SENDING_OFF => 'Held: sending is off',
            self::TEST_MODE => 'Held: test mode',
            self::NO_PHONE => 'Held: no phone connected',
            self::OLD => 'Held over a day',
            default => 'Ready to send',
        };
    }

    /**
     * How many texts in the Outbox are waiting for each reason.
     *
     * @return array<string,int>
     */
    public function reasons(int $nowMillis): array
    {
        $counts = [];
        foreach ($this->app->messages->waitingToGo() as $row) {
            $why = $this->reasonFor($row, $nowMillis);
            $counts[$why] = ($counts[$why] ?? 0) + 1;
        }

        return $counts;
    }

    /** Whether an ACTIVE phone exists to take texts, or this installation sends without one. */
    public function phoneConnected(): bool
    {
        if ($this->app->currentTransport() !== 'GATEWAY') {
            return true;
        }
        foreach ($this->app->gateway->devices(50) as $device) {
            if ($device->deviceStatus === \Rts\Domain\Gateway\DeviceStatus::ACTIVE) {
                return true;
            }
        }

        return false;
    }

    /**
     * Offers a held text to the phone again, through the same pipeline.
     *
     * @param array<string,mixed> $row
     * @return string 'handed', 'reissued', 'expired', or the reason it still waits
     */
    private function handOver(array $row, int $nowMillis, bool $sendOlder, ?Order $order, ?TemplateCategory $category): string
    {
        $why = $this->reasonFor($row, $nowMillis);
        if ($why === self::OLD && $sendOlder) {
            $id = (string) $row['message_id'];
            if ($order !== null && $category !== null) {
                // Cancel first: if a phone took it meanwhile, no second text.
                if (!$this->app->messages->cancelQueued($id, self::HELD_TOO_LONG)) {
                    return self::WITH_PHONE;
                }
                $newId = $this->freshId($category, $order->orderId);
                $result = $this->app->messaging->sendTemplatedAs($order, $category, $newId, $nowMillis);
                if (self::made($result)) {
                    $this->app->messages->appendLog($newId, 'REPLACES', $id);
                }

                return 'reissued';
            }
            // A day-old reply or question is not what staff wrote it for.
            $this->app->messages->updateStatus($id, \Rts\Domain\Messaging\MessageStatus::EXPIRED, self::STALE);

            return 'expired';
        }
        if ($why !== self::READY) {
            return $why;
        }

        $createdAt = (int) $row['created_at'];
        $result = $this->app->sms->dispatch(
            new \Rts\Domain\Messaging\OutboundMessage(
                messageId: (string) $row['message_id'],
                toE164: (string) $row['to_e164'],
                body: (string) $row['body'],
                createdAtMillis: $createdAt,
                expiresAtMillis: $createdAt + $this->app->messaging->validityMillis(),
            ),
            $row['order_id'] !== null ? (string) $row['order_id'] : null,
            $row['customer_id'] !== null ? (string) $row['customer_id'] : null,
        );

        return match ($result->outcome) {
            SendOutcome::ACCEPTED, SendOutcome::QUEUED_FOR_DEVICE, SendOutcome::DUPLICATE_IGNORED => 'handed',
            SendOutcome::TRANSPORT_UNAVAILABLE => self::NO_PHONE,
            // Opted out, expired or refused: the pipeline settled it.
            default => 'stopped',
        };
    }

    /** The texts the old button cancelled, queued again where they still fit. */
    private function requeueCleared(int $nowMillis): int
    {
        $queued = 0;
        $seen = [];
        foreach ($this->app->messages->cancelledWith(self::CLEARED_REASON) as $row) {
            $category = self::categoryOf((string) $row['message_id']);
            if ($category === null || $row['order_id'] === null || isset($seen[$category->value . $row['order_id']])) {
                continue;
            }
            $seen[$category->value . $row['order_id']] = true;
            $order = $this->app->orders->find((string) $row['order_id']);
            if ($order === null || !self::stillFits($order, $category) || $this->hasLive($order->orderId, $category)) {
                continue;
            }
            if ($this->app->messaging->wouldSay($order, $category) === null) {
                continue;
            }
            $queued += (int) self::made($this->app->messaging->sendTemplatedAs($order, $category, $this->freshId($category, $order->orderId), $nowMillis));
        }

        return $queued;
    }

    /** The built-in text an automatic message id names, or null for any other text. */
    public static function categoryOf(string $messageId): ?TemplateCategory
    {
        $cases = array_filter(TemplateCategory::cases(), static fn (TemplateCategory $c): bool => $c !== TemplateCategory::CUSTOM);
        // Longest first: ORDER_REVIEW_REMINDER before ORDER_REVIEW.
        usort($cases, static fn (TemplateCategory $a, TemplateCategory $b): int => strlen($b->value) <=> strlen($a->value));
        foreach ($cases as $case) {
            if (str_starts_with($messageId, 'msg_' . $case->value . '_')) {
                return $case;
            }
        }

        return null;
    }

    /** Whether the text still says something true about where the order is. */
    public static function stillFits(Order $order, TemplateCategory $category): bool
    {
        return match ($category) {
            // "We received your order" stays true until the parcel ships
            // (owner, 2026-12-15: orders moved to Pending shipment within
            // minutes lost their first text while it waited for the phone).
            TemplateCategory::ORDER_CONFIRMATION => FirstTexts::fits($order),
            TemplateCategory::COURIER_RECEIVED => $order->lifecycleState === LifecycleState::COURIER_HANDOVER
                && trim((string) $order->waybillNo) !== '',
            default => !in_array($order->lifecycleState, [LifecycleState::DELIVERED, LifecycleState::RTS, LifecycleState::ORDER_CANCELLED], true)
                || $category === TemplateCategory::DELIVERED && $order->lifecycleState === LifecycleState::DELIVERED
                || $category === TemplateCategory::ORDER_CANCELLED && $order->lifecycleState === LifecycleState::ORDER_CANCELLED,
        };
    }

    /** Whether the order already has this text, not cancelled. */
    private function hasLive(string $orderId, TemplateCategory $category): bool
    {
        foreach ($this->app->messages->outboxForOrder($orderId) as $o) {
            if (self::categoryOf((string) $o['message_id']) === $category && $o['status'] !== 'CANCELLED') {
                return true;
            }
        }

        return false;
    }

    /** `msg_{CAT}_{order}_resent`, then `_resent2`, `_resent3`...: never an id already used. */
    public function freshId(TemplateCategory $category, string $orderId): string
    {
        $used = array_flip(array_map(static fn (array $o): string => (string) $o['message_id'], $this->app->messages->outboxForOrder($orderId)));
        $base = sprintf('msg_%s_%s_resent', $category->value, $orderId);
        for ($n = 1; ; $n++) {
            $id = $n === 1 ? $base : $base . $n;
            if (!isset($used[$id])) {
                return $id;
            }
        }
    }

    private static function made(AwarenessResult $result): bool
    {
        return $result->rendered && $result->send !== null
            && in_array($result->send->outcome, [SendOutcome::ACCEPTED, SendOutcome::QUEUED_FOR_DEVICE, SendOutcome::BLOCKED_BY_GATE], true);
    }
}
