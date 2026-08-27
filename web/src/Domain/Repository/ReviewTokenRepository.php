<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Review\ReviewToken;

/**
 * Review tokens (DATA_MODEL.md §4.6).
 *
 * Note what is missing: there is **no method that takes a raw token**. The
 * caller hashes first and looks up by hash, so the secret never crosses this
 * boundary and cannot end up in a query log.
 */
interface ReviewTokenRepository
{
    public function save(ReviewToken $token): void;

    public function findByHash(string $tokenHash): ?ReviewToken;

    public function find(string $tokenId): ?ReviewToken;

    /** @return list<ReviewToken> newest first */
    public function forOrder(string $orderId): array;

    /**
     * Revokes every live token for an order.
     *
     * Called when an order completes or is cancelled (§17.3): a link that can
     * still change a delivered parcel's address is a link that should not open.
     *
     * @return int how many were revoked
     */
    public function revokeAllForOrder(string $orderId, int $nowMillis, string $reason): int;

    /** @return list<ReviewToken> */
    public function all(int $limit = 200): array;
}
