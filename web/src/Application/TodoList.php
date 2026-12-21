<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Change\ChangeField;
use Rts\Domain\Change\OrderChangeRequest;
use Rts\Domain\Conversation\Conversation;
use Rts\Domain\Intervention\InterventionType;
use Rts\Domain\Intervention\RtsIntervention;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;

/**
 * The dashboard to-do: one line per task, most urgent first.
 *
 * Each task starts with what to do ("Reply to Ana Cruz"), says the minimum
 * about why, and links straight to where it is done. An order appears once,
 * under its most urgent task. Pure: the controller gathers the data, this
 * decides the order and the words.
 */
final class TodoList
{
    public const URGENT = 'urgent';
    public const TODAY = 'today';
    public const LATER = 'later';

    /** A customer waiting longer than this is urgent. */
    public const CHAT_URGENT_AFTER_MS = 2 * 3_600_000;

    /** An address check unanswered this long becomes a call. */
    public const ADDRESS_REPLY_WAIT_MS = 24 * 3_600_000;

    /**
     * @param list<Conversation> $waitingChats conversations that need a person
     * @param list<RtsIntervention> $openCases open or in progress
     * @param list<OrderChangeRequest> $pendingChanges waiting for a decision
     * @param list<Order> $flagged open orders at Medium risk or above, worst first
     * @param array<string,string> $orderNumbers order id => number shown to staff
     * @param array<string,string> $customerNames customer id => name
     * @param array<string,string> $mainReasons order id => its main reason, in words
     * @param list<array{key:string,orders:int}> $unlinkedPages
     * @param array<string,array{kind:string,sentAt:?int,repliedAt:?int}> $addressOrders
     *        flagged orders whose address raises the risk: 'missing' or
     *        'unclear', when the address check was last texted, and when the
     *        customer last texted back
     * @param array<string,array{body:string,at:int}> $lastReplies conversation id =>
     *        the customer's latest text, shown under "Reply to" (owner, 2026-12-21)
     * @param array<string,bool> $priority customer id => a priority customer
     * @param array<string,bool> $shipped order id => already with the courier
     * @return list<array{urgency:string,icon:string,title:string,meta:string,href:string,button:string,quote?:string,quoteAt?:?int,priority?:bool}>
     */
    public static function build(
        array $waitingChats,
        array $openCases,
        array $pendingChanges,
        array $flagged,
        array $orderNumbers,
        array $customerNames,
        array $mainReasons,
        array $unlinkedPages,
        int $nowMillis,
        bool $canAct,
        bool $canConfigure,
        array $addressOrders = [],
        array $lastReplies = [],
        array $priority = [],
        array $shipped = [],
    ): array {
        $tasks = [];
        $taken = [];
        $number = static fn (string $orderId): string => 'Order ' . ($orderNumbers[$orderId] ?? $orderId);
        $name = static fn (string $customerId): string => $customerNames[$customerId] ?? '';
        $orderHref = static fn (string $orderId): string => '/orders/' . rawurlencode($orderId);
        $button = static fn (string $action): string => $canAct ? $action : 'Open';
        $meta = static fn (string ...$parts): string => implode(' · ', array_filter($parts, static fn (string $p): bool => $p !== ''));
        $add = static function (string $urgency, string $icon, string $title, string $meta, string $href, string $button, string $quote = '', string $customerId = '', ?int $quoteAt = null) use (&$tasks, $priority): void {
            $task = ['urgency' => $urgency, 'icon' => $icon, 'title' => $title, 'meta' => $meta, 'href' => $href, 'button' => $button];
            if ($quote !== '') {
                $task['quote'] = $quote;
                $task['quoteAt'] = $quoteAt;
            }
            if ($customerId !== '' && ($priority[$customerId] ?? false)) {
                $task['priority'] = true;
            }
            $tasks[] = $task;
        };

        // Orders the customer will not accept. A cancellation or "I did not
        // order" is a job in Pancake POS: the platform never cancels there
        // itself (owner, 2026-12-15: "goes in to-do list so we will be
        // alerted to cancel it in our POS"). The to-do clears itself once the
        // sync reads the order as cancelled.
        $stop = [];
        foreach ($pendingChanges as $r) {
            if ($r->field === ChangeField::CANCELLATION && !isset($stop[$r->orderId])) {
                $stop[$r->orderId] = [$r->createdAtMillis, $r->customerId, ($shipped[$r->orderId] ?? false) ? 'shipped' : 'cancel', 'asked to cancel by text'];
            }
        }
        foreach ($openCases as $c) {
            if (isset($stop[$c->orderId])) {
                continue;
            }
            $intent = $c->classificationIntent;
            if (($shipped[$c->orderId] ?? false) && ($c->type === InterventionType::HOLD_DISPATCH || $c->type === InterventionType::CANCEL_ORDER)) {
                // Opened before it shipped, and it has shipped since: nothing
                // to cancel or hold in Pancake now (owner, 2026-12-21).
                $stop[$c->orderId] = [$c->createdAtMillis, $c->customerId, 'shipped', match ($intent) {
                    'DID_NOT_ORDER' => 'says they did not order',
                    'CANCELLATION_REQUEST' => 'asked to cancel by text',
                    'ADDRESS_CORRECTION' => 'the address is being corrected',
                    default => 'will not accept it',
                }];
            } elseif ($c->type === InterventionType::HOLD_DISPATCH || $c->type === InterventionType::CANCEL_ORDER) {
                $stop[$c->orderId] = match (true) {
                    $intent === 'DID_NOT_ORDER' => [$c->createdAtMillis, $c->customerId, 'cancel', 'says they did not order'],
                    $intent === 'CANCELLATION_REQUEST' || $c->type === InterventionType::CANCEL_ORDER => [$c->createdAtMillis, $c->customerId, 'cancel', 'asked to cancel by text'],
                    $intent === 'ADDRESS_CORRECTION' => [$c->createdAtMillis, $c->customerId, 'hold', 'the address is being corrected'],
                    default => [$c->createdAtMillis, $c->customerId, 'hold', 'will not accept it'],
                };
            } elseif ($intent === 'CANCELLATION_REQUEST' || $intent === 'DID_NOT_ORDER') {
                // Asked after it shipped: nothing to cancel in Pancake now.
                $stop[$c->orderId] = [$c->createdAtMillis, $c->customerId, 'shipped', $intent === 'DID_NOT_ORDER' ? 'says they did not order' : 'asked to cancel by text'];
            }
        }
        uasort($stop, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($stop as $orderId => [, $customerId, $job, $why]) {
            $taken[$orderId] = true;
            $add(self::URGENT, 'alert', match ($job) {
                'cancel' => 'Cancel ' . lcfirst($number($orderId)) . ' in Pancake POS',
                'shipped' => 'Call about ' . lcfirst($number($orderId)) . ' and tell J&T: it has already shipped',
                default => 'Stop ' . lcfirst($number($orderId)) . ' before it ships',
            }, $meta($name($customerId), $why), $orderHref($orderId), 'Open', customerId: $customerId);
        }

        // Customers waiting for a reply, longest wait first.
        $since = static fn (Conversation $c): int => $c->lastInboundAtMillis ?? $c->updatedAtMillis;
        usort($waitingChats, static fn (Conversation $a, Conversation $b): int => $since($a) <=> $since($b));
        foreach ($waitingChats as $c) {
            if ($c->orderId !== null) {
                $taken[$c->orderId] = true;
            }
            $waited = $nowMillis - $since($c);
            $last = $lastReplies[$c->conversationId] ?? null;
            $add(
                $waited >= self::CHAT_URGENT_AFTER_MS ? self::URGENT : self::TODAY,
                'chat',
                'Reply to ' . ($name($c->customerId) !== '' ? $name($c->customerId) : 'a customer'),
                $meta('waiting ' . self::duration($waited), $c->orderId !== null ? $number($c->orderId) : ''),
                \Rts\Application\Controllers::threadLink($c->customerId, $c->conversationId),
                $button('Reply'),
                $last !== null ? self::quote($last['body']) : '',
                $c->customerId,
                $last['at'] ?? null,
            );
        }

        // Cases: the one thing to do about an at-risk order.
        $cases = array_values(array_filter($openCases, static fn (RtsIntervention $c): bool => !isset($taken[$c->orderId])));
        usort($cases, static fn (RtsIntervention $a, RtsIntervention $b): int => [!$a->isOverdue($nowMillis), $a->dueAtMillis ?? PHP_INT_MAX] <=> [!$b->isOverdue($nowMillis), $b->dueAtMillis ?? PHP_INT_MAX]);
        foreach ($cases as $c) {
            $taken[$c->orderId] = true;
            $overdue = $c->isOverdue($nowMillis);
            $add(
                $overdue ? self::URGENT : self::TODAY,
                $overdue ? 'clock' : 'flag',
                self::caseTask($c->type),
                $meta($number($c->orderId), $name($c->customerId), $overdue && $c->dueAtMillis !== null ? 'overdue ' . self::duration($nowMillis - $c->dueAtMillis) : ''),
                $orderHref($c->orderId),
                $button('Open'),
                customerId: $c->customerId,
            );
        }

        // Corrections the customer sent, oldest first.
        $changes = array_values(array_filter(
            $pendingChanges,
            static fn (OrderChangeRequest $r): bool => $r->field !== ChangeField::CANCELLATION && !isset($taken[$r->orderId]),
        ));
        usort($changes, static fn (OrderChangeRequest $a, OrderChangeRequest $b): int => $a->createdAtMillis <=> $b->createdAtMillis);
        foreach ($changes as $r) {
            $taken[$r->orderId] = true;
            $add(
                self::TODAY,
                'edit',
                'Review the new ' . self::fieldWord($r->field),
                $meta($number($r->orderId), $name($r->customerId), self::duration($nowMillis - $r->createdAtMillis) . ' ago'),
                '/changes',
                $button('Review'),
                customerId: $r->customerId,
            );
        }

        // Flagged orders nobody is working on yet. An address a rider may not
        // find is its own job (owner, 2026-12-15): text the address check,
        // wait for the reply, call if none comes.
        foreach ($flagged as $o) {
            if (isset($taken[$o->orderId])) {
                continue;
            }
            $a = $addressOrders[$o->orderId] ?? null;
            if ($a !== null) {
                $why = $a['kind'] === 'missing' ? 'part of the address is missing' : 'the address may be hard to find';
                $href = $orderHref($o->orderId);
                if ($a['sentAt'] === null) {
                    $add($o->riskLevel === RiskLevel::CRITICAL ? self::URGENT : self::TODAY, 'send',
                        'Confirm the address of ' . lcfirst($number($o->orderId)), $meta($name($o->customerId), $why), $href, $button('Open'), customerId: $o->customerId);
                } elseif ($a['repliedAt'] !== null && $a['repliedAt'] >= $a['sentAt']) {
                    $add(self::TODAY, 'chat', 'Check the address reply for ' . lcfirst($number($o->orderId)),
                        $meta($name($o->customerId), 'fix the address in Pancake POS if it changed'), $href, $button('Open'), customerId: $o->customerId);
                } elseif ($nowMillis - $a['sentAt'] >= self::ADDRESS_REPLY_WAIT_MS) {
                    $add(self::TODAY, 'clock', 'Call about the address of ' . lcfirst($number($o->orderId)),
                        $meta($name($o->customerId), 'no reply to the address text for ' . self::duration($nowMillis - $a['sentAt'])), $href, $button('Open'), customerId: $o->customerId);
                } else {
                    $add(self::LATER, 'clock', 'Waiting for the address reply on ' . lcfirst($number($o->orderId)),
                        $meta($name($o->customerId), 'address text sent ' . self::duration($nowMillis - $a['sentAt']) . ' ago'), $href, 'Open', customerId: $o->customerId);
                }
                continue;
            }
            $add(
                $o->riskLevel === RiskLevel::CRITICAL ? self::URGENT : self::TODAY,
                'box',
                'Check ' . lcfirst($number($o->orderId)),
                $meta($name($o->customerId), ucfirst(strtolower($o->riskLevel->value)) . ' risk', $mainReasons[$o->orderId] ?? ''),
                $orderHref($o->orderId),
                $button('Open'),
                customerId: $o->customerId,
            );
        }

        // Setup: a page without a store sends texts without a store name.
        if ($canConfigure) {
            foreach ($unlinkedPages as $p) {
                $page = str_starts_with($p['key'], 'page:') ? substr($p['key'], 5) : $p['key'];
                $add(self::LATER, 'store', 'Link “' . $page . '” to a store', $p['orders'] . ' order' . ($p['orders'] === 1 ? '' : 's'), '/stores', 'Link');
            }
        }

        $rank = [self::URGENT => 0, self::TODAY => 1, self::LATER => 2];
        $position = array_flip(array_keys($tasks));
        uksort($tasks, static fn (int $a, int $b): int => [$rank[$tasks[$a]['urgency']], $position[$a]] <=> [$rank[$tasks[$b]['urgency']], $position[$b]]);

        return array_values($tasks);
    }

    /** A case as a short thing to do. */
    public static function caseTask(InterventionType $type): string
    {
        return match ($type) {
            InterventionType::VERIFY_CONTACT => 'Check the phone number',
            InterventionType::COMPLETE_ADDRESS => 'Get the full address',
            InterventionType::CONFIRM_INTENT => 'Confirm the customer still wants it',
            InterventionType::RESCHEDULE_DELIVERY => 'Agree a delivery time',
            InterventionType::HOLD_DISPATCH => 'Hold the order before it ships',
            InterventionType::RECOVER_FAILED_DELIVERY => 'Rebook the failed delivery',
            InterventionType::LAST_CHANCE_CONTACT => 'Call before it is returned',
            InterventionType::CANCEL_ORDER => 'Cancel the order in Pancake',
        };
    }

    private static function fieldWord(ChangeField $field): string
    {
        return match ($field) {
            ChangeField::ADDRESS_LINE => 'address',
            ChangeField::BARANGAY => 'barangay',
            ChangeField::CITY_MUNICIPALITY => 'city',
            ChangeField::PROVINCE => 'province',
            ChangeField::CONTACT_NUMBER => 'phone number',
            ChangeField::RECIPIENT_NAME => 'receiver',
            ChangeField::ITEMS => 'items',
            ChangeField::CANCELLATION => 'cancellation',
        };
    }

    /** How long, in a few words: "40 min", "3 h", "2 days". */
    /** A customer's text in one or two lines: longer ones end in "...". */
    public static function quote(string $body): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $body));

        return mb_strlen($flat) > 110 ? rtrim(mb_substr($flat, 0, 107)) . '...' : $flat;
    }

    public static function duration(int $millis): string
    {
        $m = intdiv(max(0, $millis), 60_000);

        return match (true) {
            $m < 1 => 'under a minute',
            $m < 60 => $m . ' min',
            $m < 1440 => intdiv($m, 60) . ' h',
            default => intdiv($m, 1440) . (intdiv($m, 1440) === 1 ? ' day' : ' days'),
        };
    }
}
