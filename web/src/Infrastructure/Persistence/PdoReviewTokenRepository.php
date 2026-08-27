<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Repository\ReviewTokenRepository;
use Rts\Domain\Review\ReviewToken;

final class PdoReviewTokenRepository implements ReviewTokenRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(ReviewToken $t): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO order_review_tokens (
                token_id, order_id, token_hash, issued_at, expires_at, used_at,
                revoked, revoked_at, revoked_reason, view_count, last_viewed_at, correlation_id
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(token_id) DO UPDATE SET
                used_at = excluded.used_at,
                revoked = excluded.revoked,
                revoked_at = excluded.revoked_at,
                revoked_reason = excluded.revoked_reason,
                view_count = excluded.view_count,
                last_viewed_at = excluded.last_viewed_at',
        )->execute([
            $t->tokenId,
            $t->orderId,
            $t->tokenHash,
            $t->issuedAtMillis,
            $t->expiresAtMillis,
            $t->usedAtMillis,
            $t->revoked ? 1 : 0,
            $t->revokedAtMillis,
            $t->revokedReason,
            $t->viewCount,
            $t->lastViewedAtMillis,
            $t->correlationId !== '' ? $t->correlationId : null,
        ]);
    }

    public function findByHash(string $tokenHash): ?ReviewToken
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM order_review_tokens WHERE token_hash = ?');
        $stmt->execute([$tokenHash]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function find(string $tokenId): ?ReviewToken
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM order_review_tokens WHERE token_id = ?');
        $stmt->execute([$tokenId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function forOrder(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_review_tokens WHERE order_id = ? ORDER BY issued_at DESC',
        );
        $stmt->execute([$orderId]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function revokeAllForOrder(string $orderId, int $nowMillis, string $reason): int
    {
        $revoked = 0;
        foreach ($this->forOrder($orderId) as $token) {
            if ($token->revoked) {
                continue;
            }
            $token->revoke($nowMillis, $reason);
            $this->save($token);
            $revoked++;
        }

        return $revoked;
    }

    public function all(int $limit = 200): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM order_review_tokens ORDER BY issued_at DESC LIMIT ?');
        $stmt->execute([$limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): ReviewToken
    {
        return new ReviewToken(
            tokenId: (string) $row['token_id'],
            orderId: (string) $row['order_id'],
            tokenHash: (string) $row['token_hash'],
            issuedAtMillis: (int) $row['issued_at'],
            expiresAtMillis: (int) $row['expires_at'],
            usedAtMillis: $row['used_at'] !== null ? (int) $row['used_at'] : null,
            revoked: (int) $row['revoked'] === 1,
            revokedAtMillis: $row['revoked_at'] !== null ? (int) $row['revoked_at'] : null,
            revokedReason: (string) $row['revoked_reason'],
            viewCount: (int) $row['view_count'],
            lastViewedAtMillis: $row['last_viewed_at'] !== null ? (int) $row['last_viewed_at'] : null,
            correlationId: (string) ($row['correlation_id'] ?? ''),
        );
    }
}
