<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Repository\ReviewSubmissionRepository;
use Rts\Domain\Review\ReviewSubmission;
use Rts\Domain\Review\SubmissionAction;

final class PdoReviewSubmissionRepository implements ReviewSubmissionRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(ReviewSubmission $s): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO order_review_submissions (
                submission_id, order_id, token_id, action, submitted_at,
                ip_hash, user_agent_hash, request_ids, correlation_id
             ) VALUES (?,?,?,?,?,?,?,?,?)
             ON CONFLICT(submission_id) DO NOTHING',
        )->execute([
            $s->submissionId,
            $s->orderId,
            $s->tokenId,
            $s->action->value,
            $s->submittedAtMillis,
            $s->ipHash,
            $s->userAgentHash,
            json_encode($s->requestIds),
            $s->correlationId !== '' ? $s->correlationId : null,
        ]);
    }

    public function forOrder(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_review_submissions WHERE order_id = ? ORDER BY submitted_at DESC',
        );
        $stmt->execute([$orderId]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function forToken(string $tokenId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_review_submissions WHERE token_id = ? ORDER BY submitted_at DESC',
        );
        $stmt->execute([$tokenId]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    public function hasSubmissionForOrder(string $orderId): bool
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT 1 FROM order_review_submissions WHERE order_id = ? LIMIT 1',
        );
        $stmt->execute([$orderId]);

        return $stmt->fetchColumn() !== false;
    }

    public function recent(int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM order_review_submissions ORDER BY submitted_at DESC LIMIT ?',
        );
        $stmt->execute([$limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): ReviewSubmission
    {
        $ids = json_decode((string) $row['request_ids'], true);

        return new ReviewSubmission(
            submissionId: (string) $row['submission_id'],
            orderId: (string) $row['order_id'],
            tokenId: (string) $row['token_id'],
            action: SubmissionAction::from((string) $row['action']),
            submittedAtMillis: (int) $row['submitted_at'],
            ipHash: (string) $row['ip_hash'],
            userAgentHash: (string) $row['user_agent_hash'],
            correlationId: (string) ($row['correlation_id'] ?? ''),
            requestIds: is_array($ids) ? array_map('strval', $ids) : [],
        );
    }
}
