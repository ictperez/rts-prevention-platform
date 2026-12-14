<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\OrderQuery;
use Rts\Domain\Order\PhoneNumber;

/**
 * The search box on every staff screen (owner, 2026-12-14: "add a smart
 * search, so it suggests stored data already").
 *
 * Suggestions are a plain HTML list the browser filters as staff type: the
 * staff screens run no JavaScript. They hold order numbers, customer names,
 * stores, Facebook pages, products, cities and J&T tracking numbers, but
 * **never a phone number**: a number is searched for by typing it, not offered.
 */
final class SmartSearch
{
    public const MAX_QUERY = 100;

    public function __construct(private readonly App $app)
    {
    }

    /** @return list<array{value:string,label:string}> */
    public function suggestions(): array
    {
        $pdo = $this->app->db->pdo;
        $out = [];
        $add = static function (string $value, string $label) use (&$out): void {
            $value = trim($value);
            $key = mb_strtolower($value);
            if ($value === '' || isset($out[$key]) || mb_strlen($value) > 80) {
                return;
            }
            $out[$key] = ['value' => $value, 'label' => $label];
        };

        foreach ($pdo->query('SELECT name FROM stores ORDER BY name')->fetchAll() as $r) {
            $add((string) $r['name'], 'Store');
        }
        foreach ($pdo->query(
            "SELECT o.order_id, o.pancake_order_id, c.name FROM orders o
             LEFT JOIN customers c ON c.customer_id = o.customer_id
             ORDER BY o.created_at DESC LIMIT 120",
        )->fetchAll() as $r) {
            $add((string) ($r['pancake_order_id'] ?? $r['order_id']), 'Order · ' . (string) ($r['name'] ?? ''));
        }
        foreach ($pdo->query('SELECT name FROM customers ORDER BY created_at DESC LIMIT 120')->fetchAll() as $r) {
            $add((string) $r['name'], 'Customer');
        }
        foreach ($pdo->query(
            "SELECT DISTINCT source_key FROM order_source_keys WHERE source_key LIKE 'page:%' LIMIT 60",
        )->fetchAll() as $r) {
            $add(substr((string) $r['source_key'], 5), 'Facebook page');
        }
        $products = [];
        foreach ($pdo->query('SELECT items_json FROM orders ORDER BY created_at DESC LIMIT 300')->fetchAll() as $r) {
            foreach (json_decode((string) $r['items_json'], true) ?: [] as $item) {
                if (is_array($item) && is_string($item['name'] ?? null)) {
                    $products[$item['name']] = ($products[$item['name']] ?? 0) + 1;
                }
            }
        }
        arsort($products);
        foreach (array_slice(array_keys($products), 0, 40) as $name) {
            $add((string) $name, 'Product');
        }
        foreach ($pdo->query(
            "SELECT city_municipality AS c, COUNT(*) AS n FROM orders WHERE city_municipality <> ''
             GROUP BY city_municipality ORDER BY n DESC LIMIT 40",
        )->fetchAll() as $r) {
            $add((string) $r['c'], 'City');
        }
        foreach ($pdo->query(
            "SELECT waybill_no FROM orders WHERE waybill_no IS NOT NULL AND waybill_no <> '' ORDER BY updated_at DESC LIMIT 60",
        )->fetchAll() as $r) {
            $add((string) $r['waybill_no'], 'J&T tracking');
        }

        return array_values($out);
    }

    /** The order a search names exactly - its number or its J&T tracking number - if any. */
    public function exactOrder(string $q): ?string
    {
        $q = trim($q);
        if ($q === '') {
            return null;
        }
        $stmt = $this->app->db->pdo->prepare(
            'SELECT order_id FROM orders
             WHERE order_id = ? OR pancake_order_id = ? OR LOWER(waybill_no) = LOWER(?)
             LIMIT 2',
        );
        $stmt->execute([$q, $q, $q]);
        $ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        return count($ids) === 1 ? (string) $ids[0] : null;
    }

    /**
     * Everything stored that matches, grouped the way staff look for it.
     *
     * @return array{orders:array,customers:list<array{id:string,name:string,phone:string,orders:int,suppressed:bool}>,stores:list<array{id:string,name:string,orders:int}>}
     */
    public function find(string $q): array
    {
        $q = mb_substr(trim($q), 0, self::MAX_QUERY);
        if ($q === '') {
            return ['orders' => ['orders' => [], 'total' => 0, 'storeNames' => [], 'customers' => []], 'customers' => [], 'stores' => []];
        }
        $pdo = $this->app->db->pdo;
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';

        $customerSql = "SELECT c.customer_id, c.name, c.phone_e164, c.suppressed,
                (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.customer_id) AS n
            FROM customers c WHERE c.name LIKE ? ESCAPE '\\'";
        $args = [$like];
        $digits = preg_replace('/\D+/', '', $q) ?? '';
        if (strlen($digits) >= 4) {
            $customerSql .= ' OR c.phone_e164 LIKE ?';
            $args[] = '%' . substr(ltrim($digits, '0'), -10) . '%';
        }
        $stmt = $pdo->prepare($customerSql . ' ORDER BY n DESC, c.name LIMIT 30');
        $stmt->execute($args);
        $customers = array_map(static fn (array $r): array => [
            'id' => (string) $r['customer_id'],
            'name' => (string) $r['name'],
            'phone' => PhoneNumber::mask((string) $r['phone_e164']),
            'orders' => (int) $r['n'],
            'suppressed' => (int) $r['suppressed'] === 1,
        ], $stmt->fetchAll());

        $stmt = $pdo->prepare(
            "SELECT s.store_id, s.name,
                (SELECT COUNT(DISTINCT k.order_id) FROM order_source_keys k
                 JOIN store_source_keys sk ON sk.source_key = k.source_key WHERE sk.store_id = s.store_id) AS n
             FROM stores s WHERE s.name LIKE ? ESCAPE '\\'
                OR s.store_id IN (SELECT store_id FROM store_source_keys WHERE source_key LIKE ? ESCAPE '\\')
             ORDER BY s.name LIMIT 20",
        );
        $stmt->execute([$like, $like]);
        $stores = array_map(static fn (array $r): array => [
            'id' => (string) $r['store_id'],
            'name' => (string) $r['name'],
            'orders' => (int) $r['n'],
        ], $stmt->fetchAll());

        return [
            'orders' => $this->app->orders->search(new OrderQuery(search: $q)),
            'customers' => $customers,
            'stores' => $stores,
        ];
    }
}
