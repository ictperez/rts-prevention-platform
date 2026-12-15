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

    /**
     * @param list<Conversation> $waitingChats conversations that need a person
     * @param list<RtsIntervention> $openCases open or in progress
     * @param list<OrderChangeRequest> $pendingChanges waiting for a decision
     * @param list<Order> $flagged open orders at Medium risk or above, worst first
     * @param array<string,string> $orderNumbers order id => number shown to staff
     * @param array<string,string> $customerNames customer id => name
     * @param array<string,string> $mainReasons order id => its main reason, in words
     * @param list<array{key:string,orders:int}> $unlinkedPages
     * @return list<array{urgency:string,icon:string,title:string,meta:string,href:string,button:string}>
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
    ): array {
        $tasks = [];
        $taken = [];
        $number = static fn (string $orderId): string => 'Order ' . ($orderNumbers[$orderId] ?? $orderId);
        $name = static fn (string $customerId): string => $customerNames[$customerId] ?? '';
        $orderHref = static fn (string $orderId): string => '/orders/' . rawurlencode($orderId);
        $button = static fn (string $action): string => $canAct ? $action : 'Open';
        $meta = static fn (string ...$parts): string => implode(' · ', array_filter($parts, static fn (string $p): bool => $p !== ''));
        $add = static function (string $urgency, string $icon, string $title, string $meta, string $href, string $button) use (&$tasks): void {
            $tasks[] = ['urgency' => $urgency, 'icon' => $icon, 'title' => $title, 'meta' => $meta, 'href' => $href, 'button' => $button];
        };

        // Orders the customer will not accept: stop them before they ship.
        $stop = [];
        foreach ($pendingChanges as $r) {
            if ($r->field === ChangeField::CANCELLATION && !isset($stop[$r->orderId])) {
                $stop[$r->orderId] = [$r->createdAtMillis, $r->customerId, 'asked to cancel'];
            }
        }
        foreach ($openCases as $c) {
            if (($c->type === InterventionType::HOLD_DISPATCH || $c->type === InterventionType::CANCEL_ORDER) && !isset($stop[$c->orderId])) {
                $stop[$c->orderId] = [$c->createdAtMillis, $c->customerId, $c->classificationIntent === 'DID_NOT_ORDER' ? 'says they did not order' : 'will not accept it'];
            }
        }
        uasort($stop, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($stop as $orderId => [, $customerId, $why]) {
            $taken[$orderId] = true;
            $add(self::URGENT, 'alert', 'Stop ' . lcfirst($number($orderId)) . ' before it ships', $meta($name($customerId), $why), $orderHref($orderId), 'Open');
        }

        // Customers waiting for a reply, longest wait first.
        $since = static fn (Conversation $c): int => $c->lastInboundAtMillis ?? $c->updatedAtMillis;
        usort($waitingChats, static fn (Conversation $a, Conversation $b): int => $since($a) <=> $since($b));
        foreach ($waitingChats as $c) {
            if ($c->orderId !== null) {
                $taken[$c->orderId] = true;
            }
            $waited = $nowMillis - $since($c);
            $add(
                $waited >= self::CHAT_URGENT_AFTER_MS ? self::URGENT : self::TODAY,
                'chat',
                'Reply to ' . ($name($c->customerId) !== '' ? $name($c->customerId) : 'a customer'),
                'waiting ' . self::duration($waited),
                \Rts\Application\Controllers::threadLink($c->customerId, $c->conversationId),
                $button('Reply'),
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
            );
        }

        // Flagged orders nobody is working on yet.
        foreach ($flagged as $o) {
            if (isset($taken[$o->orderId])) {
                continue;
            }
            $add(
                $o->riskLevel === RiskLevel::CRITICAL ? self::URGENT : self::TODAY,
                'box',
                'Check ' . lcfirst($number($o->orderId)),
                $meta($name($o->customerId), ucfirst(strtolower($o->riskLevel->value)) . ' risk', $mainReasons[$o->orderId] ?? ''),
                $orderHref($o->orderId),
                $button('Open'),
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
