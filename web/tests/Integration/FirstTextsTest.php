<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\FirstTexts;
use Rts\Application\Gates;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Order\Transition;
use Rts\Domain\Order\TransitionSource;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Owner, 2026-12-15: "some of orders were not sent an automatic sms after
 * ordering". A first text that could not be made (no address yet) or was
 * stopped because the order moved on is made later, where it still fits.
 */
final class FirstTextsTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        (new \Rts\Application\TestOrders($this->app(self::NOW)))->installDefaults(self::NOW);
        $this->app(self::NOW)->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
    }

    private function app(int $now): App
    {
        return new App($this->db, Gates::allClosed(), new FakeSmsTransport($now), null, Clock::fixedAt($now));
    }

    private function order(string $id, bool $withAddress = true, int $at = self::NOW): Order
    {
        $order = new Order(
            orderId: $id, customerId: 'cus_1', lifecycleState: LifecycleState::ORDER_CREATED, riskLevel: RiskLevel::NONE,
            codAmount: '799.00', currency: 'PHP',
            addressLine: $withAddress ? 'Blk 5 Lot 12 Rizal Street' : '',
            barangay: $withAddress ? 'Poblacion' : '', cityMunicipality: $withAddress ? 'Makati' : '', province: $withAddress ? 'Metro Manila' : '',
            createdAtMillis: $at,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '799.00']],
        );
        $this->app($at)->orderService->recordNewOrder($order, $at, 'intake_' . $id);

        return $order;
    }

    private function withAddress(string $id): void
    {
        $o = $this->app(self::NOW)->orders->find($id);
        $this->app(self::NOW)->orders->refreshFromPancake(new Order($o->orderId, $o->customerId, $o->lifecycleState, $o->riskLevel,
            $o->codAmount, $o->currency, 'Blk 5 Lot 12 Rizal Street', 'Poblacion', 'Makati', 'Metro Manila', $o->createdAtMillis, $o->items));
    }

    private function moveTo(string $id, LifecycleState $state, int $at, ?string $waybill = null): void
    {
        $app = $this->app($at);
        $o = $app->orders->find($id);
        if ($waybill !== null) {
            $o->waybillNo = $waybill;
            $app->orders->save($o);
        }
        $app->orderService->applyTransition($o, new Transition($state, TransitionSource::PANCAKE, 'p:' . $id . ':' . $state->value, 'pancake-sync', $at));
    }

    private function textStatus(string $messageId): ?string
    {
        $s = $this->db->pdo->prepare('SELECT status FROM sms_outbox WHERE message_id = ?');
        $s->execute([$messageId]);
        $v = $s->fetchColumn();

        return $v === false ? null : (string) $v;
    }

    #[Test]
    public function a_first_text_that_could_not_be_made_is_made_once_the_address_arrives(): void
    {
        $this->order('ord_1', withAddress: false);
        self::assertNull($this->textStatus('msg_ORDER_CONFIRMATION_ord_1'), 'no address: the text cannot be made');
        $why = $this->app(self::NOW)->firstTexts->explain($this->app(self::NOW)->orders->find('ord_1'), self::NOW);
        self::assertSame(FirstTexts::NONE, $why['state']);
        self::assertStringContainsString('could not be made', $why['label']);
        self::assertStringContainsString('no delivery address yet', $why['detail']);

        self::assertSame(0, $this->app(self::NOW)->firstTexts->catchUp(self::NOW + 60_000), 'still no address: nothing');
        $this->withAddress('ord_1');
        self::assertSame(1, $this->app(self::NOW + 120_000)->queuedTexts->refresh(self::NOW + 120_000)['requeued']);
        self::assertSame('QUEUED', $this->textStatus('msg_ORDER_CONFIRMATION_ord_1'), 'under the usual id, held: sending is closed here');
        self::assertSame(0, $this->app(self::NOW)->firstTexts->catchUp(self::NOW + 180_000), 'once only');
        self::assertSame(FirstTexts::WAITING, $this->app(self::NOW)->firstTexts->explain($this->app(self::NOW)->orders->find('ord_1'), self::NOW)['state']);
    }

    #[Test]
    public function its_shipped_text_still_goes_when_the_first_one_could_not_be_made(): void
    {
        $this->order('ord_1', withAddress: false);
        $this->moveTo('ord_1', LifecycleState::COURIER_HANDOVER, self::NOW + self::HOUR, '900000000001');
        // The order was shipped with no address on record: the shipped text
        // still needs one, so nothing yet; the point is that it was tried.
        $run = null;
        foreach ($this->app(self::NOW)->automations->runsForOrder('ord_1') as $r) {
            if ($r->automationId === DefaultAutomations::STATUS_ON_COURIER_HANDOVER) {
                $run = $r;
            }
        }
        self::assertNotNull($run);
        self::assertNotSame(\Rts\Domain\Automation\RunOutcome::SKIPPED_CONDITIONS, $run->outcome, 'the order counts as one that took the first-text path');
    }

    #[Test]
    public function a_first_text_waiting_while_the_order_is_packed_is_kept_and_one_stopped_for_it_is_made_again(): void
    {
        $this->order('ord_1');
        $this->moveTo('ord_1', LifecycleState::ORDER_PACKED, self::NOW + 60_000);
        $this->app(self::NOW)->queuedTexts->refresh(self::NOW + 120_000);
        self::assertSame('QUEUED', $this->textStatus('msg_ORDER_CONFIRMATION_ord_1'), 'still true: we received your order');

        // As the last release left it: stopped because the order moved on.
        $this->app(self::NOW)->messages->cancelQueued('msg_ORDER_CONFIRMATION_ord_1', \Rts\Application\QueuedTexts::MOVED_ON);
        self::assertSame(1, $this->app(self::NOW)->firstTexts->catchUp(self::NOW + 180_000));
        self::assertSame('QUEUED', $this->textStatus('msg_ORDER_CONFIRMATION_ord_1_resent'));
    }

    #[Test]
    public function no_late_first_text_when_staff_stopped_it_the_order_shipped_is_old_or_the_automation_is_off(): void
    {
        $this->order('ord_stop');
        $this->app(self::NOW)->queuedTexts->stop(['msg_ORDER_CONFIRMATION_ord_stop'], 'agent@example.test');

        $this->order('ord_ship', withAddress: false);
        $this->moveTo('ord_ship', LifecycleState::COURIER_HANDOVER, self::NOW + 60_000, '900000000002');
        $this->withAddress('ord_ship');

        $this->order('ord_old', withAddress: false, at: self::NOW - 3 * 24 * self::HOUR);
        $this->withAddress('ord_old');

        self::assertSame(0, $this->app(self::NOW)->firstTexts->catchUp(self::NOW + 120_000));

        $this->order('ord_off', withAddress: false);
        $this->withAddress('ord_off');
        $auto = $this->app(self::NOW)->automations->find(DefaultAutomations::AWARENESS_ON_ORDER_CREATED);
        $this->app(self::NOW)->automations->save(new \Rts\Domain\Automation\Automation(
            $auto->automationId, $auto->name, $auto->description, false, $auto->trigger, $auto->conditions, $auto->actions,
            $auto->delay, $auto->priority, $auto->maxRetries, $auto->retryBackoff, $auto->rateLimit,
            $auto->idempotencyKeyTemplate, $auto->version + 1, $auto->createdAtMillis, self::NOW, 'lead@example.test',
        ));
        self::assertSame(0, $this->app(self::NOW)->firstTexts->catchUp(self::NOW + 120_000), 'the first text is switched off');

        $missing = array_map(static fn (array $m): string => $m['order']->orderId,
            $this->app(self::NOW)->firstTexts->missing(self::NOW - 5 * 24 * self::HOUR, self::NOW + 120_000));
        sort($missing);
        self::assertSame(['ord_off', 'ord_old', 'ord_ship', 'ord_stop'], $missing);
    }

    #[Test]
    public function a_history_order_is_explained_and_never_texted(): void
    {
        $app = $this->app(self::NOW);
        $order = new Order('ord_h', 'cus_1', LifecycleState::ORDER_CREATED, RiskLevel::NONE, '799.00', 'PHP',
            'Blk 5', 'Poblacion', 'Makati', 'Metro Manila', self::NOW, [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '799.00']]);
        $app->orders->save($order);
        $app->orders->appendEvent(new \Rts\Domain\Order\OrderEvent('evt_h', 'ord_h', 'IMPORTED', 'imported from Pancake as history', 'PANCAKE', 'pancake-sync', self::NOW));

        self::assertSame(0, $app->firstTexts->catchUp(self::NOW + 60_000));
        self::assertStringContainsString('before the Pancake link was started', $app->firstTexts->explain($order, self::NOW)['detail']);
    }
}
