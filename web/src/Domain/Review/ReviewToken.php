<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

/**
 * A review token (DATA_MODEL.md §4.6, CLAUDE.md §17.3).
 *
 * > **The raw token is never stored, never logged, and never leaves the send
 * > pipeline.** Only the hash lives here.
 *
 * This class has no field that could hold a raw token, which is the point: a
 * record that *could* carry the secret is a record that eventually will, in a
 * log line, a var_dump, or a database export.
 *
 * **Viewing does not consume; submitting does** (§17.3). A customer who opens
 * the link, loses signal, and opens it again has not used up their one chance to
 * correct an address - and treating that as an attack would punish exactly the
 * customer the form exists to help.
 */
final class ReviewToken
{
    public function __construct(
        public readonly string $tokenId,
        public readonly string $orderId,
        public readonly string $tokenHash,
        public readonly int $issuedAtMillis,
        public readonly int $expiresAtMillis,
        public ?int $usedAtMillis = null,
        public bool $revoked = false,
        public ?int $revokedAtMillis = null,
        public string $revokedReason = '',
        public int $viewCount = 0,
        public ?int $lastViewedAtMillis = null,
        public readonly string $correlationId = '',
    ) {
    }

    public function isExpiredAt(int $nowMillis): bool
    {
        return $nowMillis >= $this->expiresAtMillis;
    }

    public function isConsumed(): bool
    {
        return $this->usedAtMillis !== null;
    }

    /**
     * Whether this token may still be used, and if not, why.
     *
     * Order matters. Revocation is checked first because it is the one an
     * operator performs deliberately - a revoked token that also happens to
     * have expired should read as revoked, or the audit trail will not explain
     * why someone pressed the button.
     */
    public function validityAt(int $nowMillis, bool $forSubmission): TokenValidity
    {
        if ($this->expiresAtMillis <= $this->issuedAtMillis) {
            // A token that was never valid for any instant is a construction
            // bug, not an expiry. Fail closed and say so.
            return TokenValidity::MALFORMED;
        }
        if ($this->revoked) {
            return TokenValidity::REVOKED;
        }
        if ($this->isExpiredAt($nowMillis)) {
            return TokenValidity::EXPIRED;
        }
        // Single-use applies to the state-changing submission only.
        if ($forSubmission && $this->isConsumed()) {
            return TokenValidity::CONSUMED;
        }

        return TokenValidity::VALID;
    }

    public function recordView(int $nowMillis): void
    {
        $this->viewCount++;
        $this->lastViewedAtMillis = $nowMillis;
    }

    public function consume(int $nowMillis): void
    {
        if ($this->isConsumed()) {
            throw new \DomainException(sprintf('review token %s has already been used', $this->tokenId));
        }

        $this->usedAtMillis = $nowMillis;
    }

    public function revoke(int $nowMillis, string $reason): void
    {
        // Revoking an already-revoked token keeps the first reason: the second
        // caller did not cause the revocation and should not overwrite why it
        // happened.
        if ($this->revoked) {
            return;
        }

        $this->revoked = true;
        $this->revokedAtMillis = $nowMillis;
        $this->revokedReason = $reason;
    }

    /**
     * Safe to print. Names the token by id, never by value - there is no value
     * here to print.
     */
    public function describe(): string
    {
        return sprintf(
            '%s for %s (issued %d, expires %d, %s)',
            $this->tokenId,
            $this->orderId,
            $this->issuedAtMillis,
            $this->expiresAtMillis,
            $this->revoked ? 'revoked' : ($this->isConsumed() ? 'used' : 'live'),
        );
    }
}
