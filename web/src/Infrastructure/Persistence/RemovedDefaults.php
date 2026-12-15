<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

/**
 * Built-in texts and automations a person removed (owner, 2026-12-15: "function
 * where we can delete an sms template and automation").
 *
 * `install` adds a missing built-in back; this is how it knows one is missing
 * on purpose. Restoring one removes its row here and lets `install` add it
 * again, as it was first shipped.
 */
final class RemovedDefaults
{
    public const TEXT = 'TEXT';
    public const AUTOMATION = 'AUTOMATION';

    public function __construct(private readonly Database $db)
    {
    }

    public function add(string $itemId, string $kind, string $by, int $atMillis): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO removed_defaults (item_id, kind, removed_at, removed_by) VALUES (?, ?, ?, ?)
             ON CONFLICT(item_id) DO UPDATE SET removed_at = excluded.removed_at, removed_by = excluded.removed_by',
        )->execute([$itemId, $kind, $atMillis, $by]);
    }

    public function has(string $itemId): bool
    {
        $stmt = $this->db->pdo->prepare('SELECT 1 FROM removed_defaults WHERE item_id = ?');
        $stmt->execute([$itemId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return list<string> */
    public function ids(string $kind): array
    {
        $stmt = $this->db->pdo->prepare('SELECT item_id FROM removed_defaults WHERE kind = ? ORDER BY item_id');
        $stmt->execute([$kind]);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Forgets one, so `install` may add it again (it was restored). */
    public function forget(string $itemId): void
    {
        $this->db->pdo->prepare('DELETE FROM removed_defaults WHERE item_id = ?')->execute([$itemId]);
    }

    public function clear(string $kind): void
    {
        $this->db->pdo->prepare('DELETE FROM removed_defaults WHERE kind = ?')->execute([$kind]);
    }
}
