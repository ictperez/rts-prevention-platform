<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * An access token.
 *
 * Opaque, random, short-lived and stored server-side so it can be revoked the
 * moment a device is suspended. **There is no permanent bearer credential
 * anywhere in this design** - the device's durable identity is a Keystore key
 * it cannot export, and everything else expires.
 */
final class AccessToken
{
    public function __construct(
        public readonly string $token,
        public readonly string $deviceId,
        public readonly int $issuedAtMillis,
        public readonly int $expiresAtMillis,
    ) {
    }

    public function isExpired(int $nowMillis): bool
    {
        return $nowMillis >= $this->expiresAtMillis;
    }
}
