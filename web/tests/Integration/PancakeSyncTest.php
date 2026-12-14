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
            'status' => 6,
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
}
