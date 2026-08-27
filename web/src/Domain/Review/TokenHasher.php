<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

/**
 * Generates and hashes review tokens (CLAUDE.md §17.3).
 *
 * **Opaque, high-entropy, single-purpose, scoped to one order.** 32 bytes from
 * the CSPRNG, base64url-encoded without padding - 256 bits, unguessable, and
 * URL-safe without escaping.
 *
 * The hash is plain SHA-256, not a password hash, and that is the right choice
 * here rather than a shortcut: a password hash is slow on purpose to survive an
 * offline attack on a *low-entropy* secret. A 256-bit random token has no
 * dictionary to attack, so the slowness would buy nothing and would cost a
 * deliberate delay on the one page a customer with bad mobile data has to load.
 */
final class TokenHasher
{
    public const TOKEN_BYTES = 32;

    /** Base64url of 32 bytes, unpadded. */
    public const TOKEN_LENGTH = 43;

    /**
     * @throws \Random\RandomException if the platform has no usable CSPRNG - in
     *         which case minting must fail loudly rather than fall back to
     *         something predictable
     */
    public function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
    }

    public function hash(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    /**
     * Whether a candidate matches a stored hash.
     *
     * `hash_equals` rather than `===`. The compared values are already hashes,
     * so a timing leak would reveal little - but "little" is an argument, and
     * the constant-time comparison costs nothing.
     */
    public function matches(string $rawToken, string $storedHash): bool
    {
        return hash_equals($storedHash, $this->hash($rawToken));
    }

    /**
     * Cheap shape check before any lookup.
     *
     * Rejects obviously wrong input without touching the database, which keeps
     * a flood of junk requests from becoming a flood of queries.
     */
    public function looksWellFormed(string $rawToken): bool
    {
        return strlen($rawToken) === self::TOKEN_LENGTH
            && preg_match('/^[A-Za-z0-9_-]+$/', $rawToken) === 1;
    }
}
