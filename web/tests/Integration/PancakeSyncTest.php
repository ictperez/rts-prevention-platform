<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gates;
use Rts\Application\PancakeSync;
use Rts\Application\TestOrders;
use Rts\Domain\Order\LifecycleState;
use Rts\Infrastructure\Pancake\PancakeApiException;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Persistence\PancakeStateStore;
use Rts\Infrastructure\Sms\FakeSmsTransport;
use Rts\Tests\Support\FakePancakeClient;

/**
 * The read-only Pancake sync (slice 10), against a synthetic shop.
 *
 * The properties that matter most are the ones about who gets a text: only an
 * order created after the sync was started, still before dispatch, takes the
 * awareness path - and even then the send gates decide, so with the recipient
 * scope at its default a customer is never reached.
 */
final class PancakeSyncTest extends TestCase
{
    private const START = 1_797_210_000_000;          // 2026-12-14T01:00:00Z, when the sync is started
    private const NOW = self::START + 3_600_000;       // an hour later
    private const STAFF = '+639000000901';
    private const CUSTOMER = '+639000000101';

    private App $app;
    private FakeSmsTransport $transport;
    private FakePancakeClient $shop;
    private PancakeSync $sync;

    private function boot(array $env): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->transport = new FakeSmsTransport(self::NOW);
        $this->app = new App($db, Gates::fromEnvironment($env), $this->transport, null, Clock::fixedAt(self::NOW));
        (new TestOrders($this->app))->installDefaults(self::START);
        $this->shop = new FakePancakeClient();
        $this->sync = new PancakeSync($this->app, $this->shop, new PancakeStateStore($db));
    }

    /**
     * Switches a built-in text on as staff would, template and automation,
     * for tests of a text that ships off (owner, 2026-12-15: only the first
     * text and the shipped text are on).
     */
    private function switchOn(string $templateId, string $automationId): void
    {
        $t = $this->app->templates->find($templateId);
        $this->app->templates->save($t->withEnabled(true, 'lead@example.test', self::START));
        $a = $this->app->automations->find($automationId);
        $this->app->automations->save(new \Rts\Domain\Automation\Automation(
            $a->automationId, $a->name, $a->description, true, $a->trigger, $a->conditions, $a->actions,
            $a->delay, $a->priority, $a->maxRetries, $a->retryBackoff, $a->rateLimit,
            $a->idempotencyKeyTemplate, $a->version + 1, $a->createdAtMillis, self::START, 'staff:lead@example.test',
        ));
    }

    private function packedOn(): void
    {
        $this->switchOn(\Rts\Domain\Template\StatusUpdateTemplates::PACKED, \Rts\Domain\Automation\DefaultAutomations::STATUS_ON_PACKED);
    }

    private function cancelledOn(): void
    {
        $this->switchOn(\Rts\Domain\Template\StatusUpdateTemplates::CANCELLED, \Rts\Domain\Automation\DefaultAutomations::STATUS_ON_CANCELLED);
    }

    private function readsOpen(array $extra = []): array
    {
        return ['PANCAKE_ALLOW_READS' => 'true'] + $extra;
    }

    private static function utc(int $millis): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv($millis, 1000));
    }

    #[Test]
    public function with_reads_closed_nothing_is_requested_from_pancake(): void
    {
        $this->boot([]);
        $this->sync->start(self::START);
        $this->shop->put(FakePancakeClient::syntheticOrder(1, '09000000101', self::utc(self::NOW - 60_000)));

        $report = $this->sync->run(self::NOW);

        self::assertSame(0, $this->shop->calls);
        self::assertStringContainsString('PANCAKE_ALLOW_READS is closed', (string) $report->stoppedBecause);
        self::assertSame([], $this->app->orders->all());
    }

    #[Test]
    public function before_it_is_started_the_sync_reads_nothing(): void
    {
        $this->boot($this->readsOpen());

        $report = $this->sync->run(self::NOW);

        self::assertSame(0, $this->shop->calls);
        self::assertStringContainsString('pancake:start', (string) $report->stoppedBecause);
    }

    #[Test]
    public function a_new_order_takes_the_real_intake_path_and_a_customer_is_not_reached(): void
    {
        // Sending open, scope at its default: only the staff phone may be reached.
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->sync->start(self::START);
        $this->shop->put(FakePancakeClient::syntheticOrder(1418, '09000000101', self::utc(self::NOW - 600_000)));

        $report = $this->sync->run(self::NOW);

        self::assertTrue($report->completed(), implode("\n", $report->lines()));
        self::assertSame(1, $report->newWithAwareness);
        $order = $this->app->orders->find('ord_pk_1418');
        self::assertNotNull($order);
        self::assertSame('1418', $order->pancakeOrderId);
        self::assertSame('1250.00', $order->codAmount);

        $outbox = $this->app->messages->outboxForOrder('ord_pk_1418');
        self::assertCount(1, $outbox, 'ORDER_CREATED fired the awareness automation');
        self::assertSame('QUEUED', $outbox[0]['status'], 'held: a customer is not on the staff allowlist');
        self::assertCount(0, $this->transport->sentMessages(), 'nothing transmitted');
    }

    #[Test]
    public function a_new_order_for_the_staff_phone_is_sent_when_the_gate_is_open(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->sync->start(self::START);
        $this->shop->put(FakePancakeClient::syntheticOrder(2001, '09000000901', self::utc(self::NOW - 600_000)));

        $this->sync->run(self::NOW);

        $outbox = $this->app->messages->outboxForOrder('ord_pk_2001');
        self::assertCount(1, $outbox);
        self::assertSame('SENT', $outbox[0]['status']);
        self::assertStringContainsString('Synthetic Recipient', $outbox[0]['body'] ?? json_encode($outbox[0]));
    }

    #[Test]
    public function the_source_of_an_order_is_its_account_or_page_name(): void
    {
        $this->boot($this->readsOpen());
        $this->sync->start(self::START);
        $at = self::utc(self::NOW - 600_000);
        $this->shop->sources = [['id' => '10002', 'name' => 'Velotix Bikes PH', 'alias_name' => '', 'parent_id' => '', 'link' => '']];
        $this->shop->put(FakePancakeClient::syntheticOrder(3001, '09000000101', $at, ['account_name' => 'Home Haven', 'page_id' => '10001', 'order_sources' => -1, 'p_utm_source' => 'fb']));
        $this->shop->put(FakePancakeClient::syntheticOrder(3002, '09000000102', $at, ['page_id' => '10002']));
        $this->shop->put(FakePancakeClient::syntheticOrder(3003, '09000000103', $at, ['page_id' => '10003']));
        $this->shop->put(FakePancakeClient::syntheticOrder(3004, '09000000104', $at));

        $this->sync->run(self::NOW);

        $stores = $this->app->stores;
        self::assertSame(['page:Home Haven'], $stores->sourceKeysForOrder('ord_pk_3001'), 'the account name, nothing else');
        self::assertSame(['page:Velotix Bikes PH'], $stores->sourceKeysForOrder('ord_pk_3002'), 'named from the order-source list');
        self::assertSame(['page_id:10003'], $stores->sourceKeysForOrder('ord_pk_3003'), 'no name anywhere: kept by id so it can be linked');
        self::assertSame([], $stores->sourceKeysForOrder('ord_pk_3004'));
    }

    #[Test]
    public function the_backfill_names_pages_and_moves_store_links_from_page_ids_to_names(): void
    {
        $this->boot($this->readsOpen());
        $this->sync->start(self::START);
        $at = self::utc(self::NOW - 600_000);
        $this->shop->put(FakePancakeClient::syntheticOrder(3001, '09000000101', $at, ['account_name' => 'Home Haven']));
        $this->shop->put(FakePancakeClient::syntheticOrder(3003, '09000000103', $at, ['page_id' => '10003']));
        $this->sync->run(self::NOW);
        $stores = $this->app->stores;
        $stores->save(new \Rts\Domain\Store\Store('sto_1', 'Velotix', [], self::NOW, self::NOW, 'test'));
        $stores->assignKey('page_id:10003', 'sto_1');

        // An order imported by an earlier release has no source; the page now has a name in Pancake.
        $this->app->db->pdo->exec("DELETE FROM order_source_keys WHERE order_id = 'ord_pk_3001'");
        $this->shop->sources = [['id' => '10003', 'name' => 'Velotix Bikes PH', 'alias_name' => '', 'parent_id' => '', 'link' => '']];
        $this->shop->calls = 0;

        $first = $this->sync->backfillSourceKeys(pauseMicros: 0);
        $second = $this->sync->backfillSourceKeys(pauseMicros: 0);

        self::assertSame(['checked' => 2, 'named' => 2, 'unnamed' => 0, 'none' => 0, 'failed' => 0, 'remaining' => 0], $first);
        self::assertSame(['page:Home Haven'], $stores->sourceKeysForOrder('ord_pk_3001'));
        self::assertSame(['page:Velotix Bikes PH'], $stores->sourceKeysForOrder('ord_pk_3003'));
        self::assertSame('Velotix', $stores->storeNameForOrder('ord_pk_3003'), 'the link moved from the page id to its name');
        self::assertSame(['page:Velotix Bikes PH'], $stores->find('sto_1')->sourceKeys, 'and the bare id is gone');
        self::assertSame(0, $second['checked'], 'a named order is not read again');
        self::assertSame(2, $this->shop->calls, 'one order read, one source list read');
    }

    #[Test]
    public function sources_recorded_by_the_earlier_release_are_cleaned_up_once(): void
    {
        $this->boot($this->readsOpen());
        $pdo = $this->app->db->pdo;
        $pdo->exec("INSERT INTO order_source_keys (order_id, source_key) VALUES
            ('ord_a', 'order_sources:-1'), ('ord_a', 'account_name:Home Haven'), ('ord_a', 'page_id:10001'),
            ('ord_b', 'order_sources:-1'), ('ord_b', 'p_utm_source:fb'), ('ord_c', 'page_id:10009')");
        $stores = $this->app->stores;
        $stores->save(new \Rts\Domain\Store\Store('sto_1', 'Home Haven', [], self::NOW, self::NOW, 'test'));
        $stores->save(new \Rts\Domain\Store\Store('sto_2', 'Other', [], self::NOW, self::NOW, 'test'));
        $stores->assignKey('page_id:10001', 'sto_1');
        $stores->assignKey('order_sources:-1', 'sto_2');
        $stores->assignKey('page_id:10009', 'sto_2');

        self::assertGreaterThan(0, $stores->normalizeLegacyKeys());
        self::assertSame(0, $stores->normalizeLegacyKeys(), 'once');

        self::assertSame(['page:Home Haven'], $stores->sourceKeysForOrder('ord_a'));
        self::assertSame([], $stores->sourceKeysForOrder('ord_b'), 'order source ids and UTM values are not stores');
        self::assertSame(['page_id:10009'], $stores->sourceKeysForOrder('ord_c'));
        self::assertSame('Home Haven', $stores->storeNameForOrder('ord_a'), 'the page-id link carried to the name');
        self::assertSame('Other', $stores->storeNameForOrder('ord_c'), 'an unnamed page keeps its link');
        self::assertSame(['page_id:10009'], $stores->find('sto_2')->sourceKeys, 'the order-source link is dropped');
    }

    #[Test]
    public function an_order_placed_before_the_start_is_history_and_fires_nothing(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->sync->start(self::START);
        // Placed long ago, updated just now: inside the window, before the start.
        $this->shop->put(FakePancakeClient::syntheticOrder(77, '09000000901', '2026-11-01T00:00:00', [
            'updated_at' => self::utc(self::NOW - 600_000),
            'status' => 2,
        ]));

        $report = $this->sync->run(self::NOW);

        self::assertSame(1, $report->importedAsHistory);
        $order = $this->app->orders->find('ord_pk_77');
        self::assertSame(LifecycleState::COURIER_HANDOVER, $order->lifecycleState, 'stored where Pancake says it is');
        self::assertSame([], $this->app->messages->outboxForOrder('ord_pk_77'), 'not even to the staff phone');
    }

    #[Test]
    public function a_new_order_first_seen_after_dispatch_or_cancellation_gets_no_awareness_text(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->sync->start(self::START);
        $this->shop->put(FakePancakeClient::syntheticOrder(3, '09000000901', self::utc(self::NOW - 600_000), ['status' => 2]));
        $this->shop->put(FakePancakeClient::syntheticOrder(4, '09000000901', self::utc(self::NOW - 600_000), ['status' => 6]));

        $this->sync->run(self::NOW);

        self::assertSame([], $this->app->messages->outboxForOrder('ord_pk_3'));
        self::assertSame([], $this->app->messages->outboxForOrder('ord_pk_4'));
    }

    #[Test]
    public function a_status_change_becomes_a_pancake_transition_once(): void
    {
        $this->boot($this->readsOpen());
        $this->sync->start(self::START);
        $this->shop->put(FakePancakeClient::syntheticOrder(10, '09000000101', self::utc(self::NOW - 1_200_000)));
        $this->sync->run(self::NOW - 600_000);

        $this->shop->put(FakePancakeClient::syntheticOrder(10, '09000000101', self::utc(self::NOW - 1_200_000), [
            'status' => 2,
            'updated_at' => self::utc(self::NOW - 60_000),
            'partner' => ['extend_code' => 'JT0001'],
        ]));
        $report = $this->sync->run(self::NOW);
        $again = $this->sync->run(self::NOW + 1000);

        self::assertSame(1, $report->statusChanges);
        $order = $this->app->orders->find('ord_pk_10');
        self::assertSame(LifecycleState::COURIER_HANDOVER, $order->lifecycleState);
        self::assertSame('JT0001', $order->waybillNo, 'Pancake wins on order data');
        self::assertSame(0, $again->fetched, 'an unchanged order is not read again');
        $types = array_column(array_map(static fn ($e) => (array) $e, $this->app->orders->events('ord_pk_10')), 'type');
        self::assertContains('PANCAKE_UPDATED', $types);
    }

    #[Test]
    public function an_undecided_status_leaves_the_order_where_it_was_and_is_recorded(): void
    {
        $this->boot($this->readsOpen());
        $this->sync->start(self::START);
        $this->shop->put(FakePancakeClient::syntheticOrder(11, '09000000101', self::utc(self::NOW - 1_200_000)));
        $this->sync->run(self::NOW - 600_000);

        $this->shop->put(FakePancakeClient::syntheticOrder(11, '09000000101', self::utc(self::NOW - 1_200_000), [
            'status' => 15, // Partial return: still undecided
            'updated_at' => self::utc(self::NOW - 60_000),
        ]));
        $this->sync->run(self::NOW);

        self::assertSame(LifecycleState::ORDER_CREATED, $this->app->orders->find('ord_pk_11')->lifecycleState);
        $types = array_column(array_map(static fn ($e) => (array) $e, $this->app->orders->events('ord_pk_11')), 'type');
        self::assertContains('REJECTED_UNKNOWN', $types);
    }

    #[Test]
    public function a_failed_read_leaves_the_cursor_so_nothing_is_skipped(): void
    {
        $this->boot($this->readsOpen());
        $this->sync->start(self::START);
        $this->shop->failWith = new PancakeApiException('Pancake answered HTTP 429 (error_code 106)', 429, 106);

        $report = $this->sync->run(self::NOW);

        self::assertFalse($report->completed());
        self::assertStringContainsString('will retry next run', (string) $report->stoppedBecause);
        self::assertSame((string) intdiv(self::START, 1000), (new PancakeStateStore($this->app->db))->get(PancakeStateStore::CURSOR));
    }

    #[Test]
    public function a_refused_order_is_reported_and_does_not_stop_the_others(): void
    {
        $this->boot($this->readsOpen());
        $this->sync->start(self::START);
        $this->shop->put(FakePancakeClient::syntheticOrder(20, '09000000101', self::utc(self::NOW - 600_000), ['order_currency' => 'USD']));
        $this->shop->put(FakePancakeClient::syntheticOrder(21, '09000000102', self::utc(self::NOW - 600_000)));

        $report = $this->sync->run(self::NOW);

        self::assertArrayHasKey('20', $report->refused);
        self::assertNull($this->app->orders->find('ord_pk_20'));
        self::assertNotNull($this->app->orders->find('ord_pk_21'));
        self::assertTrue($report->completed());
    }

    #[Test]
    public function starting_twice_keeps_the_first_start(): void
    {
        $this->boot($this->readsOpen());

        $first = $this->sync->start(self::START);
        $second = $this->sync->start(self::NOW);

        self::assertFalse($first['alreadyStarted']);
        self::assertTrue($second['alreadyStarted']);
        self::assertSame(self::START, $second['cutoffMillis']);
    }

    /** Moves a synthetic Pancake order to a new status and runs the sync, as cron would. */
    private function moveTo(int $id, string $phone, string $insertedAt, int $status, int $atMillis, array $extra = []): void
    {
        $this->shop->put(FakePancakeClient::syntheticOrder($id, $phone, $insertedAt, [
            'status' => $status,
            'updated_at' => self::utc($atMillis - 1000),
        ] + $extra));
        $this->sync->run($atMillis);
    }

    /** @return array<string,string> category => status, for the order's outbox */
    private function outboxByCategory(string $orderId): array
    {
        $byCategory = [];
        foreach ($this->app->messages->outboxForOrder($orderId) as $row) {
            $byCategory[preg_replace('/^msg_(.+)_' . preg_quote($orderId, '/') . '$/', '$1', $row['message_id'])] = $row['status'];
        }
        ksort($byCategory);

        return $byCategory;
    }

    #[Test]
    public function open_orders_are_read_again_even_when_the_list_does_not_say_they_changed(): void
    {
        $this->boot($this->readsOpen());
        $this->sync->start(self::START);
        $placed = self::utc(self::NOW - 60_000);
        // A Messenger order: the delivery details are filled in after it is placed,
        // and Pancake's list keeps the same updated_at (the case seen on 2026-12-15).
        $this->shop->put(FakePancakeClient::syntheticOrder(7, '09000000101', $placed, [
            'shipping_address' => ['full_name' => 'First Name', 'phone_number' => '09000000101'],
        ]));
        $this->sync->run(self::NOW);
        $order = $this->app->orders->find('ord_pk_7');
        self::assertSame('', $order->addressLine);

        $this->shop->put(FakePancakeClient::syntheticOrder(7, '09000000101', $placed, [
            'shipping_address' => ['full_name' => 'Corrected Name', 'phone_number' => '09000000101', 'address' => '5 Real Street',
                'commnue_name' => 'Real Barangay', 'district_name' => 'Real City', 'province_name' => 'Cavite'],
        ]));
        $report = $this->sync->run(self::NOW + 600_000);
        self::assertSame(1, $report->rechecked, implode(" | ", $report->lines()));
        $order = $this->app->orders->find('ord_pk_7');
        self::assertSame('5 Real Street', $order->addressLine, implode(' | ', $report->lines()));
        self::assertSame('Cavite', $order->province);
        self::assertSame('Corrected Name', $this->app->customers->find($order->customerId)->name, 'Pancake wins on the name too');

        // Cancelled in Pancake, still without a new updated_at in the list.
        $case = new \Rts\Domain\Intervention\RtsIntervention('int_t7', 'ord_pk_7', $order->customerId,
            \Rts\Domain\Intervention\InterventionType::COMPLETE_ADDRESS, ['INCOMPLETE_ADDRESS'], \Rts\Domain\Order\RiskLevel::HIGH, 50.0,
            \Rts\Domain\Order\LifecycleState::ORDER_CREATED, self::NOW, idempotencyKey: 'test:int_t7');
        $this->app->interventions->save($case);
        $this->shop->orders['7']['status'] = 6;
        $this->sync->run(self::NOW + 1_200_000);
        self::assertSame(\Rts\Domain\Order\LifecycleState::ORDER_CANCELLED, $this->app->orders->find('ord_pk_7')->lifecycleState);
        self::assertSame([], array_filter($this->app->interventions->forOrder('ord_pk_7'), static fn ($c): bool => $c->isOpen()), 'its cases are closed');

        // Ended: no longer read again.
        $calls = $this->shop->calls;
        self::assertSame(0, $this->sync->run(self::NOW + 1_800_000)->rechecked);
        self::assertSame($calls + 1, $this->shop->calls, 'only the list was read');

        // By hand, one order: read again even though it has ended.
        self::assertSame('not a Pancake order id', $this->sync->recheckOne('7/../x', self::NOW)->stoppedBecause);
        $one = $this->sync->recheckOne('7', self::NOW + 1_900_000);
        self::assertNull($one->stoppedBecause);
        self::assertSame(1, $one->fetched);
    }

    #[Test]
    public function a_new_order_through_every_status_gets_two_texts_and_then_j_and_t_takes_over(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->sync->start(self::START);
        $inserted = self::utc(self::NOW - 600_000);
        $this->moveTo(3001, '09000000901', $inserted, 0, self::NOW);

        $this->moveTo(3001, '09000000901', $inserted, 1, self::NOW + 60_000);        // Confirmed
        $this->moveTo(3001, '09000000901', $inserted, 12, self::NOW + 120_000);      // Wait for printing: same text, not again
        $this->moveTo(3001, '09000000901', $inserted, 8, self::NOW + 180_000);       // Packaging
        $this->moveTo(3001, '09000000901', $inserted, 9, self::NOW + 240_000);       // Waiting for pickup: still packed
        $this->moveTo(3001, '09000000901', $inserted, 2, self::NOW + 300_000, ['partner' => ['extend_code' => 'JT900001']]);
        $this->moveTo(3001, '09000000901', $inserted, 3, self::NOW + 360_000);       // Received

        // New -> received, Shipped -> shipped. Only these two are on (owner,
        // 2026-12-15); Confirmed, printing, packed and Received send nothing.
        self::assertSame([
            'COURIER_RECEIVED' => 'SENT',
            'ORDER_CONFIRMATION' => 'SENT',
        ], $this->outboxByCategory('ord_pk_3001'));

        $bodies = array_column($this->app->messages->outboxForOrder('ord_pk_3001'), 'body', 'message_id');
        self::assertStringContainsString('JT900001', $bodies['msg_COURIER_RECEIVED_ord_pk_3001']);
        // "Sample Province" is on no list, so the English wording (owner, 2026-12-15).
        self::assertStringContainsString('J&T will text you the next update', $bodies['msg_COURIER_RECEIVED_ord_pk_3001']);
        self::assertStringContainsString('order 3001', $bodies['msg_ORDER_CONFIRMATION_ord_pk_3001'], 'the customer sees the Pancake number');
        self::assertCount(2, $this->transport->sentMessages(), 'two texts, no repeats');
        self::assertSame(LifecycleState::DELIVERED, $this->app->orders->find('ord_pk_3001')->lifecycleState, 'the status still follows Pancake');
    }

    #[Test]
    public function new_then_shipped_then_delivered_sends_the_first_text_and_the_shipped_text_only(): void
    {
        // The owner's own path in Pancake (2026-12-15): New, then Shipped, then Delivered.
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->sync->start(self::START);
        $inserted = self::utc(self::NOW - 600_000);
        $this->moveTo(3011, '09000000901', $inserted, 0, self::NOW);
        $this->moveTo(3011, '09000000901', $inserted, 2, self::NOW + 60_000, ['partner' => ['extend_code' => 'JT900011']]);
        $this->moveTo(3011, '09000000901', $inserted, 3, self::NOW + 120_000);

        self::assertSame([
            'COURIER_RECEIVED' => 'SENT',
            'ORDER_CONFIRMATION' => 'SENT',
        ], $this->outboxByCategory('ord_pk_3011'), 'skipping Packed in Pancake skips the packed text; Delivered sends nothing');
        self::assertSame(LifecycleState::DELIVERED, $this->app->orders->find('ord_pk_3011')->lifecycleState);
    }

    #[Test]
    public function status_texts_to_a_customer_are_held_by_the_recipient_scope(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->packedOn();
        $this->sync->start(self::START);
        $inserted = self::utc(self::NOW - 600_000);
        $this->moveTo(3002, '09000000101', $inserted, 0, self::NOW);
        $this->moveTo(3002, '09000000101', $inserted, 9, self::NOW + 60_000);

        self::assertSame(['ORDER_CONFIRMATION' => 'QUEUED', 'ORDER_PACKED' => 'QUEUED'], $this->outboxByCategory('ord_pk_3002'));
        self::assertCount(0, $this->transport->sentMessages());
    }

    #[Test]
    public function an_order_imported_as_history_is_never_sent_status_texts(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->sync->start(self::START);
        // Placed before the start, so imported as history - the customer was never introduced.
        $this->moveTo(3003, '09000000901', '2026-11-01T00:00:00', 1, self::NOW);
        $this->moveTo(3003, '09000000901', '2026-11-01T00:00:00', 2, self::NOW + 60_000, ['partner' => ['extend_code' => 'JT900002']]);
        $this->moveTo(3003, '09000000901', '2026-11-01T00:00:00', 3, self::NOW + 120_000);

        self::assertSame(LifecycleState::DELIVERED, $this->app->orders->find('ord_pk_3003')->lifecycleState, 'the status still follows Pancake');
        self::assertSame([], $this->outboxByCategory('ord_pk_3003'));
    }

    #[Test]
    public function a_shipped_order_without_a_tracking_number_gets_no_shipped_text(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->sync->start(self::START);
        $inserted = self::utc(self::NOW - 600_000);
        $this->moveTo(3004, '09000000901', $inserted, 0, self::NOW);
        $this->moveTo(3004, '09000000901', $inserted, 2, self::NOW + 60_000, ['partner' => null]);

        self::assertArrayNotHasKey('COURIER_RECEIVED', $this->outboxByCategory('ord_pk_3004'));
        self::assertSame(LifecycleState::COURIER_HANDOVER, $this->app->orders->find('ord_pk_3004')->lifecycleState);
    }

    // ---- cancellation (D7, owner 2026-12-14) ----

    #[Test]
    public function a_cancelled_order_gets_one_closing_text_and_nothing_after_it(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->packedOn();
        $this->cancelledOn();
        $this->sync->start(self::START);
        $inserted = self::utc(self::NOW - 600_000);
        $this->moveTo(3101, '09000000901', $inserted, 0, self::NOW);
        $this->moveTo(3101, '09000000901', $inserted, 9, self::NOW + 60_000);     // Pending shipment
        $this->moveTo(3101, '09000000901', $inserted, 6, self::NOW + 120_000);    // Canceled

        self::assertSame(LifecycleState::ORDER_CANCELLED, $this->app->orders->find('ord_pk_3101')->lifecycleState);
        $bodies = array_column($this->app->messages->outboxForOrder('ord_pk_3101'), 'body', 'message_id');
        $closing = $bodies['msg_ORDER_CANCELLED_ord_pk_3101'];
        self::assertStringContainsString('kinansela na po ang inyong order 3101', $closing);
        self::assertStringContainsString('umorder muli, mag-reply lang po', $closing);
        self::assertFalse(\Rts\Domain\Template\TemplateRenderer::containsLink($closing, true), 'no link in any text');

        // Un-cancelled and shipped in Pancake afterwards: recorded, not texted.
        $this->moveTo(3101, '09000000901', $inserted, 2, self::NOW + 180_000, ['partner' => ['extend_code' => 'JT900101']]);

        self::assertSame(LifecycleState::ORDER_CANCELLED, $this->app->orders->find('ord_pk_3101')->lifecycleState);
        self::assertSame([
            'ORDER_CANCELLED' => 'SENT',
            'ORDER_CONFIRMATION' => 'SENT',
            'ORDER_PACKED' => 'SENT',
        ], $this->outboxByCategory('ord_pk_3101'));
        $types = array_column(array_map(static fn ($e) => (array) $e, $this->app->orders->events('ord_pk_3101')), 'type');
        self::assertContains('REJECTED_REGRESSION', $types);
        self::assertCount(3, $this->transport->sentMessages());
    }

    #[Test]
    public function cancelling_stops_the_texts_still_waiting_to_go(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->cancelledOn();
        $this->sync->start(self::START);
        $inserted = self::utc(self::NOW - 600_000);
        // A customer number: held QUEUED by the recipient scope.
        $this->moveTo(3102, '09000000101', $inserted, 0, self::NOW);
        $this->moveTo(3102, '09000000101', $inserted, 6, self::NOW + 60_000);

        self::assertSame([
            'ORDER_CANCELLED' => 'QUEUED',          // the closing text, itself held by the scope
            'ORDER_CONFIRMATION' => 'CANCELLED',    // the waiting one is stopped
        ], $this->outboxByCategory('ord_pk_3102'));
        self::assertCount(0, $this->transport->sentMessages());
    }

    #[Test]
    public function an_order_first_seen_cancelled_is_never_texted(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->cancelledOn();
        $this->sync->start(self::START);
        $this->moveTo(3103, '09000000901', self::utc(self::NOW - 600_000), 6, self::NOW);

        self::assertSame([], $this->outboxByCategory('ord_pk_3103'));
    }

    #[Test]
    public function a_customer_who_said_they_did_not_order_gets_no_invitation_back(): void
    {
        $this->boot($this->readsOpen(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_ALLOWLIST' => self::STAFF]));
        $this->cancelledOn();
        $this->sync->start(self::START);
        $inserted = self::utc(self::NOW - 600_000);
        $this->moveTo(3105, '09000000901', $inserted, 0, self::NOW);
        $this->app->inbound->process(
            new \Rts\Domain\Messaging\InboundMessage('dmsg_3105', self::STAFF, 'wala akong order', self::NOW + 30_000),
            self::NOW + 30_000,
        );
        $this->moveTo(3105, '09000000901', $inserted, 6, self::NOW + 60_000);

        self::assertSame(LifecycleState::ORDER_CANCELLED, $this->app->orders->find('ord_pk_3105')->lifecycleState);
        self::assertArrayNotHasKey('ORDER_CANCELLED', $this->outboxByCategory('ord_pk_3105'));
    }

    #[Test]
    public function install_turns_off_the_confirmed_and_delivered_texts_it_had_turned_on(): void
    {
        $this->boot($this->readsOpen());
        foreach ([\Rts\Domain\Automation\DefaultAutomations::STATUS_ON_CONFIRMED, \Rts\Domain\Automation\DefaultAutomations::STATUS_ON_DELIVERED] as $id) {
            $a = $this->app->automations->find($id);
            self::assertFalse($a->enabled, 'off by default');
            // As the previous release installed it: on, untouched by anyone.
            $this->app->automations->save(new \Rts\Domain\Automation\Automation(
                $a->automationId, $a->name, $a->description, true, $a->trigger, $a->conditions, $a->actions,
                $a->delay, $a->priority, $a->maxRetries, $a->retryBackoff, $a->rateLimit,
                $a->idempotencyKeyTemplate, 1, $a->createdAtMillis, $a->updatedAtMillis, 'system',
            ));
        }
        $edited = $this->app->automations->find(\Rts\Domain\Automation\DefaultAutomations::STATUS_ON_DELIVERED);
        $this->app->automations->save(new \Rts\Domain\Automation\Automation(
            $edited->automationId, $edited->name, $edited->description, true, $edited->trigger, $edited->conditions,
            $edited->actions, $edited->delay, $edited->priority, $edited->maxRetries, $edited->retryBackoff,
            $edited->rateLimit, $edited->idempotencyKeyTemplate, 2, $edited->createdAtMillis, 1, 'admin@shop',
        ));

        (new TestOrders($this->app))->installDefaults(self::NOW);

        self::assertFalse($this->app->automations->find(\Rts\Domain\Automation\DefaultAutomations::STATUS_ON_CONFIRMED)->enabled);
        self::assertTrue($this->app->automations->find(\Rts\Domain\Automation\DefaultAutomations::STATUS_ON_DELIVERED)->enabled, 'an administrator turned it on: left alone');
    }
}
