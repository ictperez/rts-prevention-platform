<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * A single-use enrolment code.
 *
 * **Only the hash is stored.** A leaked store must not yield a usable code -
 * the same reasoning that keeps review tokens hashed (CLAUDE.md §17.3), applied
 * to the credential that admits a device to the fleet.
 *
 * There is no field here for the plaintext, and no method that returns it.
 */
final class EnrolmentCode
{
    public function __construct(
        public readonly string $codeHash,
        public readonly string $businessId,
        public readonly string $label,
        public readonly string $registeredMsisdn,
        public readonly int $issuedAtMillis,
        public readonly int $expiresAtMillis,
        public ?int $usedAtMillis = null,
        public ?string $usedByDeviceId = null,
    ) {
    }

    public function isUsed(): bool
    {
        return $this->usedAtMillis !== null;
    }

    public function isExpired(int $nowMillis): bool
    {
        return $nowMillis >= $this->expiresAtMillis;
    }

    public function isRedeemable(int $nowMillis): bool
    {
        return !$this->isUsed() && !$this->isExpired($nowMillis);
    }

    public function redeem(string $deviceId, int $nowMillis): void
    {
        $this->usedAtMillis = $nowMillis;
        $this->usedByDeviceId = $deviceId;
    }
}
