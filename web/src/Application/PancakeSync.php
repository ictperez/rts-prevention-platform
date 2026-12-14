<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\OrderEvent;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Order\Transition;
use Rts\Domain\Order\TransitionSource;
use Rts\Domain\Pancake\PancakeOrder;
use Rts\Domain\Pancake\PancakeOrderMapper;
use Rts\Domain\Pancake\PancakeStatusMap;
use Rts\Infrastructure\Pancake\PancakeApiException;
use Rts\Infrastructure\Pancake\PancakeClient;
use Rts\Infrastructure\Persistence\PancakeStateStore;

/**
 * Reads changed orders from Pancake POS into the platform (slice 10).
 *
 * **Read-only.** Nothing here can write to Pancake: the client has no write
 * method. What it does to the platform's own data:
 *
 * - An order **created after the sync was started**, still before dispatch, is
 *   recorded through the real intake path. ORDER_CREATED fires the automation
 *   engine, so the awareness SMS is rendered and handed to the send pipeline,
 *   where the gates decide. With SMS_RECIPIENT_SCOPE at its default, a customer
 *   is never reached.
 * - Any other order is **imported as history**: stored in the state Pancake
 *   reports, with no automation fired. Switching the sync on must not send a
 *   text about every order the shop has ever taken.
 * - A known order is refreshed from Pancake, which wins on conflict (§4.3), and
 *   a status change becomes a lifecycle transition with source PANCAKE.
 *
 * The cursor only moves after a complete pass, so a failure part-way through
 * is read again next time rather than skipped.
 */
final class PancakeSync
{
    /** Re-read a little before the cursor: clocks differ and lists lag. */
    private const OVERLAP_SECONDS = 300;
    private const PAGE_SIZE = 50;
    /** Bounds one run, so a cron job on shared hosting cannot run away. */
    private const MAX_PAGES = 20;

    public function __construct(
        private readonly App $app,
        private readonly PancakeClient $client,
        private readonly PancakeStateStore $state,
    ) {
    }

    public function isStarted(): bool
    {
        return $this->state->get(PancakeStateStore::AWARENESS_CUTOFF) !== null;
    }

    /**
     * Marks the moment from which new orders get the awareness SMS. Idempotent:
     * a second call reports the existing start and changes nothing.
     *
     * @return array{cutoffMillis:int,alreadyStarted:bool}
     */
    public function start(int $nowMillis): array
    {
        $existing = $this->state->get(PancakeStateStore::AWARENESS_CUTOFF);
        if ($existing !== null) {
            return ['cutoffMillis' => (int) $existing, 'alreadyStarted' => true];
        }

        $this->state->set(PancakeStateStore::AWARENESS_CUTOFF, (string) $nowMillis, $nowMillis);
        $this->state->set(PancakeStateStore::CURSOR, (string) intdiv($nowMillis, 1000), $nowMillis);

        return ['cutoffMillis' => $nowMillis, 'alreadyStarted' => false];
    }

    public function run(int $nowMillis): PancakeSyncReport
    {
        $report = new PancakeSyncReport();

        if (!$this->app->gates->pancakeAllowReads) {
            $report->stoppedBecause = 'PANCAKE_ALLOW_READS is closed - nothing was read';
            $report->idle = true;

            return $report;
        }
        $cutoff = $this->state->get(PancakeStateStore::AWARENESS_CUTOFF);
        $cursor = $this->state->get(PancakeStateStore::CURSOR);
        if ($cutoff === null || $cursor === null) {
            $report->stoppedBecause = 'the sync has not been started - run pancake:start first';
            $report->idle = true;

            return $report;
        }

        $end = intdiv($nowMillis, 1000);
        $start = max(0, (int) $cursor - self::OVERLAP_SECONDS);

        try {
            $page = 1;
            do {
                $result = $this->client->ordersUpdatedBetween($start, $end, $page, self::PAGE_SIZE);
                foreach ($result['orders'] as $summary) {
                    $report->listed++;
                    $this->handle($summary, (int) $cutoff, $start, $nowMillis, $report);
                }
                $page++;
            } while ($page <= $result['totalPages'] && $page <= self::MAX_PAGES);

            if ($result['totalPages'] > self::MAX_PAGES) {
                // Not finished: leave the cursor so the rest is read next run.
                $report->stoppedBecause = sprintf(
                    'more than %d pages changed; the rest will be read on the next run',
                    self::MAX_PAGES,
                );

                return $report;
            }
        } catch (PancakeApiException $e) {
            $report->stoppedBecause = $e->getMessage() . ($e->isRetryable() ? ' - will retry next run' : '');

            return $report;
        }

        $this->state->set(PancakeStateStore::CURSOR, (string) $end, $nowMillis);
        $report->cursorAdvancedTo = $end;

        return $report;
    }

    /** @param array<string,mixed> $summary one item of the list response */
    /**
     * Records the account/page name of orders synced before it was kept.
     *
     * An order with no source is re-read (GET only); an order known only by
     * its page id is named from the shop's order-source list, without reading
     * the order again. When a page id gains a name, a store link on the id
     * moves to the name. Nothing else about the order is touched. Bounded per
     * run and paced well under Pancake's documented read limit.
     *
     * @return array{checked:int,named:int,unnamed:int,none:int,failed:int,remaining:int}
     */
    public function backfillSourceKeys(int $limit = 200, int $pauseMicros = 150_000): array
    {
        $this->app->stores->normalizeLegacyKeys();
        $this->pageNames = null;   // read the page list fresh for this run
        $rows = $this->app->db->pdo->query(
            "SELECT o.order_id, o.pancake_order_id,
                    (SELECT k.source_key FROM order_source_keys k WHERE k.order_id = o.order_id LIMIT 1) AS source_key
             FROM orders o
             WHERE o.pancake_order_id IS NOT NULL AND o.pancake_order_id <> ''
               AND NOT EXISTS (SELECT 1 FROM order_source_keys k WHERE k.order_id = o.order_id AND k.source_key LIKE 'page:%')
             ORDER BY o.created_at DESC",
        )->fetchAll(\PDO::FETCH_ASSOC);

        $result = ['checked' => 0, 'named' => 0, 'unnamed' => 0, 'none' => 0, 'failed' => 0, 'remaining' => 0];
        foreach ($rows as $i => $row) {
            if ($i >= $limit) {
                $result['remaining'] = count($rows) - $limit;
                break;
            }
            $result['checked']++;
            $orderId = (string) $row['order_id'];
            $known = is_string($row['source_key']) ? $row['source_key'] : null;

            if ($known !== null && str_starts_with($known, PancakeOrderMapper::PAGE_ID_KEY)) {
                // Named from the list, or still unnamed: reading the order again would not help.
                $name = $this->pageNames()[substr($known, strlen(PancakeOrderMapper::PAGE_ID_KEY))] ?? null;
                if ($name !== null) {
                    $this->app->stores->setOrderSource($orderId, PancakeOrderMapper::PAGE_KEY . $name);
                    $result['named']++;
                } else {
                    $result['unnamed']++;
                }
                continue;
            }

            try {
                $raw = $this->client->order((string) $row['pancake_order_id']);
            } catch (\Rts\Infrastructure\Pancake\PancakeApiException) {
                $result['failed']++;
                continue;
            }
            $key = $this->sourceKeyFor($raw);
            if ($key === null) {
                $result['none']++;
            } else {
                $this->app->stores->setOrderSource($orderId, $key);
                $result[str_starts_with($key, PancakeOrderMapper::PAGE_KEY) ? 'named' : 'unnamed']++;
            }
            if ($pauseMicros > 0) {
                usleep($pauseMicros);
            }
        }

        return $result;
    }

    /** @var array<string,string>|null page id => page name, read once per run */
    private ?array $pageNames = null;

    /** @return array<string,string> */
    private function pageNames(): array
    {
        if ($this->pageNames === null) {
            try {
                $this->pageNames = PancakeOrderMapper::pageNames($this->client->orderSources());
            } catch (\Rts\Infrastructure\Pancake\PancakeApiException) {
                // Not fatal: the page is kept by id and named on a later run.
                $this->pageNames = [];
            }
        }

        return $this->pageNames;
    }

    /** @param array<string,mixed> $raw */
    private function sourceKeyFor(array $raw): ?string
    {
        return PancakeOrderMapper::sourceKey($raw, PancakeOrderMapper::needsPageNames($raw) ? $this->pageNames() : []);
    }

    private function handle(array $summary, int $cutoffMillis, int $windowStart, int $nowMillis, PancakeSyncReport $report): void
    {
        $id = $summary['id'] ?? null;
        if (!is_int($id) && !is_string($id)) {
            $report->refuse('?', ['list item without an id']);

            return;
        }
        $id = (string) $id;

        // Staff cleared this order from the platform: leave it out, unread.
        if ($this->state->isCleared($id)) {
            $report->cleared++;

            return;
        }

        // A list item already seen at this exact update needs no second read.
        $seen = $this->state->seen($id);
        $listedUpdate = self::millis($summary['updated_at'] ?? null);
        if ($seen !== null && $listedUpdate !== null && $listedUpdate <= $seen['lastUpdatedAt']) {
            $report->unchanged++;

            return;
        }

        $raw = $this->client->order($id);
        $report->fetched++;

        $mapped = PancakeOrderMapper::map($raw);
        if (is_array($mapped)) {
            $report->refuse($id, $mapped);

            return;
        }

        // Where the order came from, before anything can text the customer:
        // the store name leads the text.
        $source = $this->sourceKeyFor($raw);
        if ($source !== null) {
            $this->app->stores->setOrderSource(self::orderIdFor($mapped), $source);
        }

        // Defence in depth: if Pancake ignored the date filter, an old,
        // unchanged order must not be treated as news.
        if ($seen === null && $mapped->updatedAtMillis < ($windowStart * 1000) && $mapped->insertedAtMillis < $cutoffMillis) {
            $report->outsideWindow++;

            return;
        }

        $seen === null
            ? $this->importNew($mapped, $cutoffMillis, $nowMillis, $report)
            : $this->refresh($mapped, $seen['orderId'], $seen['lastStatus'], $nowMillis, $report);

        $this->state->markSeen($id, self::orderIdFor($mapped), $mapped->status, $mapped->updatedAtMillis, $nowMillis);
    }

    private function importNew(PancakeOrder $p, int $cutoffMillis, int $nowMillis, PancakeSyncReport $report): void
    {
        $customer = $this->customerFor($p);
        $order = $this->buildOrder($p, $customer->customerId, LifecycleState::ORDER_CREATED, RiskLevel::NONE, 0.0);
        $target = PancakeStatusMap::toLifecycle($p->status);

        if ($p->insertedAtMillis >= $cutoffMillis && PancakeStatusMap::warrantsAwareness($p->status)) {
            // The real intake path: ORDER_CREATED fires the automation engine.
            $this->app->orderService->recordNewOrder($order, $nowMillis, 'pancake:' . $p->pancakeOrderId . ':created');
            $report->newWithAwareness++;
            if ($target !== LifecycleState::ORDER_CREATED) {
                $this->transition($order, $p, $nowMillis);
            }
        } else {
            // History: stored where Pancake says it is, nothing fired.
            $order->lifecycleState = $target === LifecycleState::UNKNOWN ? LifecycleState::ORDER_CREATED : $target;
            $this->app->orders->save($order);
            $this->event($order, 'IMPORTED', sprintf(
                'imported from Pancake as history (status %d %s); no automation fired',
                $p->status,
                PancakeStatusMap::name($p->status),
            ), $p, $nowMillis);
            $report->importedAsHistory++;
        }

        $this->app->risk->assess($order, $nowMillis);
    }

    private function refresh(PancakeOrder $p, string $orderId, int $lastStatus, int $nowMillis, PancakeSyncReport $report): void
    {
        $existing = $this->app->orders->find($orderId);
        if ($existing === null) {
            $report->refuse($p->pancakeOrderId, ['seen before but the platform order is missing']);

            return;
        }

        $customer = $this->customerFor($p, $existing->customerId);
        $fresh = $this->buildOrder($p, $customer->customerId, $existing->lifecycleState, $existing->riskLevel, $existing->riskScore);

        $changed = self::changedFields($existing, $fresh);
        if ($changed !== []) {
            // Pancake wins (§4.3). The fields are named, the values are not:
            // they are customer data and the event log is not the place for it.
            $this->app->orders->save($fresh);
            $this->event($fresh, 'PANCAKE_UPDATED', 'Pancake changed: ' . implode(', ', $changed), $p, $nowMillis);
            $report->refreshed++;
        }

        if ($p->status !== $lastStatus) {
            $this->transition($fresh, $p, $nowMillis);
            $report->statusChanges++;
        }

        $this->app->risk->assess($fresh, $nowMillis);
    }

    private function transition(Order $order, PancakeOrder $p, int $nowMillis): void
    {
        $this->app->orderService->applyTransition($order, new Transition(
            PancakeStatusMap::toLifecycle($p->status),
            TransitionSource::PANCAKE,
            sprintf('pancake:%s:status:%d', $p->pancakeOrderId, $p->status),
            'pancake-sync',
            $nowMillis,
        ));
    }

    /**
     * One customer per phone number, as everywhere else in the platform:
     * inbound replies are matched by number.
     */
    private function customerFor(PancakeOrder $p, ?string $currentCustomerId = null): Customer
    {
        // The order's own customer still matches: keep it. This is what stops
        // an order with an unreadable number gaining a new customer each run.
        if ($currentCustomerId !== null) {
            $current = $this->app->customers->find($currentCustomerId);
            if ($current !== null && $current->phoneE164 === ($p->phoneE164 ?? $p->rawPhone)) {
                return $current;
            }
        }

        if ($p->phoneE164 !== null) {
            $existing = $this->app->customers->findByPhone($p->phoneE164);
            if ($existing !== null) {
                return $existing;
            }
        }

        // An unreadable number is kept as Pancake had it, on a customer of its
        // own: two orders with broken numbers must not merge into one person.
        $customer = new Customer(
            'cus_pk_' . bin2hex(random_bytes(5)),
            $p->recipientName,
            $p->phoneE164 ?? $p->rawPhone,
            false,
            $p->pancakeCustomerId,
        );
        $this->app->customers->save($customer);

        return $customer;
    }

    private function buildOrder(PancakeOrder $p, string $customerId, LifecycleState $state, RiskLevel $risk, float $score): Order
    {
        return new Order(
            orderId: self::orderIdFor($p),
            customerId: $customerId,
            lifecycleState: $state,
            riskLevel: $risk,
            codAmount: $p->codAmount,
            currency: $p->currency,
            addressLine: $p->addressLine,
            barangay: $p->barangay,
            cityMunicipality: $p->cityMunicipality,
            province: $p->province,
            createdAtMillis: $p->insertedAtMillis,
            items: $p->items,
            pancakeOrderId: $p->pancakeOrderId,
            waybillNo: $p->waybillNo,
            riskScore: $score,
        );
    }

    private function event(Order $order, string $type, string $detail, PancakeOrder $p, int $nowMillis): void
    {
        $this->app->orders->appendEvent(new OrderEvent(
            eventId: 'evt_' . bin2hex(random_bytes(8)),
            orderId: $order->orderId,
            type: $type,
            detail: $detail,
            source: TransitionSource::PANCAKE->value,
            actor: 'pancake-sync',
            occurredAtMillis: $nowMillis,
            sourceEventId: sprintf('pancake:%s:%d', $p->pancakeOrderId, $p->updatedAtMillis),
        ));
    }

    /** @return list<string> */
    private static function changedFields(Order $old, Order $new): array
    {
        $changed = [];
        foreach ([
            'customer' => [$old->customerId, $new->customerId],
            'COD amount' => [$old->codAmount, $new->codAmount],
            'address' => [$old->addressLine, $new->addressLine],
            'barangay' => [$old->barangay, $new->barangay],
            'city/municipality' => [$old->cityMunicipality, $new->cityMunicipality],
            'province' => [$old->province, $new->province],
            'items' => [json_encode($old->items), json_encode($new->items)],
            'waybill' => [$old->waybillNo, $new->waybillNo],
        ] as $field => [$a, $b]) {
            if ($a !== $b) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    public static function orderIdFor(PancakeOrder $p): string
    {
        return 'ord_pk_' . $p->pancakeOrderId;
    }

    private static function millis(mixed $value): ?int
    {
        if (!is_string($value)) {
            return null;
        }
        try {
            return (int) (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format('Uv');
        } catch (\Exception) {
            return null;
        }
    }
}
