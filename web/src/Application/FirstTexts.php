<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Automation\RunOutcome;
use Rts\Domain\Messaging\SendOutcome;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Template\TemplateCategory;

/**
 * The first text ("we received your order"): whether an order got it, why
 * not, and a second try when it could not be made (owner, 2026-12-15: "some
 * of orders were not sent an automatic sms after ordering").
 *
 * Two ways an order used to lose it for good:
 *
 *  - **It could not be made when the order came in.** A Messenger order can
 *    reach the platform before its address or name is filled in; a text with
 *    a blank where the address goes is never sent (§7.4), and nothing tried
 *    again once Pancake had the address.
 *  - **The order moved on before the phone took it.** The phone sends at its
 *    own pace, and an order moved to Pending shipment in the meantime had its
 *    first text cancelled. "We received your order" stays true until the
 *    parcel ships, so it now goes until then.
 *
 * `catchUp` runs after every `pancake:sync` and `install`, through the same
 * send pipeline: test mode, Live, opt-outs and every gate decide as always.
 * Only orders that came in after the Pancake link started (the first-text
 * automation ran for them), placed in the last two days, not yet shipped, and
 * only while the first-text automation is on. A text staff stopped with
 * "Don't send" is not tried again.
 */
final class FirstTexts
{
    /** Orders placed longer ago than this get no late first text. */
    public const CATCH_UP_MILLIS = 48 * 3600 * 1000;

    /** What `explain` says. */
    public const SENT = 'sent';
    public const WAITING = 'waiting';
    public const NONE = 'none';

    public function __construct(private readonly App $app)
    {
    }

    /** Whether "we received your order" is still true: placed, not yet shipped. */
    public static function fits(Order $order): bool
    {
        return $order->lifecycleState !== LifecycleState::UNKNOWN
            && $order->lifecycleState->ordinal() <= LifecycleState::ORDER_PACKED->ordinal();
    }

    /**
     * Sends the first text to recent orders that should have one and have
     * none, once it can be made.
     *
     * @return int how many were made
     */
    public function catchUp(int $nowMillis): int
    {
        $automation = $this->app->automations->find(DefaultAutomations::AWARENESS_ON_ORDER_CREATED);
        if ($automation === null || !$automation->enabled) {
            return 0;
        }
        $made = 0;
        foreach ($this->candidates($nowMillis) as $order) {
            if (!$this->wanted($order)) {
                continue;
            }
            $customer = $this->app->customers->find($order->customerId);
            if ($customer === null || $customer->suppressed || $this->deniedOrder($order->orderId)) {
                continue;
            }
            if ($this->app->messaging->wouldSay($order, TemplateCategory::ORDER_CONFIRMATION) === null) {
                continue; // still cannot be made (no address yet); tried again next run
            }
            $base = sprintf('msg_%s_%s', TemplateCategory::ORDER_CONFIRMATION->value, $order->orderId);
            $id = $this->app->messages->outboxRow($base) === null
                ? $base
                : $this->app->queuedTexts->freshId(TemplateCategory::ORDER_CONFIRMATION, $order->orderId);
            $result = $this->app->messaging->sendTemplatedAs($order, TemplateCategory::ORDER_CONFIRMATION, $id, $nowMillis);
            if ($result->rendered && $result->send !== null && in_array($result->send->outcome,
                [SendOutcome::ACCEPTED, SendOutcome::QUEUED_FOR_DEVICE, SendOutcome::BLOCKED_BY_GATE], true)) {
                $this->app->orders->appendEvent(new \Rts\Domain\Order\OrderEvent(
                    'evt_' . bin2hex(random_bytes(8)),
                    $order->orderId,
                    'FIRST_TEXT_LATE',
                    'first text made late: it could not be made, or was stopped, earlier',
                    'PLATFORM',
                    'first-text-check',
                    $nowMillis,
                ));
                $made++;
            }
        }

        return $made;
    }

    /**
     * Whether this order got its first text, and if not, why, in staff's words.
     *
     * @return array{state: string, label: string, detail: string}
     */
    public function explain(Order $order, int $nowMillis): array
    {
        $rows = $this->firstTextRows($order->orderId);
        foreach ($rows as $row) {
            $status = (string) $row['status'];
            if (in_array($status, ['SENT', 'DELIVERED', 'DELIVERY_UNKNOWN', 'SEND_INDETERMINATE'], true)) {
                return ['state' => self::SENT, 'label' => $status === 'DELIVERED' ? 'Delivered' : 'Sent', 'detail' => ''];
            }
            if ($status === 'QUEUED') {
                return ['state' => self::WAITING, 'label' => 'Waiting to go',
                    'detail' => QueuedTexts::describe($this->app->queuedTexts->reasonFor($row, $nowMillis))];
            }
        }
        if ($rows !== []) {
            $last = $rows[0];
            $detail = trim((string) $last['detail']);

            return ['state' => self::NONE, 'label' => match ((string) $last['status']) {
                'CANCELLED' => 'Not sent: stopped',
                'EXPIRED' => 'Not sent: it waited too long',
                'SEND_FAILED', 'DELIVERY_FAILED' => 'Did not reach the phone',
                default => 'Not sent',
            }, 'detail' => self::plain($detail)];
        }

        foreach ($this->app->orders->events($order->orderId) as $event) {
            if ($event->type === 'IMPORTED') {
                return ['state' => self::NONE, 'label' => 'Not sent: no first text for this order',
                    'detail' => 'It was placed before the Pancake link was started, or was already past Pending shipment when it was first read.'];
            }
        }
        foreach ($this->app->automations->runsForOrder($order->orderId) as $run) {
            if ($run->automationId !== DefaultAutomations::AWARENESS_ON_ORDER_CREATED) {
                continue;
            }
            if ($run->outcome === RunOutcome::SKIPPED_CONDITIONS) {
                return ['state' => self::NONE, 'label' => 'Not sent', 'detail' => 'The customer asked not to be texted, or said they did not order.'];
            }
            $why = '';
            foreach ($run->actionResults as $result) {
                $r = is_array($result) ? $result : $result->toArray();
                if (empty($r['ok']) && $why === '') {
                    $why = (string) ($r['detail'] ?? '');
                }
            }
            if ($why === '') {
                $why = $run->error;
            }
            if ($why === '' && $run->outcome === RunOutcome::SUCCESS) {
                $why = 'The text was made but is no longer in the Outbox.';
            }

            return ['state' => self::NONE, 'label' => 'Not sent: it could not be made',
                'detail' => self::plain($why) . (self::fits($order) && $nowMillis - $order->createdAtMillis < self::CATCH_UP_MILLIS
                    ? ' It is tried again on every sync once the order has what it needs.' : '')];
        }

        return ['state' => self::NONE, 'label' => 'Not sent',
            'detail' => 'The first-text automation did not run for this order: it was off, removed, or the order was added another way.'];
    }

    /**
     * Recent orders that came in after the link started and have no first text.
     *
     * @return list<array{order: Order, why: array{state: string, label: string, detail: string}}>
     */
    public function missing(int $sinceMillis, int $nowMillis): array
    {
        $stmt = $this->app->db->pdo->prepare('SELECT order_id FROM orders WHERE created_at >= ? ORDER BY created_at DESC LIMIT 500');
        $stmt->execute([$sinceMillis]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $order = $this->app->orders->find((string) $id);
            if ($order === null) {
                continue;
            }
            $why = $this->explain($order, $nowMillis);
            if ($why['state'] !== self::SENT) {
                $out[] = ['order' => $order, 'why' => $why];
            }
        }

        return $out;
    }

    /** @return list<Order> recent, not yet shipped */
    private function candidates(int $nowMillis): array
    {
        $states = array_map(static fn (LifecycleState $s): string => $s->value, array_values(array_filter(
            LifecycleState::cases(),
            static fn (LifecycleState $s): bool => $s !== LifecycleState::UNKNOWN && $s->ordinal() <= LifecycleState::ORDER_PACKED->ordinal(),
        )));
        $stmt = $this->app->db->pdo->prepare(sprintf(
            'SELECT order_id FROM orders WHERE created_at >= ? AND lifecycle_state IN (%s) ORDER BY created_at LIMIT 300',
            implode(',', array_fill(0, count($states), '?')),
        ));
        $stmt->execute([$nowMillis - self::CATCH_UP_MILLIS, ...$states]);
        $orders = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $order = $this->app->orders->find((string) $id);
            if ($order !== null) {
                $orders[] = $order;
            }
        }

        return $orders;
    }

    /** The order took the first-text path, and has no first text that is going or gone. */
    private function wanted(Order $order): bool
    {
        foreach ($this->firstTextRows($order->orderId) as $row) {
            if ((string) $row['status'] !== 'CANCELLED') {
                return false; // sent, waiting, or settled by the pipeline
            }
            if (str_contains((string) $row['detail'], 'stopped by')) {
                return false; // a person chose not to send it
            }
        }
        foreach ($this->app->automations->runsForOrder($order->orderId) as $run) {
            if ($run->automationId === DefaultAutomations::AWARENESS_ON_ORDER_CREATED) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string,mixed>> newest first */
    private function firstTextRows(string $orderId): array
    {
        return array_values(array_filter(
            $this->app->messages->outboxForOrder($orderId),
            static fn (array $m): bool => QueuedTexts::categoryOf((string) $m['message_id']) === TemplateCategory::ORDER_CONFIRMATION,
        ));
    }

    private function deniedOrder(string $orderId): bool
    {
        foreach ($this->app->conversations->riskSignalsForOrder($orderId) as $row) {
            if ($row['code'] === \Rts\Domain\Risk\ReasonCode::DID_NOT_ORDER->value) {
                return true;
            }
        }

        return false;
    }

    /** A pipeline or renderer reason in words staff can act on. */
    public static function plain(string $reason): string
    {
        if (preg_match('/missing required variables: (.+)$/', $reason, $m) === 1) {
            $names = array_map(static fn (string $v): string => match (trim($v)) {
                'delivery_address', 'full_address' => 'delivery address',
                'customer_name' => 'customer name',
                'item_summary' => 'items',
                'total_payable' => 'amount',
                'tracking_number' => 'tracking number',
                'order_number' => 'order number',
                default => trim($v),
            }, explode(',', $m[1]));

            return 'The order had no ' . implode(' or ', array_unique($names)) . ' yet.';
        }

        return match (true) {
            $reason === QueuedTexts::MOVED_ON => 'The order moved on before the phone took it.',
            $reason === QueuedTexts::TEXT_OFF => 'The text was switched off.',
            $reason === QueuedTexts::STALE => 'It was not given to a phone within a day.',
            str_starts_with($reason, 'not sent: stopped by ') => 'Stopped by ' . substr($reason, strlen('not sent: stopped by ')) . '.',
            $reason === '' => '',
            default => ucfirst($reason) . (str_ends_with($reason, '.') ? '' : '.'),
        };
    }
}
