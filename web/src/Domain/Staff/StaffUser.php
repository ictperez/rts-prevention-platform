<?php

declare(strict_types=1);

namespace Rts\Domain\Staff;

/**
 * A person who may sign in to the operator screens.
 *
 * Only a password **hash** is held (PHP's `password_hash`, bcrypt or better).
 * There is no field a plain password could be written to.
 */
final readonly class StaffUser
{
    public function __construct(
        public string $staffId,
        public string $email,
        public string $passwordHash,
        public StaffRole $role,
        public bool $active,
        public int $createdAtMillis,
        public ?int $lastLoginAtMillis = null,
    ) {
    }

    public function withPasswordHash(string $hash): self
    {
        return new self($this->staffId, $this->email, $hash, $this->role, $this->active, $this->createdAtMillis, $this->lastLoginAtMillis);
    }

    public function withActive(bool $active): self
    {
        return new self($this->staffId, $this->email, $this->passwordHash, $this->role, $active, $this->createdAtMillis, $this->lastLoginAtMillis);
    }
}
