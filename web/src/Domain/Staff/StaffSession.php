<?php

declare(strict_types=1);

namespace Rts\Domain\Staff;

/**
 * A signed-in browser.
 *
 * Identified at rest by the **hash** of the cookie value, the same rule as
 * review tokens (§17.3): a copy of this table does not let anyone sign in.
 * The CSRF token is per session and accompanies every state-changing form.
 */
final readonly class StaffSession
{
    public function __construct(
        public string $sessionHash,
        public string $staffId,
        public string $csrfToken,
        public int $createdAtMillis,
        public int $expiresAtMillis,
        public ?int $revokedAtMillis = null,
    ) {
    }

    public function isLiveAt(int $nowMillis): bool
    {
        return $this->revokedAtMillis === null && $nowMillis < $this->expiresAtMillis;
    }
}
