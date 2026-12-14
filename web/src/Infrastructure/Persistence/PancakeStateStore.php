<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

/**
 * Persistence for the Pancake sync: its named state values and the last
 * version of each Pancake order the platform has seen.
 */
final class PancakeStateStore
{
    public const CURSOR = 'pancake.cursor_unix';
    public const AWARENESS_CUTOFF = 'pancake.awareness_cutoff_ms';

    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $name): ?string
    {
        $stmt = $this->db->pdo->prepare('SELECT value FROM integration_state WHERE name = ?');
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    public function set(string $name, string $value, int $nowMillis): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO integration_state (name, value, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(name) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
        )->execute([$name, $value, $nowMillis]);
    }

    /** @return array{orderId:string,lastStatus:int,lastUpdatedAt:int}|null */
    public function seen(string $pancakeOrderId): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM pancake_orders WHERE pancake_order_id = ?');
        $stmt->execute([$pancakeOrderId]);
        $row = $stmt->fetch();

        return $row === false ? null : [
            'orderId' => (string) $row['order_id'],
            'lastStatus' => (int) $row['last_status'],
            'lastUpdatedAt' => (int) $row['last_updated_at'],
        ];
    }

    /** True when staff cleared this Pancake order from the platform: the sync leaves it alone. */
    public function isCleared(string $pancakeOrderId): bool
    {
        $stmt = $this->db->pdo->prepare('SELECT 1 FROM pancake_cleared_orders WHERE pancake_order_id = ?');
        $stmt->execute([$pancakeOrderId]);

        return $stmt->fetchColumn() !== false;
    }

    public function markSeen(string $pancakeOrderId, string $orderId, int $status, int $updatedAtMillis, int $nowMillis): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO pancake_orders (pancake_order_id, order_id, last_status, last_updated_at, last_synced_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(pancake_order_id) DO UPDATE SET
                last_status = excluded.last_status,
                last_updated_at = excluded.last_updated_at,
                last_synced_at = excluded.last_synced_at',
        )->execute([$pancakeOrderId, $orderId, $status, $updatedAtMillis, $nowMillis]);
    }
}
