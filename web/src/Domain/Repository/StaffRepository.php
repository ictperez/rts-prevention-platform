<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Staff\StaffSession;
use Rts\Domain\Staff\StaffUser;

interface StaffRepository
{
    public function save(StaffUser $user): void;

    public function find(string $staffId): ?StaffUser;

    /** Emails are compared lower-cased; callers pass them as typed. */
    public function findByEmail(string $email): ?StaffUser;

    /** @return list<StaffUser> */
    public function all(): array;

    public function markLogin(string $staffId, int $atMillis): void;

    public function saveSession(StaffSession $session): void;

    public function findSession(string $sessionHash): ?StaffSession;

    public function revokeSession(string $sessionHash, int $atMillis): void;

    public function revokeSessionsFor(string $staffId, int $atMillis): void;

    /**
     * One sign-in attempt. Identities are stored **hashed** - this table is a
     * rate-limit counter and an audit trail, not a list of who tried what.
     */
    public function recordLoginAttempt(string $emailHash, string $ipHash, bool $succeeded, int $atMillis): void;

    /** Failed attempts since a moment, by email hash and by address hash. */
    public function failedAttemptsSince(string $emailHash, string $ipHash, int $sinceMillis): array;
}
