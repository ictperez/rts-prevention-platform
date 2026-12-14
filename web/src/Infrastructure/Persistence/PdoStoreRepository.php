<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Repository\StoreRepository;
use Rts\Domain\Store\Store;

final class PdoStoreRepository implements StoreRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function recordSourceKeys(string $orderId, array $sourceKeys): void
    {
        $stmt = $this->db->pdo->prepare(
            'INSERT INTO order_source_keys (order_id, source_key) VALUES (?, ?)
             ON CONFLICT(order_id, source_key) DO NOTHING',
        );
        foreach (array_slice(array_values(array_unique($sourceKeys)), 0, 20) as $key) {
            $stmt->execute([$orderId, mb_substr($key, 0, 120)]);
        }
    }

    public function sourceKeysForOrder(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare('SELECT source_key FROM order_source_keys WHERE order_id = ? ORDER BY source_key');
        $stmt->execute([$orderId]);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function save(Store $store): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO stores (store_id, name, created_at, updated_at, updated_by) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(store_id) DO UPDATE SET name = excluded.name, updated_at = excluded.updated_at,
                 updated_by = excluded.updated_by',
        )->execute([$store->storeId, $store->name, $store->createdAtMillis, $store->updatedAtMillis, $store->updatedBy]);
    }

    public function find(string $storeId): ?Store
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM stores WHERE store_id = ?');
        $stmt->execute([$storeId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function all(): array
    {
        $rows = $this->db->pdo->query('SELECT * FROM stores ORDER BY name COLLATE NOCASE')->fetchAll();

        return array_map($this->hydrate(...), $rows);
    }

    public function delete(string $storeId): void
    {
        $this->db->pdo->prepare('DELETE FROM store_source_keys WHERE store_id = ?')->execute([$storeId]);
        $this->db->pdo->prepare('DELETE FROM stores WHERE store_id = ?')->execute([$storeId]);
    }

    public function assignKey(string $sourceKey, string $storeId): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO store_source_keys (source_key, store_id) VALUES (?, ?)
             ON CONFLICT(source_key) DO UPDATE SET store_id = excluded.store_id',
        )->execute([$sourceKey, $storeId]);
    }

    public function unassignKey(string $sourceKey): void
    {
        $this->db->pdo->prepare('DELETE FROM store_source_keys WHERE source_key = ?')->execute([$sourceKey]);
    }

    public function storeNameForOrder(string $orderId): ?string
    {
        $stmt = $this->db->pdo->prepare(self::STORE_NAME_SQL . ' WHERE k.order_id = ? ORDER BY s.name LIMIT 1');
        $stmt->execute([$orderId]);
        $name = $stmt->fetchColumn();

        return is_string($name) && $name !== '' ? $name : null;
    }

    /** The store of an order, as SQL: shared with the order search. */
    public const STORE_NAME_SQL = 'SELECT s.name FROM order_source_keys k
        JOIN store_source_keys sk ON sk.source_key = k.source_key
        JOIN stores s ON s.store_id = sk.store_id';

    public function unassignedKeys(int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT k.source_key AS k, COUNT(DISTINCT k.order_id) AS n FROM order_source_keys k
             LEFT JOIN store_source_keys sk ON sk.source_key = k.source_key
             WHERE sk.source_key IS NULL
             GROUP BY k.source_key ORDER BY n DESC, k.source_key LIMIT ?',
        );
        $stmt->execute([$limit]);

        return array_map(
            static fn (array $r): array => ['key' => (string) $r['k'], 'orders' => (int) $r['n']],
            $stmt->fetchAll(),
        );
    }

    public function orderCountsByKey(): array
    {
        $out = [];
        foreach ($this->db->pdo->query(
            'SELECT source_key, COUNT(DISTINCT order_id) AS n FROM order_source_keys GROUP BY source_key',
        )->fetchAll() as $r) {
            $out[(string) $r['source_key']] = (int) $r['n'];
        }

        return $out;
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): Store
    {
        $stmt = $this->db->pdo->prepare('SELECT source_key FROM store_source_keys WHERE store_id = ? ORDER BY source_key');
        $stmt->execute([$row['store_id']]);

        return new Store(
            (string) $row['store_id'],
            (string) $row['name'],
            array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)),
            (int) $row['created_at'],
            (int) $row['updated_at'],
            (string) $row['updated_by'],
        );
    }
}
