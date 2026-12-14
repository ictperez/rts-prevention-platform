<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Staff\StaffUser;
use Rts\Infrastructure\Persistence\Database;

/**
 * Who did what on the operator screens (CLAUDE.md §13.3.8, §19.6).
 *
 * Append-only: there is no method that edits or deletes a row. The detail is
 * written by the platform, never copied from a customer's message, and never
 * holds a phone number or an address.
 */
final class StaffAuditLog
{
    public function __construct(private readonly Database $db)
    {
    }

    public function record(StaffUser $actor, string $action, string $resourceType, string $resourceId, string $detail, int $atMillis): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO staff_audit (at, staff_id, staff_email, action, resource_type, resource_id, detail)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
        )->execute([
            $atMillis,
            $actor->staffId,
            $actor->email,
            $action,
            $resourceType,
            mb_substr($resourceId, 0, 120),
            mb_substr($detail, 0, 300),
        ]);
    }

    /** @return list<array{at:int,email:string,detail:string}> */
    public function recentForAction(string $action, int $limit = 20): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT at, staff_email, detail FROM staff_audit WHERE action = ? ORDER BY at DESC, audit_id DESC LIMIT ?',
        );
        $stmt->execute([$action, $limit]);

        return array_map(static fn (array $r): array => [
            'at' => (int) $r['at'],
            'email' => (string) $r['staff_email'],
            'detail' => (string) $r['detail'],
        ], $stmt->fetchAll());
    }

    /** @return list<array{at:int,email:string,action:string,resource_type:string,resource_id:string,detail:string}> */
    public function recent(int $limit = 200, ?string $resourceId = null): array
    {
        $sql = 'SELECT at, staff_email, action, resource_type, resource_id, detail FROM staff_audit';
        $args = [];
        if ($resourceId !== null) {
            $sql .= ' WHERE resource_id = ?';
            $args[] = $resourceId;
        }
        $sql .= ' ORDER BY at DESC, audit_id DESC LIMIT ?';
        $args[] = $limit;
        $stmt = $this->db->pdo->prepare($sql);
        $stmt->execute($args);

        return array_map(static fn (array $r): array => [
            'at' => (int) $r['at'],
            'email' => (string) $r['staff_email'],
            'action' => (string) $r['action'],
            'resource_type' => (string) $r['resource_type'],
            'resource_id' => (string) $r['resource_id'],
            'detail' => (string) $r['detail'],
        ], $stmt->fetchAll());
    }
}
