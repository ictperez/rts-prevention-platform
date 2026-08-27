<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/** A challenge nonce. Single-use, short-lived, bound to one device. */
final class AuthNonce
{
    public function __construct(
        public readonly string $nonce,
        public readonly string $deviceId,
        public readonly int $issuedAtMillis,
        public readonly int $expiresAtMillis,
        public ?int $consumedAtMillis = null,
    ) {
    }

    public function isConsumed(): bool
    {
        return $this->consumedAtMillis !== null;
    }

    public function isExpired(int $nowMillis): bool
    {
        return $nowMillis >= $this->expiresAtMillis;
    }

    public function isUsable(string $deviceId, int $nowMillis): bool
    {
        return $this->deviceId === $deviceId && !$this->isConsumed() && !$this->isExpired($nowMillis);
    }
}
