<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Order\PhoneNumber;

/**
 * Customers as staff look them up: each one with what their orders add up to
 * (owner, 2026-12-14: "in Customers, update the information. add something
 * useful").
 *
 * The history shown is **this customer's own orders** (CLAUDE.md §10.3). It
 * is for staff to read, not a risk signal: nothing here feeds the score.
 * Numbers are masked; the full number never reaches a page.
 */
final class CustomerDirectory
{
    /** @var array<string,string> filter => label */
    public const FILTERS = [
        '' => 'All',
        'open' => 'Not delivered yet',
        'risk' => 'At risk now',
        'returned' => 'Returned before',
        'repeat' => 'Ordered 2+ times',
        'priority' => 'Priority',
        'optout' => 'Asked not to be texted',
    ];

    public const PER_PAGE = 50;

    private const OPEN = "o.lifecycle_state NOT IN ('DELIVERED','RTS','RTS_PREVENTED','ORDER_CANCELLED')";

    /** A priority customer, on a row of STATS_SQL (owner, 2026-12-21; see PrioritySql). */
    private const PRIORITY = '(priority_choice = 1 OR (priority_choice IS NULL AND delivered > 0))';

    private const STATS_SQL = "SELECT c.customer_id, c.name, c.phone_e164, c.suppressed, c.created_at, c.priority AS priority_choice,
            COUNT(o.order_id) AS orders,
            COALESCE(SUM(CASE WHEN o.order_id IS NOT NULL AND " . self::OPEN . " THEN 1 ELSE 0 END), 0) AS open_orders,
            COALESCE(SUM(CASE WHEN o.lifecycle_state IN ('DELIVERED','RTS_PREVENTED') THEN 1 ELSE 0 END), 0) AS delivered,
            COALESCE(SUM(CASE WHEN o.lifecycle_state = 'RTS' THEN 1 ELSE 0 END), 0) AS returned,
            COALESCE(SUM(CASE WHEN o.lifecycle_state = 'ORDER_CANCELLED' THEN 1 ELSE 0 END), 0) AS cancelled,
            COALESCE(SUM(CASE WHEN o.lifecycle_state IN ('DELIVERED','RTS_PREVENTED') THEN CAST(o.cod_amount AS REAL) ELSE 0 END), 0) AS collected,
            COALESCE(SUM(CASE WHEN o.order_id IS NOT NULL AND " . self::OPEN . " THEN CAST(o.cod_amount AS REAL) ELSE 0 END), 0) AS to_collect,
            MAX(o.created_at) AS last_order_at,
            COALESCE(MAX(CASE WHEN o.order_id IS NOT NULL AND " . self::OPEN . " THEN
                CASE o.rts_risk_level WHEN 'CRITICAL' THEN 4 WHEN 'HIGH' THEN 3 WHEN 'MEDIUM' THEN 2 WHEN 'LOW' THEN 1 ELSE 0 END
            END), 0) AS risk_rank,
            MAX(o.currency) AS currency
        FROM customers c LEFT JOIN orders o ON o.customer_id = c.customer_id";

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{rows:list<array<string,mixed>>,total:int,counts:array<string,int>}
     */
    public function list(string $filter, string $search, int $page = 1): array
    {
        $filter = array_key_exists($filter, self::FILTERS) ? $filter : '';
        [$where, $args] = $this->searchClause($search);
        $base = self::STATS_SQL . " $where GROUP BY c.customer_id";

        $counts = ['' => 0, 'open' => 0, 'risk' => 0, 'returned' => 0, 'repeat' => 0, 'priority' => 0, 'optout' => 0];
        $stmt = $this->db->pdo->prepare(
            "SELECT COUNT(*) AS a, SUM(open_orders > 0) AS open, SUM(risk_rank >= 2) AS risk, SUM(returned > 0) AS returned,
                SUM(orders >= 2) AS rep, SUM(" . self::PRIORITY . ") AS prio, SUM(suppressed = 1) AS optout FROM ($base)",
        );
        $stmt->execute($args);
        $r = $stmt->fetch() ?: [];
        $counts[''] = (int) ($r['a'] ?? 0);
        $counts['open'] = (int) ($r['open'] ?? 0);
        $counts['risk'] = (int) ($r['risk'] ?? 0);
        $counts['returned'] = (int) ($r['returned'] ?? 0);
        $counts['repeat'] = (int) ($r['rep'] ?? 0);
        $counts['priority'] = (int) ($r['prio'] ?? 0);
        $counts['optout'] = (int) ($r['optout'] ?? 0);

        $having = match ($filter) {
            'open' => 'WHERE open_orders > 0',
            'risk' => 'WHERE risk_rank >= 2',
            'returned' => 'WHERE returned > 0',
            'repeat' => 'WHERE orders >= 2',
            'priority' => 'WHERE ' . self::PRIORITY,
            'optout' => 'WHERE suppressed = 1',
            default => '',
        };
        $page = max(1, $page);
        $stmt = $this->db->pdo->prepare(
            "SELECT * FROM ($base) $having
             ORDER BY last_order_at IS NULL, last_order_at DESC, name COLLATE NOCASE LIMIT ? OFFSET ?",
        );
        $stmt->execute([...$args, self::PER_PAGE, ($page - 1) * self::PER_PAGE]);
        $rows = array_map($this->shape(...), $stmt->fetchAll());

        return ['rows' => $rows, 'total' => $counts[$filter], 'counts' => $counts];
    }

    /** @return array<string,mixed>|null */
    public function one(string $customerId): ?array
    {
        $stmt = $this->db->pdo->prepare(self::STATS_SQL . ' WHERE c.customer_id = ? GROUP BY c.customer_id');
        $stmt->execute([$customerId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->shape($row);
    }

    /** @return array{0:string,1:list<mixed>} */
    private function searchClause(string $search): array
    {
        $search = mb_substr(trim($search), 0, 100);
        if ($search === '') {
            return ['', []];
        }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
        $parts = ["c.name LIKE ? ESCAPE '\\'"];
        $args = [$like];
        $digits = preg_replace('/\D+/', '', $search) ?? '';
        if (strlen($digits) >= 4) {
            $parts[] = 'c.phone_e164 LIKE ?';
            $args[] = '%' . substr(ltrim($digits, '0'), -10) . '%';
        }

        return ['WHERE (' . implode(' OR ', $parts) . ')', $args];
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private function shape(array $r): array
    {
        $levels = [0 => 'NONE', 1 => 'LOW', 2 => 'MEDIUM', 3 => 'HIGH', 4 => 'CRITICAL'];

        return [
            'id' => (string) $r['customer_id'],
            'name' => (string) $r['name'],
            'phone' => PhoneNumber::mask((string) $r['phone_e164']),
            'suppressed' => (int) $r['suppressed'] === 1,
            'since' => (int) $r['created_at'],
            'orders' => (int) $r['orders'],
            'open' => (int) $r['open_orders'],
            'delivered' => (int) $r['delivered'],
            'returned' => (int) $r['returned'],
            'cancelled' => (int) $r['cancelled'],
            'collected' => (float) $r['collected'],
            'toCollect' => (float) $r['to_collect'],
            'currency' => (string) ($r['currency'] ?? 'PHP'),
            'lastOrderAt' => $r['last_order_at'] === null ? null : (int) $r['last_order_at'],
            'riskNow' => $levels[(int) $r['risk_rank']] ?? 'NONE',
            'priority' => $r['priority_choice'] !== null ? (int) $r['priority_choice'] === 1 : (int) $r['delivered'] > 0,
        ];
    }
}
