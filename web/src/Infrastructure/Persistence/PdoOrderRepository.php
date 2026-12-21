<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Change\ChangeField;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\OrderEvent;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Repository\OrderRepository;
use Rts\Domain\Risk\RiskAssessment;

final class PdoOrderRepository implements OrderRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(Order $order): void
    {
        $now = (int) (microtime(true) * 1000);
        $sql = 'INSERT INTO orders (order_id, pancake_order_id, customer_id, lifecycle_state, rts_risk_level,
                    rts_risk_score, cod_amount, currency, address_line, barangay, city_municipality, province,
                    waybill_no, items_json, created_at, updated_at)
                VALUES (:order_id, :pancake_order_id, :customer_id, :lifecycle_state, :rts_risk_level,
                    :rts_risk_score, :cod_amount, :currency, :address_line, :barangay, :city_municipality, :province,
                    :waybill_no, :items_json, :created_at, :updated_at)
                ON CONFLICT(order_id) DO UPDATE SET
                    lifecycle_state = excluded.lifecycle_state,
                    rts_risk_level = excluded.rts_risk_level,
                    rts_risk_score = excluded.rts_risk_score,
                    waybill_no = excluded.waybill_no,
                    items_json = excluded.items_json,
                    updated_at = excluded.updated_at';

        $this->db->pdo->prepare($sql)->execute([
            'order_id' => $order->orderId,
            'pancake_order_id' => $order->pancakeOrderId,
            'customer_id' => $order->customerId,
            'lifecycle_state' => $order->lifecycleState->value,
            'rts_risk_level' => $order->riskLevel->value,
            'rts_risk_score' => $order->riskScore,
            'cod_amount' => $order->codAmount,
            'currency' => $order->currency,
            'address_line' => $order->addressLine,
            'barangay' => $order->barangay,
            'city_municipality' => $order->cityMunicipality,
            'province' => $order->province,
            'waybill_no' => $order->waybillNo,
            'items_json' => json_encode($order->items, JSON_THROW_ON_ERROR),
            'created_at' => $order->createdAtMillis,
            'updated_at' => $now,
        ]);
    }

    public function refreshFromPancake(Order $order): void
    {
        $this->save($order);
        $this->db->pdo->prepare(
            'UPDATE orders SET customer_id = ?, cod_amount = ?, currency = ?, address_line = ?, barangay = ?,
                    city_municipality = ?, province = ?
              WHERE order_id = ?',
        )->execute([
            $order->customerId, $order->codAmount, $order->currency, $order->addressLine, $order->barangay,
            $order->cityMunicipality, $order->province, $order->orderId,
        ]);
    }

    public function find(string $orderId): ?Order
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM orders WHERE order_id = ?');
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function all(int $limit = 200): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM orders ORDER BY created_at DESC LIMIT ?');
        $stmt->execute([$limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function search(\Rts\Domain\Order\OrderQuery $query): array
    {
        [$where, $args] = $this->filters($query, withTab: true);
        $storeSql = '(' . PdoStoreRepository::STORE_NAME_SQL . ' WHERE k.order_id = o.order_id ORDER BY s.name LIMIT 1)';

        $order = match ($query->sort) {
            'oldest' => 'o.created_at ASC',
            'risk' => 'o.rts_risk_score DESC, o.created_at DESC',
            'risk_asc' => 'o.rts_risk_score ASC, o.created_at DESC',
            // Pancake numbers are digits: shorter is smaller, then by text.
            'order_desc' => 'LENGTH(COALESCE(o.pancake_order_id, o.order_id)) DESC, COALESCE(o.pancake_order_id, o.order_id) DESC',
            'order_asc' => 'LENGTH(COALESCE(o.pancake_order_id, o.order_id)) ASC, COALESCE(o.pancake_order_id, o.order_id) ASC',
            'amount_desc' => 'CAST(o.cod_amount AS REAL) DESC, o.created_at DESC',
            'amount_asc' => 'CAST(o.cod_amount AS REAL) ASC, o.created_at DESC',
            'store' => 'store_name IS NULL, store_name COLLATE NOCASE, o.created_at DESC',
            'updated' => 'o.updated_at DESC',
            default => 'o.created_at DESC',
        };

        $count = $this->db->pdo->prepare("SELECT COUNT(*) FROM orders o LEFT JOIN customers c ON c.customer_id = o.customer_id $where");
        $count->execute($args);
        $total = (int) $count->fetchColumn();

        $stmt = $this->db->pdo->prepare(
            "SELECT o.*, $storeSql AS store_name, c.name AS customer_name, c.phone_e164 AS customer_phone, " . PrioritySql::where('c') . " AS customer_priority
             FROM orders o LEFT JOIN customers c ON c.customer_id = o.customer_id
             $where ORDER BY $order LIMIT ? OFFSET ?",
        );
        $stmt->execute([...$args, \Rts\Domain\Order\OrderQuery::PER_PAGE, ($query->page - 1) * \Rts\Domain\Order\OrderQuery::PER_PAGE]);

        $orders = [];
        $storeNames = [];
        $customers = [];
        foreach ($stmt->fetchAll() as $row) {
            $o = $this->hydrate($row);
            $orders[] = $o;
            if (is_string($row['store_name'] ?? null)) {
                $storeNames[$o->orderId] = $row['store_name'];
            }
            $customers[$o->orderId] = [
                'name' => (string) ($row['customer_name'] ?? ''),
                'phone' => \Rts\Domain\Order\PhoneNumber::mask((string) ($row['customer_phone'] ?? '')),
                'priority' => (int) ($row['customer_priority'] ?? 0) === 1,
            ];
        }

        // Tab counts honour every other filter, so a tab says how many it will show.
        [$tabWhere, $tabArgs] = $this->filters($query, withTab: false);
        $byState = $this->db->pdo->prepare(
            "SELECT o.lifecycle_state AS s, COUNT(*) AS n FROM orders o
             LEFT JOIN customers c ON c.customer_id = o.customer_id $tabWhere GROUP BY o.lifecycle_state",
        );
        $byState->execute($tabArgs);
        $stateCounts = [];
        foreach ($byState->fetchAll() as $r) {
            $stateCounts[(string) $r['s']] = (int) $r['n'];
        }
        $tabCounts = ['' => array_sum($stateCounts)];
        foreach (\Rts\Domain\Order\OrderQuery::TABS as $key => $tab) {
            $tabCounts[$key] = 0;
            foreach ($tab['states'] as $state) {
                $tabCounts[$key] += $stateCounts[$state] ?? 0;
            }
        }

        return ['orders' => $orders, 'total' => $total, 'storeNames' => $storeNames, 'customers' => $customers, 'tabCounts' => $tabCounts];
    }

    /** @return array{0:string,1:list<mixed>} */
    private function filters(\Rts\Domain\Order\OrderQuery $query, bool $withTab): array
    {
        $clauses = [];
        $args = [];

        if ($withTab && $query->tab !== '') {
            $states = \Rts\Domain\Order\OrderQuery::TABS[$query->tab]['states'];
            $clauses[] = 'o.lifecycle_state IN (' . implode(',', array_fill(0, count($states), '?')) . ')';
            array_push($args, ...$states);
        }
        if ($query->risk !== []) {
            $clauses[] = 'o.rts_risk_level IN (' . implode(',', array_fill(0, count($query->risk), '?')) . ')';
            array_push($args, ...$query->risk);
        }
        if ($query->needsAction) {
            $clauses[] = "o.rts_risk_level IN ('MEDIUM','HIGH','CRITICAL')";
            $clauses[] = "o.lifecycle_state NOT IN ('DELIVERED','RTS','RTS_PREVENTED','ORDER_CANCELLED')";
        }
        if ($query->priority) {
            $clauses[] = PrioritySql::where('c');
        }
        if ($query->store === 'none') {
            $clauses[] = 'o.order_id NOT IN (SELECT k.order_id FROM order_source_keys k JOIN store_source_keys sk ON sk.source_key = k.source_key)';
        } elseif ($query->store !== '') {
            $clauses[] = 'o.order_id IN (SELECT k.order_id FROM order_source_keys k JOIN store_source_keys sk ON sk.source_key = k.source_key WHERE sk.store_id = ?)';
            $args[] = $query->store;
        }
        $tz = new \DateTimeZone('Asia/Manila');
        if ($query->from !== '') {
            $clauses[] = 'o.created_at >= ?';
            $args[] = (new \DateTimeImmutable($query->from . ' 00:00:00', $tz))->getTimestamp() * 1000;
        }
        if ($query->to !== '') {
            $clauses[] = 'o.created_at < ?';
            $args[] = ((new \DateTimeImmutable($query->to . ' 00:00:00', $tz))->getTimestamp() + 86400) * 1000;
        }
        if ($query->search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query->search) . '%';
            $parts = [
                "o.order_id LIKE ? ESCAPE '\\'",
                "o.pancake_order_id LIKE ? ESCAPE '\\'",
                "c.name LIKE ? ESCAPE '\\'",
                "o.waybill_no LIKE ? ESCAPE '\\'",
                // What was ordered, and where it is going.
                "o.items_json LIKE ? ESCAPE '\\'",
                "o.city_municipality LIKE ? ESCAPE '\\'",
                "o.province LIKE ? ESCAPE '\\'",
                // The store, or the Facebook page/account the order came from.
                "o.order_id IN (SELECT k.order_id FROM order_source_keys k
                    LEFT JOIN store_source_keys sk ON sk.source_key = k.source_key
                    LEFT JOIN stores s ON s.store_id = sk.store_id
                    WHERE k.source_key LIKE ? ESCAPE '\\' OR s.name LIKE ? ESCAPE '\\')",
            ];
            array_push($args, $like, $like, $like, $like, $like, $like, $like, $like, $like);
            $digits = preg_replace('/\D+/', '', $query->search) ?? '';
            if (strlen($digits) >= 4) {
                // A phone number as staff type it: 0917..., 917..., or the last digits.
                $parts[] = 'c.phone_e164 LIKE ?';
                $args[] = '%' . substr(ltrim($digits, '0'), -10) . '%';
            }
            $clauses[] = '(' . implode(' OR ', $parts) . ')';
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $args];
    }

    public function atOrAboveRisk(RiskLevel $level, int $limit = 200): array
    {
        $wanted = array_values(array_filter(
            RiskLevel::cases(),
            static fn (RiskLevel $l): bool => $l->rank() >= $level->rank(),
        ));
        $placeholders = implode(',', array_fill(0, count($wanted), '?'));

        $stmt = $this->db->pdo->prepare(
            "SELECT * FROM orders WHERE rts_risk_level IN ($placeholders) ORDER BY rts_risk_score DESC LIMIT ?",
        );
        $stmt->execute([...array_map(static fn (RiskLevel $l): string => $l->value, $wanted), $limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function appendEvent(OrderEvent $event): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO order_events (event_id, order_id, type, detail, source, actor, source_event_id,
                correlation_id, occurred_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        )->execute([
            $event->eventId,
            $event->orderId,
            $event->type,
            $event->detail,
            $event->source,
            $event->actor,
            $event->sourceEventId !== '' ? $event->sourceEventId : null,
            $event->correlationId,
            $event->occurredAtMillis,
        ]);
    }

    public function events(string $orderId, int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_events WHERE order_id = ? ORDER BY occurred_at DESC, rowid DESC LIMIT ?',
        );
        $stmt->execute([$orderId, $limit]);

        return array_map(
            static fn (array $r): OrderEvent => new OrderEvent(
                $r['event_id'],
                $r['order_id'],
                $r['type'],
                $r['detail'],
                $r['source'],
                $r['actor'],
                (int) $r['occurred_at'],
                (string) ($r['source_event_id'] ?? ''),
                (string) ($r['correlation_id'] ?? ''),
            ),
            $stmt->fetchAll(),
        );
    }

    public function appliedEventIds(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare(
            // Only APPLIED rows count. A skipped or rejected row records that
            // an event was seen, not that it took effect.
            "SELECT source_event_id FROM order_events
             WHERE order_id = ? AND source_event_id IS NOT NULL AND type = 'APPLIED'",
        );
        $stmt->execute([$orderId]);

        return array_values(array_filter(array_column($stmt->fetchAll(), 'source_event_id')));
    }

    public function deliveryFailureHistory(string $orderId): array
    {
        // Only APPLIED transitions count. A rejected or duplicate courier event
        // records that something arrived, not that an attempt happened.
        $stmt = $this->db->pdo->prepare(
            "SELECT COUNT(*) AS n, MAX(occurred_at) AS last_at
             FROM order_events
             WHERE order_id = ? AND type = 'APPLIED' AND detail LIKE '%DELIVERY_FAILED%'",
        );
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();

        return [
            'count' => (int) ($row['n'] ?? 0),
            'lastAtMillis' => $row['last_at'] === null ? null : (int) $row['last_at'],
        ];
    }

    public function appendRiskScore(string $orderId, RiskAssessment $assessment): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO rts_risk_scores (score_id, order_id, score, level, reasons_json, model_version, computed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
        )->execute([
            'score_' . bin2hex(random_bytes(8)),
            $orderId,
            $assessment->score,
            $assessment->level->value,
            json_encode($assessment->reasons, JSON_THROW_ON_ERROR),
            $assessment->modelVersion,
            $assessment->computedAtMillis,
        ]);
    }

    public function latestRiskAssessment(string $orderId): ?RiskAssessment
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM rts_risk_scores WHERE order_id = ? ORDER BY computed_at DESC, rowid DESC LIMIT 1',
        );
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        return new RiskAssessment(
            (float) $row['score'],
            RiskLevel::parse($row['level']),
            json_decode((string) $row['reasons_json'], true, 512, JSON_THROW_ON_ERROR),
            [],
            (string) $row['model_version'],
            (int) $row['computed_at'],
        );
    }

    public function countsByState(): array
    {
        $rows = $this->db->pdo->query(
            'SELECT lifecycle_state AS k, COUNT(*) AS n FROM orders GROUP BY lifecycle_state',
        )->fetchAll();

        return array_combine(array_column($rows, 'k'), array_map('intval', array_column($rows, 'n')));
    }

    public function countsByRiskLevel(): array
    {
        $rows = $this->db->pdo->query(
            'SELECT rts_risk_level AS k, COUNT(*) AS n FROM orders GROUP BY rts_risk_level',
        )->fetchAll();

        return array_combine(array_column($rows, 'k'), array_map('intval', array_column($rows, 'n')));
    }

    private function hydrate(array $row): Order
    {
        return new Order(
            orderId: $row['order_id'],
            customerId: $row['customer_id'],
            lifecycleState: LifecycleState::parse($row['lifecycle_state']),
            riskLevel: RiskLevel::parse($row['rts_risk_level']),
            codAmount: (string) $row['cod_amount'],
            currency: (string) $row['currency'],
            addressLine: (string) $row['address_line'],
            barangay: (string) $row['barangay'],
            cityMunicipality: (string) $row['city_municipality'],
            province: (string) $row['province'],
            createdAtMillis: (int) $row['created_at'],
            items: json_decode((string) $row['items_json'], true, 512, JSON_THROW_ON_ERROR) ?: [],
            pancakeOrderId: $row['pancake_order_id'],
            waybillNo: $row['waybill_no'],
            riskScore: (float) $row['rts_risk_score'],
        );
    }

    public function applyApprovedFieldChange(string $orderId, ChangeField $field, string $value): bool
    {
        // A whitelist, not string interpolation of a caller's field name. The
        // enum already bounds this, and the map makes it impossible for a new
        // enum case to reach the SQL without someone adding it here on purpose.
        $column = match ($field) {
            ChangeField::ADDRESS_LINE => 'address_line',
            ChangeField::BARANGAY => 'barangay',
            ChangeField::CITY_MUNICIPALITY => 'city_municipality',
            ChangeField::PROVINCE => 'province',
            default => null,
        };

        if ($column === null) {
            return false;
        }

        $stmt = $this->db->pdo->prepare(
            sprintf('UPDATE orders SET %s = ?, updated_at = ? WHERE order_id = ?', $column),
        );
        $stmt->execute([$value, (int) (microtime(true) * 1000), $orderId]);

        return $stmt->rowCount() > 0;
    }

    public function forCustomer(string $customerId, int $limit = 50): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM orders WHERE customer_id = ? ORDER BY created_at DESC LIMIT ?',
        );
        $stmt->execute([$customerId, $limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function hasFiredRiskTrigger(string $orderId, RiskLevel $level): bool
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT 1 FROM risk_trigger_fires WHERE order_id = ? AND level = ? LIMIT 1',
        );
        $stmt->execute([$orderId, $level->value]);

        return $stmt->fetchColumn() !== false;
    }

    public function recordRiskTriggerFire(string $orderId, RiskLevel $level, float $score, int $atMillis): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO risk_trigger_fires (order_id, level, score, fired_at) VALUES (?,?,?,?)
             ON CONFLICT(order_id, level) DO NOTHING',
        )->execute([$orderId, $level->value, $score, $atMillis]);
    }

    public function firedRiskTriggers(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare('SELECT level FROM risk_trigger_fires WHERE order_id = ?');
        $stmt->execute([$orderId]);

        return array_values(array_filter(array_map(
            static fn (array $row): ?RiskLevel => RiskLevel::tryFrom((string) $row['level']),
            $stmt->fetchAll(),
        )));
    }
}
