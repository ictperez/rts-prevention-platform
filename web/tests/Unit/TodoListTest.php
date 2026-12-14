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
        return TodoList::build($chats, $cases, $changes, $flagged, [], ['cus_a' => 'Ana', 'cus_b' => 'Ben'], ['a' => 'Ask the customer for a landmark'], $unlinked, self::NOW, $canAct, $canConfigure);
    }

    #[Test]
    public function nothing_to_do_is_an_empty_list(): void
    {
        self::assertSame([], self::build());
    }

    #[Test]
    public function an_order_to_stop_comes_first_and_is_not_counted_again(): void
    {
        $todo = self::build(
            chats: [self::chat('b', 'b', 10 * 60_000)],
            cases: [self::intervention('x', InterventionType::HOLD_DISPATCH)],
            changes: [self::change('x', ChangeField::CANCELLATION), self::change('y', ChangeField::ADDRESS_LINE)],
            flagged: [self::order('x', RiskLevel::CRITICAL), self::order('a', RiskLevel::MEDIUM)],
        );

        self::assertSame('urgent', $todo[0]['urgency']);
        self::assertSame('1 order to stop before it ships', $todo[0]['title']);
        self::assertSame('Order x', $todo[0]['items'][0]['label'], 'without a Pancake number the order id is shown');
        $titles = array_column($todo, 'title');
        self::assertContains('1 correction to decide', $titles);
        self::assertContains('1 flagged order nobody is working on', $titles, 'x is already in the stop item; only a is left');
        self::assertContains('1 customer waiting for a reply', $titles);
    }

    #[Test]
    public function a_long_wait_makes_chats_urgent_and_shows_how_long(): void
    {
        $short = self::build(chats: [self::chat('a', null, 20 * 60_000)]);
        $long = self::build(chats: [self::chat('a', null, 20 * 60_000), self::chat('b', null, 3 * self::HOUR)]);

        self::assertSame('today', $short[0]['urgency']);
        self::assertSame('urgent', $long[0]['urgency']);
        self::assertSame('Ben', $long[0]['items'][0]['label'], 'longest wait first');
        self::assertSame('waiting 3 h', $long[0]['items'][0]['meta']);
    }

    #[Test]
    public function overdue_cases_are_urgent_and_shown_apart(): void
    {
        $todo = self::build(cases: [
            self::intervention('a', InterventionType::COMPLETE_ADDRESS, self::NOW - 2 * self::HOUR),
            self::intervention('b', InterventionType::VERIFY_CONTACT, self::NOW + self::HOUR),
        ]);

        self::assertSame('1 case past due', $todo[0]['title']);
        self::assertSame('urgent', $todo[0]['urgency']);
        self::assertStringContainsString('due 2 h ago', $todo[0]['items'][0]['meta']);
        self::assertSame('1 open case on at-risk orders', $todo[1]['title']);
    }

    #[Test]
    public function a_flagged_order_shows_its_first_step_and_only_three_are_listed(): void
    {
        $flagged = [self::order('a', RiskLevel::HIGH)];
        foreach (['c', 'd', 'e', 'f'] as $id) {
            $flagged[] = self::order($id, RiskLevel::MEDIUM);
        }

        $todo = self::build(flagged: $flagged);

        self::assertSame('today', $todo[0]['urgency'], 'no critical order');
        self::assertSame('Order a · Ana', $todo[0]['items'][0]['label']);
        self::assertSame('High risk: Ask the customer for a landmark', $todo[0]['items'][0]['meta']);
        self::assertCount(3, $todo[0]['items']);
        self::assertSame(2, $todo[0]['more']);
    }

    #[Test]
    public function unlinked_pages_are_for_later_and_only_for_those_who_can_link(): void
    {
        $pages = [['key' => 'page:Old Checkout', 'orders' => 4]];

        $todo = self::build(chats: [self::chat('a', null, 60_000)], unlinked: $pages);
        self::assertSame('later', $todo[array_key_last($todo)]['urgency']);
        self::assertSame('Old Checkout', $todo[array_key_last($todo)]['items'][0]['label']);

        self::assertSame([], self::build(unlinked: $pages, canConfigure: false));
    }

    #[Test]
    public function a_viewer_is_offered_to_look_not_to_act(): void
    {
        $todo = self::build(chats: [self::chat('a', null, 60_000)], canAct: false);

        self::assertSame('See them', $todo[0]['cta']);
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
