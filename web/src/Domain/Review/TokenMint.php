<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

/**
 * A freshly minted token: the secret, and the record that outlives it.
 *
 * The **only** object in the platform that holds a raw token, and it exists for
 * one statement's worth of time - long enough to be interpolated into a URL and
 * then dropped. Nothing stores it, and `ReviewToken` has nowhere to put it.
 *
 * It deliberately has no `__toString`, no `jsonSerialize` and no `toArray`: the
 * ways a secret ends up in a log are almost always a helper that made printing
 * an object convenient.
 */
final readonly class TokenMint
{
    public function __construct(
        public string $rawToken,
        public ReviewToken $record,
    ) {
    }

    /**
     * The customer-facing URL.
     *
     * The token is in the path rather than a query string: query strings are
     * more likely to be logged verbatim by intermediaries, and §17.3 already
     * treats a URL-borne token as leakable.
     */
    public function url(string $baseUrl): string
    {
        return rtrim($baseUrl, '/') . '/review/' . $this->rawToken;
    }

    /** @codeCoverageIgnore guards against the secret reaching a debug dump */
    public function __debugInfo(): array
    {
        return ['rawToken' => '[redacted]', 'record' => $this->record->describe()];
    }
}
