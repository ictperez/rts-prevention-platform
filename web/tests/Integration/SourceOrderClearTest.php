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
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Staff\StaffUser;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Persistence\PancakeStateStore;
use Rts\Infrastructure\Sms\FakeSmsTransport;
use Rts\Tests\Support\FakePancakeClient;

/**
 * Clearing the stored orders of a checkout name that is no longer used.
 *
 * Platform data only: Pancake is never written to, the audit tables are never
 * touched, an order with real customer contact stays, an opted-out customer
 * stays, and a cleared order is not brought back by the next sync.
 */
final class SourceOrderClearTest extends TestCase
{
    private const START = 1_797_210_000_000;
    private const NOW = self::START + 3_600_000;
    private const OLD = 'Healwell Checkout v3';

    private App $app;
    private Database $db;
    private FakePancakeClient $shop;
    private PancakeSync $sync;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        $this->app = new App($this->db, Gates::fromEnvironment(['PANCAKE_ALLOW_READS' => 'true']), new FakeSmsTransport(self::NOW), null, Clock::fixedAt(self::NOW));
        (new TestOrders($this->app))->installDefaults(self::START);
        $this->shop = new FakePancakeClient();
        $this->sync = new PancakeSync($this->app, $this->shop, new PancakeStateStore($this->db));
        $this->sync->start(self::START);

        $at = gmdate('Y-m-d\TH:i:s', intdiv(self::NOW - 600_000, 1000));
        $this->shop->put(FakePancakeClient::syntheticOrder(5001, '09000000101', $at, ['account_name' => self::OLD]));
        $this->shop->put(FakePancakeClient::syntheticOrder(5002, '09000000102', $at, ['account_name' => self::OLD]));
        $this->shop->put(FakePancakeClient::syntheticOrder(5003, '09000000103', $at, ['account_name' => self::OLD]));
        $this->shop->put(FakePancakeClient::syntheticOrder(5004, '09000000104', $at, ['account_name' => 'Healwell PH']));
        $this->sync->run(self::NOW);
    }

    private function rows(string $sql, array $args = []): int
    {
        $stmt = $this->db->pdo->prepare($sql);
        $stmt->execute($args);

        return (int) $stmt->fetchColumn();
    }

    private function customerOf(string $orderId): string
    {
        return (string) $this->app->orders->find($orderId)?->customerId;
    }

    #[Test]
    public function names_match_ignoring_case_and_spaces(): void
    {
        $keys = $this->app->sourcePurge->keysForNames(['  healwell CHECKOUT v3 ', 'Gentle Nights']);

        self::assertSame(['page:' . self::OLD], $keys['healwell CHECKOUT v3']);
        self::assertSame([], $keys['Gentle Nights']);
    }

    #[Test]
    public function the_preview_changes_nothing(): void
    {
        $before = $this->rows('SELECT COUNT(*) FROM orders');

        $preview = $this->app->sourcePurge->preview(['page:' . self::OLD]);

        self::assertSame(3, $preview['orders']);
        self::assertCount(3, $preview['clear']);
        self::assertSame(3, $preview['stillMoving'], 'new orders, not delivered yet');
        self::assertSame($before, $this->rows('SELECT COUNT(*) FROM orders'));
    }

    #[Test]
    public function only_the_named_source_is_cleared_and_customer_contact_and_audit_stay(): void
    {
        // 5002: the customer texted about it - it stays.
        $this->db->pdo->prepare('INSERT INTO inbound_messages (device_message_id, from_e164, body, customer_id, order_id, received_at)
            VALUES (?, ?, ?, ?, ?, ?)')->execute(['dm-1', '+639000000102', 'ok', $this->customerOf('ord_pk_5002'), 'ord_pk_5002', self::NOW]);
        // 5003: the customer opted out - the order goes, the suppression stays.
        $optedOut = $this->customerOf('ord_pk_5003');
        $this->db->pdo->prepare('UPDATE customers SET suppressed = 1 WHERE customer_id = ?')->execute([$optedOut]);
        // Audit rows on a cleared order.
        $this->db->pdo->prepare("INSERT INTO order_change_audit (audit_id, order_id, request_id, field, before_value, after_value, actor_type, actor_id, applied_at, result)
            VALUES ('a1', 'ord_pk_5001', 'r1', 'ADDRESS_LINE', 'x', 'y', 'STAFF', 's1', 1, 'APPLIED')")->execute();
        $this->db->pdo->exec("INSERT INTO staff_audit (at, staff_id, staff_email, action, resource_type, resource_id) VALUES (1, 's1', 'a@example.invalid', 'X', 'order', 'ord_pk_5001')");
        self::assertGreaterThan(0, $this->rows('SELECT COUNT(*) FROM sms_outbox WHERE order_id = ?', ['ord_pk_5001']), 'an unsent awareness text exists');
        $removedCustomer = $this->customerOf('ord_pk_5001');

        $result = $this->app->sourcePurge->purge(['page:' . self::OLD], 'test', self::NOW);

        self::assertSame(2, $result['cleared']);
        self::assertSame(1, $result['kept']);
        self::assertNull($this->app->orders->find('ord_pk_5001'));
        self::assertNull($this->app->orders->find('ord_pk_5003'));
        self::assertNotNull($this->app->orders->find('ord_pk_5002'), 'customer contact keeps the order');
        self::assertNotNull($this->app->orders->find('ord_pk_5004'), 'another name is untouched');
        foreach (['sms_outbox', 'order_events', 'rts_risk_scores', 'automation_runs', 'order_source_keys', 'pancake_orders'] as $table) {
            self::assertSame(0, $this->rows("SELECT COUNT(*) FROM $table WHERE order_id = ?", ['ord_pk_5001']), $table);
        }
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM order_change_audit'), 'audit is never removed');
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM staff_audit'), 'audit is never removed');
        self::assertNull($this->app->customers->find($removedCustomer), 'a customer with nothing left goes');
        self::assertNotNull($this->app->customers->find($optedOut), 'an opt-out is always kept');
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM pancake_cleared_orders'));
    }

    #[Test]
    public function a_cleared_order_is_not_brought_back_by_the_next_sync(): void
    {
        $this->app->sourcePurge->purge(['page:' . self::OLD], 'test', self::NOW);
        $later = self::NOW + 900_000;
        $at = gmdate('Y-m-d\TH:i:s', intdiv($later - 60_000, 1000));
        $this->shop->put(FakePancakeClient::syntheticOrder(5001, '09000000101', $at, ['account_name' => self::OLD, 'status' => 2]));
        $calls = $this->shop->calls;

        $report = $this->sync->run($later);

        self::assertTrue($report->completed(), implode("\n", $report->lines()));
        self::assertGreaterThanOrEqual(1, $report->cleared);
        self::assertSame([], $report->refused);
        self::assertNull($this->app->orders->find('ord_pk_5001'));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM order_source_keys WHERE source_key = ?', ['page:' . self::OLD]), 'the old name is not recorded again');
        self::assertSame(0, $report->fetched, 'no cleared order was fetched');
        self::assertSame(1 + $report->rechecked, $this->shop->calls - $calls, 'the list, and the open orders re-read in turn');
    }

    #[Test]
    public function a_store_link_on_a_name_with_no_orders_left_is_removed(): void
    {
        $this->db->pdo->exec("INSERT INTO stores (store_id, name, created_at, updated_at, updated_by) VALUES ('st1', 'HEALWELL', 1, 1, 't')");
        $this->app->stores->assignKey('page:' . self::OLD, 'st1');
        $this->app->stores->assignKey('page:Healwell PH', 'st1');

        $result = $this->app->sourcePurge->purge(['page:' . self::OLD], 'test', self::NOW);

        self::assertSame(1, $result['linksRemoved']);
        self::assertSame(['page:Healwell PH'], $this->app->stores->find('st1')?->sourceKeys);
    }

    #[Test]
    public function only_an_admin_can_clear_and_it_is_logged(): void
    {
        $key = 'page:' . self::OLD;
        $agent = new StaffUser('stf_1', 'agent@example.invalid', '', StaffRole::SUPERVISOR, true, self::START);
        $admin = new StaffUser('stf_2', 'admin@example.invalid', '', StaffRole::ADMIN, true, self::START);

        self::assertFalse($this->app->staffActions->clearSourceOrders($agent, $key, self::NOW)->ok);
        self::assertNotNull($this->app->orders->find('ord_pk_5001'));

        $result = $this->app->staffActions->clearSourceOrders($admin, $key, self::NOW);

        self::assertTrue($result->ok, $result->message);
        self::assertStringContainsString('Nothing was changed in Pancake', $result->message);
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM staff_audit WHERE action = 'CLEAR_SOURCE_ORDERS'"));
        self::assertFalse($this->app->staffActions->clearSourceOrders($admin, $key, self::NOW)->ok, 'nothing left to clear');
    }
}
