<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Repository\ReviewTokenRepository;
use Rts\Domain\Review\ReviewToken;
use Rts\Domain\Review\TokenHasher;
use Rts\Domain\Review\TokenMint;
use Rts\Domain\Review\TokenValidity;

/**
 * Minting and validating review tokens (CLAUDE.md §17.3).
 *
 * The raw token exists in exactly one place - the {@see TokenMint} this returns -
 * and for as long as the caller holds it. It is hashed on the way in, and every
 * lookup afterwards happens by hash. Nothing here accepts a raw token and
 * writes it anywhere, and nothing here logs one.
 *
 * **Viewing does not consume; submitting does.** A customer who opens the link,
 * loses signal on the jeepney, and opens it again has not used up their one
 * chance to fix an address.
 */
final class ReviewTokenService
{
    /** §17.3 wants this short. 48 hours covers a customer who reads the SMS the next evening. */
    public const DEFAULT_TTL_MILLIS = 48 * 60 * 60 * 1000;

    /** Per token, over its whole life. Enough for a flaky connection, not enough to farm. */
    public const MAX_VIEWS = 40;

    public function __construct(
        private readonly ReviewTokenRepository $tokens,
        private readonly TokenHasher $hasher = new TokenHasher(),
        private readonly int $ttlMillis = self::DEFAULT_TTL_MILLIS,
    ) {
    }

    /**
     * Mints a token for one order.
     *
     * Single-purpose and scoped to one order (§17.3): the record carries an
     * order id and there is no way to present it against a different one.
     */
    public function mint(string $orderId, int $nowMillis, string $correlationId = ''): TokenMint
    {
        $raw = $this->hasher->generate();

        $token = new ReviewToken(
            tokenId: 'rtk_' . bin2hex(random_bytes(8)),
            orderId: $orderId,
            tokenHash: $this->hasher->hash($raw),
            issuedAtMillis: $nowMillis,
            expiresAtMillis: $nowMillis + $this->ttlMillis,
            correlationId: $correlationId,
        );

        $this->tokens->save($token);

        return new TokenMint($raw, $token);
    }

    /**
     * Resolves a raw token, without consuming it.
     *
     * Returns the reason on failure so the caller can audit it - and the caller
     * shows the customer one generic sentence regardless (§17.3).
     *
     * @return array{0:?ReviewToken,1:TokenValidity}
     */
    public function resolve(string $rawToken, int $nowMillis, bool $forSubmission): array
    {
        // Shape first: a junk string is rejected without a query, so a flood of
        // guesses does not become a flood of database round trips.
        if (!$this->hasher->looksWellFormed($rawToken)) {
            return [null, TokenValidity::NOT_FOUND];
        }

        $token = $this->tokens->findByHash($this->hasher->hash($rawToken));
        if ($token === null) {
            return [null, TokenValidity::NOT_FOUND];
        }

        // Belt and braces: the row was found by its hash, so this can only
        // fail on a hash collision, but the constant-time comparison costs
        // nothing and removes the argument entirely.
        if (!$this->hasher->matches($rawToken, $token->tokenHash)) {
            return [null, TokenValidity::NOT_FOUND];
        }

        $validity = $token->validityAt($nowMillis, $forSubmission);

        if ($validity->isValid() && $token->viewCount >= self::MAX_VIEWS) {
            return [$token, TokenValidity::RATE_LIMITED];
        }

        return [$token, $validity];
    }

    /** Records that the page was opened. Never consumes. */
    public function recordView(ReviewToken $token, int $nowMillis): void
    {
        $token->recordView($nowMillis);
        $this->tokens->save($token);
    }

    /** Consumes the token. Called once, on a successful state-changing submission. */
    public function consume(ReviewToken $token, int $nowMillis): void
    {
        $token->consume($nowMillis);
        $this->tokens->save($token);
    }

    /**
     * Revokes every live token for an order.
     *
     * §17.3: revoked on order completion or cancellation. A link that could
     * still change a delivered parcel's address is a link that should not open.
     */
    public function revokeForOrder(string $orderId, int $nowMillis, string $reason): int
    {
        return $this->tokens->revokeAllForOrder($orderId, $nowMillis, $reason);
    }
}
