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
 * The dashboard to-do: what a person should do now, most urgent first.
 *
 * Each item names the actual orders or customers (up to three) so the work
 * can start from the dashboard. An order appears under one item only, the most
 * urgent one, so the list does not count the same job twice. Pure: the
 * controller gathers the data, this decides the order and the wording.
 */
final class TodoList
{
    public const URGENT = 'urgent';
    public const TODAY = 'today';
    public const LATER = 'later';

    /** A customer waiting longer than this makes the chats item urgent. */
    public const CHAT_URGENT_AFTER_MS = 2 * 3_600_000;

    private const SHOW = 3;

    /**
     * @param list<Conversation> $waitingChats conversations that need a person
     * @param list<RtsIntervention> $openCases open or in progress
     * @param list<OrderChangeRequest> $pendingChanges waiting for a decision
     * @param list<Order> $flagged open orders at Medium risk or above, worst first
     * @param array<string,string> $orderNumbers order id => number shown to staff
     * @param array<string,string> $customerNames customer id => name
     * @param array<string,string> $firstSteps order id => the first thing to do
     * @param list<array{key:string,orders:int}> $unlinkedPages
     * @return list<array{urgency:string,icon:string,title:string,why:string,href:string,cta:string,items:list<array{href:string,label:string,meta:string}>,more:int}>
     */
    public static function build(
        array $waitingChats,
        array $openCases,
        array $pendingChanges,
        array $flagged,
        array $orderNumbers,
        array $customerNames,
        array $firstSteps,
        array $unlinkedPages,
        int $nowMillis,
        bool $canAct,
        bool $canConfigure,
    ): array {
        $todo = [];
        $taken = [];
        $number = static fn (string $orderId): string => 'Order ' . ($orderNumbers[$orderId] ?? $orderId);
        $orderHref = static fn (string $orderId): string => '/orders/' . rawurlencode($orderId);
        $verb = static fn (string $action): string => $canAct ? $action : 'See them';

        // 1. Orders the customer will not accept: stop them before they ship.
        $stop = [];
        foreach ($pendingChanges as $r) {
            if ($r->field === ChangeField::CANCELLATION && !isset($stop[$r->orderId])) {
                $stop[$r->orderId] = ['since' => $r->createdAtMillis, 'meta' => 'customer asked to cancel'];
            }
        }
        foreach ($openCases as $c) {
            if (($c->type === InterventionType::HOLD_DISPATCH || $c->type === InterventionType::CANCEL_ORDER) && !isset($stop[$c->orderId])) {
                $stop[$c->orderId] = ['since' => $c->createdAtMillis, 'meta' => lcfirst($c->type->describe())];
            }
        }
        if ($stop !== []) {
            uasort($stop, static fn (array $a, array $b): int => $a['since'] <=> $b['since']);
            $items = [];
            foreach ($stop as $orderId => $s) {
                $taken[$orderId] = true;
                $items[] = ['href' => $orderHref($orderId), 'label' => $number($orderId), 'meta' => $s['meta']];
            }
            $todo[] = self::item(
                self::URGENT,
                'alert',
                self::plural(count($stop), 'order') . ' to stop before ' . (count($stop) === 1 ? 'it ships' : 'they ship'),
                'The customer will not accept ' . (count($stop) === 1 ? 'it' : 'them') . '. Hold or cancel in Pancake before packing; a refused parcel is paid for both ways.',
                '/interventions',
                $verb('Open cases'),
                $items,
            );
        }

        // 2. Customers waiting for a reply, longest wait first.
        if ($waitingChats !== []) {
            $since = static fn (Conversation $c): int => $c->lastInboundAtMillis ?? $c->updatedAtMillis;
            usort($waitingChats, static fn (Conversation $a, Conversation $b): int => $since($a) <=> $since($b));
            $oldest = $nowMillis - $since($waitingChats[0]);
            $items = [];
            foreach ($waitingChats as $c) {
                if ($c->orderId !== null) {
                    $taken[$c->orderId] = true;
                }
                $items[] = [
                    'href' => '/conversations/' . rawurlencode($c->conversationId),
                    'label' => $customerNames[$c->customerId] ?? 'Customer',
                    'meta' => 'waiting ' . self::duration($nowMillis - $since($c)),
                ];
            }
            $n = count($waitingChats);
            $todo[] = self::item(
                $oldest >= self::CHAT_URGENT_AFTER_MS ? self::URGENT : self::TODAY,
                'chat',
                self::plural($n, 'customer') . ' waiting for a reply',
                'Longest wait: ' . self::duration($oldest) . '. A quick answer keeps the customer ready to receive the parcel.',
                '/conversations',
                $verb('Answer'),
                $items,
            );
        }

        // 3. Cases past their due time, then 5. the rest of the open cases.
        $overdue = [];
        $other = [];
        foreach ($openCases as $c) {
            if (isset($taken[$c->orderId])) {
                continue;
            }
            if ($c->isOverdue($nowMillis)) {
                $overdue[] = $c;
            } else {
                $other[] = $c;
            }
        }
        $caseItem = static function (RtsIntervention $c) use ($number, $orderHref, $nowMillis): array {
            return [
                'href' => $orderHref($c->orderId),
                'label' => $number($c->orderId),
                'meta' => lcfirst($c->type->describe()) . ($c->isOverdue($nowMillis) && $c->dueAtMillis !== null
                    ? ' · due ' . self::duration($nowMillis - $c->dueAtMillis) . ' ago' : ''),
            ];
        };
        if ($overdue !== []) {
            usort($overdue, static fn (RtsIntervention $a, RtsIntervention $b): int => (int) $a->dueAtMillis <=> (int) $b->dueAtMillis);
            foreach ($overdue as $c) {
                $taken[$c->orderId] = true;
            }
            $todo[] = self::item(
                self::URGENT,
                'clock',
                self::plural(count($overdue), 'case') . ' past due',
                'These were due to be sorted already. Each one says what to do.',
                '/interventions',
                $verb('Follow up'),
                array_map($caseItem, $overdue),
            );
        }

        // 4. Corrections waiting for a decision.
        $changes = array_values(array_filter(
            $pendingChanges,
            static fn (OrderChangeRequest $r): bool => $r->field !== ChangeField::CANCELLATION && !isset($taken[$r->orderId]),
        ));
        if ($changes !== []) {
            usort($changes, static fn (OrderChangeRequest $a, OrderChangeRequest $b): int => $a->createdAtMillis <=> $b->createdAtMillis);
            $items = [];
            foreach ($changes as $r) {
                $taken[$r->orderId] = true;
                $items[] = [
                    'href' => $orderHref($r->orderId),
                    'label' => $number($r->orderId),
                    'meta' => mb_strtolower($r->field->label()) . ' · ' . self::duration($nowMillis - $r->createdAtMillis),
                ];
            }
            $todo[] = self::item(
                self::TODAY,
                'edit',
                self::plural(count($changes), 'correction') . ' to decide',
                'Customers sent new details. Fix them in Pancake before the parcel is packed, then mark them done.',
                '/changes',
                $verb('Review'),
                $items,
            );
        }

        if ($other !== []) {
            foreach ($other as $c) {
                $taken[$c->orderId] = true;
            }
            $todo[] = self::item(
                self::TODAY,
                'flag',
                self::plural(count($other), 'open case') . ' on at-risk orders',
                'Contact the customer or fix the order, then press Done or Could not sort it.',
                '/interventions',
                $verb('Follow up'),
                array_map($caseItem, $other),
            );
        }

        // 6. Flagged orders nobody is working on yet.
        $untouched = array_values(array_filter($flagged, static fn (Order $o): bool => !isset($taken[$o->orderId])));
        if ($untouched !== []) {
            $critical = false;
            $items = [];
            foreach ($untouched as $o) {
                $critical = $critical || $o->riskLevel === RiskLevel::CRITICAL;
                $step = $firstSteps[$o->orderId] ?? '';
                $items[] = [
                    'href' => $orderHref($o->orderId),
                    'label' => $number($o->orderId) . (isset($customerNames[$o->customerId]) ? ' · ' . $customerNames[$o->customerId] : ''),
                    'meta' => ucfirst(strtolower($o->riskLevel->value)) . ' risk' . ($step !== '' ? ': ' . $step : ''),
                ];
            }
            $todo[] = self::item(
                $critical ? self::URGENT : self::TODAY,
                'alert',
                self::plural(count($untouched), 'flagged order') . ' nobody is working on',
                'No case, chat or correction is open on ' . (count($untouched) === 1 ? 'it' : 'them') . ' yet. Do the first step shown.',
                '/orders?attention=1&sort=risk',
                $verb('Check them'),
                $items,
            );
        }

        // 7. Setup: pages without a store send texts without a store name.
        if ($canConfigure && $unlinkedPages !== []) {
            $orders = array_sum(array_column($unlinkedPages, 'orders'));
            $todo[] = self::item(
                self::LATER,
                'store',
                self::plural(count($unlinkedPages), 'page') . ' not linked to a store',
                'Texts for their ' . self::plural($orders, 'order') . ' start without a store name.',
                '/stores',
                'Link them',
                array_map(static fn (array $p): array => [
                    'href' => '/stores',
                    'label' => str_starts_with($p['key'], 'page:') ? substr($p['key'], 5) : $p['key'],
                    'meta' => self::plural($p['orders'], 'order'),
                ], $unlinkedPages),
            );
        }

        $rank = [self::URGENT => 0, self::TODAY => 1, self::LATER => 2];
        $position = array_flip(array_keys($todo));
        uksort($todo, static fn (int $a, int $b): int => [$rank[$todo[$a]['urgency']], $position[$a]] <=> [$rank[$todo[$b]['urgency']], $position[$b]]);

        return array_values($todo);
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

    private static function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }

    /**
     * @param list<array{href:string,label:string,meta:string}> $items
     * @return array{urgency:string,icon:string,title:string,why:string,href:string,cta:string,items:list<array{href:string,label:string,meta:string}>,more:int}
     */
    private static function item(string $urgency, string $icon, string $title, string $why, string $href, string $cta, array $items): array
    {
        return [
            'urgency' => $urgency,
            'icon' => $icon,
            'title' => $title,
            'why' => $why,
            'href' => $href,
            'cta' => $cta,
            'items' => array_slice($items, 0, self::SHOW),
            'more' => max(0, count($items) - self::SHOW),
        ];
    }
}
