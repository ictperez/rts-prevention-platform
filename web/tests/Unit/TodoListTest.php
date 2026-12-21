<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\TodoList;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Change\ChangeSource;
use Rts\Domain\Change\OrderChangeRequest;
use Rts\Domain\Change\ReviewRoute;
use Rts\Domain\Conversation\Conversation;
use Rts\Domain\Intervention\InterventionType;
use Rts\Domain\Intervention\RtsIntervention;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;

/** The dashboard to-do: most urgent first, each order counted once, names shown. */
final class TodoListTest extends TestCase
{
    private const NOW = 1_797_210_000_000;
    private const HOUR = 3_600_000;

    private static function order(string $id, RiskLevel $risk): Order
    {
        return new Order($id, 'cus_' . $id, LifecycleState::ORDER_CREATED, $risk, '100.00', 'PHP', '1 St', 'B', 'C', 'P', self::NOW, [], 'P' . $id);
    }

    private static function chat(string $id, ?string $orderId, int $waitedMs): Conversation
    {
        return new Conversation('conv_' . $id, 'cus_' . $id, $orderId, lastInboundAtMillis: self::NOW - $waitedMs, updatedAtMillis: self::NOW - $waitedMs);
    }

    private static function intervention(string $orderId, InterventionType $type, ?int $dueAt = null): RtsIntervention
    {
        return new RtsIntervention('int_' . $orderId, $orderId, 'cus_' . $orderId, $type, [], RiskLevel::HIGH, 50.0, LifecycleState::ORDER_CREATED, self::NOW - self::HOUR, dueAtMillis: $dueAt);
    }

    private static function change(string $orderId, ChangeField $field): OrderChangeRequest
    {
        return new OrderChangeRequest('req_' . $orderId, $orderId, 'cus_' . $orderId, $field, 'old', 'new', ChangeSource::INBOUND_SMS, 'ref', ReviewRoute::HUMAN, 'HIGH', self::NOW - 5 * self::HOUR);
    }

    private static function build(array $chats = [], array $cases = [], array $changes = [], array $flagged = [], array $unlinked = [], bool $canAct = true, bool $canConfigure = true): array
    {
        return TodoList::build($chats, $cases, $changes, $flagged, [], ['cus_a' => 'Ana', 'cus_b' => 'Ben'], ['a' => 'the address is incomplete'], $unlinked, self::NOW, $canAct, $canConfigure);
    }

    #[Test]
    public function nothing_to_do_is_an_empty_list(): void
    {
        self::assertSame([], self::build());
    }

    #[Test]
    public function each_task_starts_with_what_to_do_and_an_order_appears_once(): void
    {
        $todo = self::build(
            chats: [self::chat('b', 'b', 10 * 60_000)],
            cases: [self::intervention('x', InterventionType::HOLD_DISPATCH)],
            changes: [self::change('x', ChangeField::CANCELLATION), self::change('y', ChangeField::ADDRESS_LINE)],
            flagged: [self::order('x', RiskLevel::CRITICAL), self::order('a', RiskLevel::MEDIUM), self::order('b', RiskLevel::HIGH)],
        );

        self::assertSame(['urgent', 'Cancel order x in Pancake POS', 'asked to cancel by text'], [$todo[0]['urgency'], $todo[0]['title'], $todo[0]['meta']]);
        self::assertSame([
            'Cancel order x in Pancake POS',
            'Reply to Ben',
            'Review the new address',
            'Check order a',
        ], array_column($todo, 'title'), 'x and b are not repeated as flagged orders');
        self::assertSame('Ana · Medium risk · the address is incomplete', $todo[3]['meta']);
        self::assertSame('/orders/a', $todo[3]['href']);
    }

    #[Test]
    public function a_cancel_request_or_did_not_order_is_a_job_in_pancake_pos(): void
    {
        $case = static fn (string $orderId, InterventionType $type, string $intent): RtsIntervention => new RtsIntervention(
            'int_' . $orderId, $orderId, 'cus_' . $orderId, $type, [], RiskLevel::CRITICAL, 90.0, LifecycleState::ORDER_CREATED,
            self::NOW - self::HOUR, classificationIntent: $intent,
        );
        $todo = self::build(cases: [
            $case('a', InterventionType::HOLD_DISPATCH, 'CANCELLATION_REQUEST'),
            $case('b', InterventionType::HOLD_DISPATCH, 'DID_NOT_ORDER'),
            $case('x', InterventionType::HOLD_DISPATCH, 'ADDRESS_CORRECTION'),
            $case('y', InterventionType::RECOVER_FAILED_DELIVERY, 'CANCELLATION_REQUEST'),
        ]);
        $rows = array_map(static fn (array $t): array => [$t['urgency'], $t['title'], $t['meta']], $todo);

        self::assertContains(['urgent', 'Cancel order a in Pancake POS', 'Ana · asked to cancel by text'], $rows);
        self::assertContains(['urgent', 'Cancel order b in Pancake POS', 'Ben · says they did not order'], $rows);
        self::assertContains(['urgent', 'Stop order x before it ships', 'the address is being corrected'], $rows);
        self::assertContains(['urgent', 'Call about order y and tell J&T: it has already shipped', 'asked to cancel by text'], $rows);
    }

    #[Test]
    public function a_cancel_job_on_an_order_that_has_since_shipped_says_to_tell_jt(): void
    {
        // Owner's feedback, 2026-12-21: a shipped order still said "Cancel in
        // Pancake POS before it ships".
        $case = static fn (string $orderId, InterventionType $type, string $intent): RtsIntervention => new RtsIntervention(
            'int_' . $orderId, $orderId, 'cus_' . $orderId, $type, [], RiskLevel::CRITICAL, 90.0, LifecycleState::ORDER_CREATED,
            self::NOW - self::HOUR, classificationIntent: $intent,
        );
        $todo = TodoList::build([], [$case('a', InterventionType::HOLD_DISPATCH, 'CANCELLATION_REQUEST')], [], [], [], [], [], [], self::NOW, true, true, shipped: ['a' => true]);

        self::assertSame('Call about order a and tell J&T: it has already shipped', $todo[0]['title']);
    }

    #[Test]
    public function a_long_wait_is_urgent_and_the_longest_wait_comes_first(): void
    {
        $todo = self::build(chats: [self::chat('a', null, 20 * 60_000), self::chat('b', null, 3 * self::HOUR)]);

        self::assertSame(['Reply to Ben', 'urgent', 'waiting 3 h'], [$todo[0]['title'], $todo[0]['urgency'], $todo[0]['meta']]);
        self::assertSame(['Reply to Ana', 'today', 'waiting 20 min'], [$todo[1]['title'], $todo[1]['urgency'], $todo[1]['meta']]);
        self::assertSame('Reply', $todo[0]['button']);
    }

    #[Test]
    public function cases_read_as_short_tasks_and_overdue_ones_are_urgent(): void
    {
        $todo = self::build(cases: [
            self::intervention('b', InterventionType::VERIFY_CONTACT, self::NOW + self::HOUR),
            self::intervention('a', InterventionType::COMPLETE_ADDRESS, self::NOW - 2 * self::HOUR),
        ]);

        self::assertSame(['Get the full address', 'urgent', 'Order a · Ana · overdue 2 h'], [$todo[0]['title'], $todo[0]['urgency'], $todo[0]['meta']]);
        self::assertSame(['Check the phone number', 'today'], [$todo[1]['title'], $todo[1]['urgency']]);
    }

    #[Test]
    public function a_critical_flagged_order_is_urgent(): void
    {
        $todo = self::build(flagged: [self::order('c', RiskLevel::HIGH), self::order('d', RiskLevel::CRITICAL)]);

        self::assertSame(['Check order d', 'urgent'], [$todo[0]['title'], $todo[0]['urgency']]);
        self::assertSame('today', $todo[1]['urgency']);
    }

    #[Test]
    public function unlinked_pages_come_last_and_only_for_those_who_can_link(): void
    {
        $pages = [['key' => 'page:Old Checkout', 'orders' => 4]];

        $todo = self::build(chats: [self::chat('a', null, 60_000)], unlinked: $pages);
        self::assertSame(['Link “Old Checkout” to a store', 'later', '4 orders'], [$todo[1]['title'], $todo[1]['urgency'], $todo[1]['meta']]);

        self::assertSame([], self::build(unlinked: $pages, canConfigure: false));
    }

    #[Test]
    public function a_viewer_is_offered_to_open_not_to_act(): void
    {
        $todo = self::build(chats: [self::chat('a', null, 60_000)], canAct: false);

        self::assertSame('Open', $todo[0]['button']);
    }

    #[Test]
    public function durations_read_naturally(): void
    {
        self::assertSame('under a minute', TodoList::duration(10_000));
        self::assertSame('40 min', TodoList::duration(40 * 60_000));
        self::assertSame('3 h', TodoList::duration(3 * self::HOUR));
        self::assertSame('1 day', TodoList::duration(25 * self::HOUR));
        self::assertSame('2 days', TodoList::duration(49 * self::HOUR));
    }
}
