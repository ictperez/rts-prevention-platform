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
 *  - the first text to an order no longer at New, or the shipped text to an
 *    order no longer shipped with a tracking number: cancelled, it would no
 *    longer be true.
 *
 * Texts cancelled by the old "Cancel all queued texts" button are queued
 * again in the current wording, once, under the same two rules.
 *
 * Nothing here decides who receives a text: the new one goes through the same
 * send pipeline, so test mode or Live, opt-outs and every gate still apply.
 * A text a phone has already taken is never touched. Staff replies,
 * confirmation requests and texts written on the screen are left as they are.
 */
final class QueuedTexts
{
    /** What the removed "Cancel all queued texts" wrote into every reason. */
    public const CLEARED_REASON = 'clearing queued texts';

    public const REWORDED = 'replaced by the current wording';
    public const TEXT_OFF = 'the text is off now';
    public const MOVED_ON = 'the order has moved on';

    public function __construct(private readonly App $app)
    {
    }

    /** @return array{reworded: int, stopped: int, requeued: int} */
    public function refresh(int $nowMillis): array
    {
        $requeued = $this->requeueCleared($nowMillis);
        $reworded = 0;
        $stopped = 0;

        foreach ($this->app->messages->waitingToGo() as $row) {
            $category = self::categoryOf((string) $row['message_id']);
            $order = $category !== null && $row['order_id'] !== null ? $this->app->orders->find((string) $row['order_id']) : null;
            if ($order === null) {
                continue;
            }
            if (!self::stillFits($order, $category)) {
                $stopped += (int) $this->app->messages->cancelQueued((string) $row['message_id'], self::MOVED_ON);
                continue;
            }
            $wouldSay = $this->app->messaging->wouldSay($order, $category);
            if ($wouldSay === null) {
                $stopped += (int) $this->app->messages->cancelQueued((string) $row['message_id'], self::TEXT_OFF);
                continue;
            }
            if ($wouldSay === (string) $row['body']) {
                continue;
            }
            // Cancel first: if a phone took the old one meanwhile, it stays
            // and no second text is made.
            if (!$this->app->messages->cancelQueued((string) $row['message_id'], self::REWORDED)) {
                continue;
            }
            $newId = $this->freshId($category, $order->orderId);
            $result = $this->app->messaging->sendTemplatedAs($order, $category, $newId, $nowMillis);
            if (self::made($result)) {
                $this->app->messages->appendLog($newId, 'REPLACES', (string) $row['message_id']);
                $reworded++;
            }
        }

        return ['reworded' => $reworded, 'stopped' => $stopped, 'requeued' => $requeued];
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
    private static function stillFits(Order $order, TemplateCategory $category): bool
    {
        return match ($category) {
            TemplateCategory::ORDER_CONFIRMATION => $order->lifecycleState === LifecycleState::ORDER_CREATED,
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
    private function freshId(TemplateCategory $category, string $orderId): string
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
