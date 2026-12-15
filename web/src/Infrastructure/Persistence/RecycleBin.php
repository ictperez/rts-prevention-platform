<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

/**
 * Removed texts and automations, kept until someone deletes them for good
 * (owner, 2026-12-15: "create a recycle bin for automations and sms
 * templates").
 *
 * An entry holds the removed rows exactly as they were stored, edits and
 * on/off state included, so restoring puts back what was removed rather than
 * the shipped default. A text removed together with the switched-off
 * automations that sent it is one entry, and comes back as one.
 *
 * Only the two tables below can be written back, and only columns they
 * really have.
 */
final class RecycleBin
{
    public const TEXT = 'TEXT';
    public const AUTOMATION = 'AUTOMATION';

    /** Table => its id column. */
    private const TABLES = ['sms_templates' => 'template_id', 'automations' => 'automation_id'];

    public function __construct(private readonly Database $db)
    {
    }

    /** The stored row, as it is, or null. */
    public function rowOf(string $table, string $id): ?array
    {
        $idColumn = self::TABLES[$table] ?? throw new \InvalidArgumentException('not a recyclable table');
        $stmt = $this->db->pdo->prepare("SELECT * FROM {$table} WHERE {$idColumn} = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, list<array<string,mixed>>> $rows table => rows
     * @return string the entry's id
     */
    public function put(string $kind, string $name, array $rows, string $by, int $atMillis): string
    {
        foreach (array_keys($rows) as $table) {
            if (!isset(self::TABLES[$table])) {
                throw new \InvalidArgumentException('not a recyclable table');
            }
        }
        $binId = 'bin_' . bin2hex(random_bytes(8));
        $this->db->pdo->prepare(
            'INSERT INTO recycle_bin (bin_id, kind, name, rows_json, removed_at, removed_by) VALUES (?, ?, ?, ?, ?, ?)',
        )->execute([$binId, $kind, $name, json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $atMillis, $by]);

        return $binId;
    }

    /** @return list<array{binId:string,kind:string,name:string,removedAt:int,removedBy:string,texts:int,automations:int,ids:list<string>}> newest first */
    public function all(?string $kind = null): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM recycle_bin' . ($kind !== null ? ' WHERE kind = ?' : '') . ' ORDER BY removed_at DESC, bin_id',
        );
        $stmt->execute($kind !== null ? [$kind] : []);

        return array_map($this->entry(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @return array{binId:string,kind:string,name:string,removedAt:int,removedBy:string,texts:int,automations:int,ids:list<string>,rows:array<string,list<array<string,mixed>>>}|null */
    public function find(string $binId): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM recycle_bin WHERE bin_id = ?');
        $stmt->execute([$binId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $this->entry($row);
    }

    /** The entry holding this text or automation id, if any. */
    public function findHolding(string $id): ?array
    {
        foreach ($this->all() as $e) {
            if (in_array($id, $e['ids'], true)) {
                return $this->find($e['binId']);
            }
        }

        return null;
    }

    /** Every text and automation id in the bin. @return list<string> */
    public function heldIds(): array
    {
        return array_values(array_merge([], ...array_map(static fn (array $e): array => $e['ids'], $this->all())));
    }

    /**
     * Writes an entry's rows back and empties it. Refused, changing nothing,
     * if any of its ids is in use again.
     *
     * @return list<string>|string the ids put back, or why not
     */
    public function restore(string $binId): array|string
    {
        $entry = $this->find($binId);
        if ($entry === null) {
            return 'It is no longer in the recycle bin.';
        }
        foreach ($entry['rows'] as $table => $rows) {
            foreach ($rows as $row) {
                if ($this->rowOf($table, (string) ($row[self::TABLES[$table]] ?? '')) !== null) {
                    return 'Something with the same id exists again, so nothing was restored.';
                }
            }
        }
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            foreach ($entry['rows'] as $table => $rows) {
                $columns = $this->columnsOf($table);
                foreach ($rows as $row) {
                    $row = array_intersect_key($row, array_flip($columns));
                    $names = array_keys($row);
                    $pdo->prepare(sprintf(
                        'INSERT INTO %s (%s) VALUES (%s)',
                        $table,
                        implode(', ', $names),
                        implode(', ', array_fill(0, count($names), '?')),
                    ))->execute(array_values($row));
                }
            }
            $pdo->prepare('DELETE FROM recycle_bin WHERE bin_id = ?')->execute([$binId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return $entry['ids'];
    }

    public function forget(string $binId): bool
    {
        $stmt = $this->db->pdo->prepare('DELETE FROM recycle_bin WHERE bin_id = ?');
        $stmt->execute([$binId]);

        return $stmt->rowCount() > 0;
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return array_map(
            static fn (array $c): string => (string) $c['name'],
            $this->db->pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(\PDO::FETCH_ASSOC),
        );
    }

    /** @param array<string,mixed> $row */
    private function entry(array $row): array
    {
        $rows = json_decode((string) $row['rows_json'], true, 32, JSON_THROW_ON_ERROR);
        $ids = [];
        foreach ($rows as $table => $list) {
            foreach ($list as $r) {
                $ids[] = (string) ($r[self::TABLES[$table] ?? ''] ?? '');
            }
        }

        return [
            'binId' => (string) $row['bin_id'],
            'kind' => (string) $row['kind'],
            'name' => (string) $row['name'],
            'removedAt' => (int) $row['removed_at'],
            'removedBy' => (string) $row['removed_by'],
            'texts' => count($rows['sms_templates'] ?? []),
            'automations' => count($rows['automations'] ?? []),
            'ids' => $ids,
            'rows' => $rows,
        ];
    }
}
