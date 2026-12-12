<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Repository\StaffRepository;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Staff\StaffSession;
use Rts\Domain\Staff\StaffUser;

final class PdoStaffRepository implements StaffRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(StaffUser $user): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO staff_users (staff_id, email, password_hash, role, active, created_at, last_login_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(staff_id) DO UPDATE SET
                password_hash = excluded.password_hash,
                role = excluded.role,
                active = excluded.active',
        )->execute([
            $user->staffId,
            strtolower($user->email),
            $user->passwordHash,
            $user->role->value,
            $user->active ? 1 : 0,
            $user->createdAtMillis,
            $user->lastLoginAtMillis,
        ]);
    }

    public function find(string $staffId): ?StaffUser
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM staff_users WHERE staff_id = ?');
        $stmt->execute([$staffId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function findByEmail(string $email): ?StaffUser
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM staff_users WHERE email = ?');
        $stmt->execute([strtolower(trim($email))]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function all(): array
    {
        return array_map(
            $this->hydrate(...),
            $this->db->pdo->query('SELECT * FROM staff_users ORDER BY email')->fetchAll(),
        );
    }

    public function markLogin(string $staffId, int $atMillis): void
    {
        $this->db->pdo->prepare('UPDATE staff_users SET last_login_at = ? WHERE staff_id = ?')
            ->execute([$atMillis, $staffId]);
    }

    public function saveSession(StaffSession $session): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO staff_sessions (session_hash, staff_id, csrf_token, created_at, expires_at, revoked_at)
             VALUES (?, ?, ?, ?, ?, ?)',
        )->execute([
            $session->sessionHash,
            $session->staffId,
            $session->csrfToken,
            $session->createdAtMillis,
            $session->expiresAtMillis,
            $session->revokedAtMillis,
        ]);
    }

    public function findSession(string $sessionHash): ?StaffSession
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM staff_sessions WHERE session_hash = ?');
        $stmt->execute([$sessionHash]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return new StaffSession(
            (string) $row['session_hash'],
            (string) $row['staff_id'],
            (string) $row['csrf_token'],
            (int) $row['created_at'],
            (int) $row['expires_at'],
            $row['revoked_at'] === null ? null : (int) $row['revoked_at'],
        );
    }

    public function revokeSession(string $sessionHash, int $atMillis): void
    {
        $this->db->pdo->prepare(
            'UPDATE staff_sessions SET revoked_at = ? WHERE session_hash = ? AND revoked_at IS NULL',
        )->execute([$atMillis, $sessionHash]);
    }

    public function revokeSessionsFor(string $staffId, int $atMillis): void
    {
        $this->db->pdo->prepare(
            'UPDATE staff_sessions SET revoked_at = ? WHERE staff_id = ? AND revoked_at IS NULL',
        )->execute([$atMillis, $staffId]);
    }

    public function recordLoginAttempt(string $emailHash, string $ipHash, bool $succeeded, int $atMillis): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO staff_login_attempts (attempt_id, email_hash, ip_hash, succeeded, attempted_at)
             VALUES (?, ?, ?, ?, ?)',
        )->execute(['att_' . bin2hex(random_bytes(10)), $emailHash, $ipHash, $succeeded ? 1 : 0, $atMillis]);
    }

    /** @return array{email:int,ip:int} */
    public function failedAttemptsSince(string $emailHash, string $ipHash, int $sinceMillis): array
    {
        $count = function (string $column, string $value) use ($sinceMillis): int {
            $stmt = $this->db->pdo->prepare(
                "SELECT COUNT(*) AS n FROM staff_login_attempts
                 WHERE $column = ? AND succeeded = 0 AND attempted_at >= ?",
            );
            $stmt->execute([$value, $sinceMillis]);

            return (int) ($stmt->fetch()['n'] ?? 0);
        };

        return ['email' => $count('email_hash', $emailHash), 'ip' => $count('ip_hash', $ipHash)];
    }

    private function hydrate(array $row): StaffUser
    {
        return new StaffUser(
            (string) $row['staff_id'],
            (string) $row['email'],
            (string) $row['password_hash'],
            StaffRole::from((string) $row['role']),
            (int) $row['active'] === 1,
            (int) $row['created_at'],
            $row['last_login_at'] === null ? null : (int) $row['last_login_at'],
        );
    }
}
