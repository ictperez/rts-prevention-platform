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

    public function setOrderSource(string $orderId, string $sourceKey): void
    {
        $sourceKey = mb_substr($sourceKey, 0, 120);
        $existing = $this->sourceKeysForOrder($orderId);
        if ($existing === [$sourceKey]) {
            return;
        }
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            foreach ($existing as $old) {
                if ($old === $sourceKey) {
                    continue;
                }
                $pdo->prepare('DELETE FROM order_source_keys WHERE order_id = ? AND source_key = ?')->execute([$orderId, $old]);
                $this->carryLink($old, $sourceKey);
            }
            $pdo->prepare(
                'INSERT INTO order_source_keys (order_id, source_key) VALUES (?, ?)
                 ON CONFLICT(order_id, source_key) DO NOTHING',
            )->execute([$orderId, $sourceKey]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * A page id that now has a name: its store link, if any, moves to the name
     * unless the name is already linked; a link left with no order is removed.
     */
    private function carryLink(string $from, string $to): void
    {
        if (!str_starts_with($from, 'page_id:') || !str_starts_with($to, 'page:')) {
            return;
        }
        $this->db->pdo->prepare(
            'INSERT INTO store_source_keys (source_key, store_id)
             SELECT ?, store_id FROM store_source_keys WHERE source_key = ?
             ON CONFLICT(source_key) DO NOTHING',
        )->execute([$to, $from]);
        $this->db->pdo->prepare(
            'DELETE FROM store_source_keys WHERE source_key = ?
               AND NOT EXISTS (SELECT 1 FROM order_source_keys WHERE source_key = ?)',
        )->execute([$from, $from]);
    }

    public function normalizeLegacyKeys(): int
    {
        $pdo = $this->db->pdo;
        $legacy = "source_key NOT LIKE 'page:%' AND source_key NOT LIKE 'page\\_id:%' ESCAPE '\\'";
        if ($pdo->query("SELECT 1 FROM order_source_keys WHERE $legacy LIMIT 1")->fetchColumn() === false
            && $pdo->query("SELECT 1 FROM store_source_keys WHERE $legacy LIMIT 1")->fetchColumn() === false) {
            return 0;
        }

        $pdo->beginTransaction();
        try {
            // account_name:X is the account/page name: keep it as page:X, links too.
            $pdo->exec("INSERT INTO order_source_keys (order_id, source_key)
                SELECT order_id, 'page:' || substr(source_key, 14) FROM order_source_keys WHERE source_key LIKE 'account\\_name:%' ESCAPE '\\'
                ON CONFLICT(order_id, source_key) DO NOTHING");
            $pdo->exec("INSERT INTO store_source_keys (source_key, store_id)
                SELECT 'page:' || substr(source_key, 14), store_id FROM store_source_keys WHERE source_key LIKE 'account\\_name:%' ESCAPE '\\'
                ON CONFLICT(source_key) DO NOTHING");
            $removed = $pdo->exec("DELETE FROM order_source_keys WHERE $legacy")
                + $pdo->exec("DELETE FROM store_source_keys WHERE $legacy");
            // An order with a page name no longer needs its page id: move the link.
            $pairs = $pdo->query("SELECT n.source_key AS named, i.source_key AS id FROM order_source_keys n
                JOIN order_source_keys i ON i.order_id = n.order_id AND i.source_key LIKE 'page\\_id:%' ESCAPE '\\'
                WHERE n.source_key LIKE 'page:%'")->fetchAll();
            foreach ($pairs as $pair) {
                $pdo->prepare('INSERT INTO store_source_keys (source_key, store_id)
                    SELECT ?, store_id FROM store_source_keys WHERE source_key = ? ON CONFLICT(source_key) DO NOTHING')
                    ->execute([$pair['named'], $pair['id']]);
            }
            $removed += $pdo->exec("DELETE FROM order_source_keys WHERE source_key LIKE 'page\\_id:%' ESCAPE '\\'
                AND order_id IN (SELECT order_id FROM order_source_keys WHERE source_key LIKE 'page:%')");
            $removed += $pdo->exec("DELETE FROM store_source_keys WHERE source_key LIKE 'page\\_id:%' ESCAPE '\\'
                AND source_key NOT IN (SELECT source_key FROM order_source_keys)");
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return (int) $removed;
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
            'INSERT INTO stores (store_id, name, created_at, updated_at, updated_by, hide_items) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(store_id) DO UPDATE SET name = excluded.name, updated_at = excluded.updated_at,
                 updated_by = excluded.updated_by, hide_items = excluded.hide_items',
        )->execute([$store->storeId, $store->name, $store->createdAtMillis, $store->updatedAtMillis, $store->updatedBy, $store->hideItems ? 1 : 0]);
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

    public function hidesItemsForOrder(string $orderId): bool
    {
        $id = $this->storeIdForOrder($orderId);
        if ($id === null) {
            return false;
        }
        $stmt = $this->db->pdo->prepare('SELECT hide_items FROM stores WHERE store_id = ?');
        $stmt->execute([$id]);

        return (int) $stmt->fetchColumn() === 1;
    }

    public function storeIdForOrder(string $orderId): ?string
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT s.store_id FROM order_source_keys k
             JOIN store_source_keys sk ON sk.source_key = k.source_key
             JOIN stores s ON s.store_id = sk.store_id
             WHERE k.order_id = ? ORDER BY s.name LIMIT 1',
        );
        $stmt->execute([$orderId]);
        $id = $stmt->fetchColumn();

        return is_string($id) && $id !== '' ? $id : null;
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
            (int) ($row['hide_items'] ?? 0) === 1,
        );
    }
}
