<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Review\ReviewSubmission;

interface ReviewSubmissionRepository
{
    public function save(ReviewSubmission $submission): void;

    /** @return list<ReviewSubmission> newest first */
    public function forOrder(string $orderId): array;

    /** @return list<ReviewSubmission> */
    public function forToken(string $tokenId): array;

    /** Whether any submission exists for this order - the answer to "did they respond?" */
    public function hasSubmissionForOrder(string $orderId): bool;

    /** @return list<ReviewSubmission> newest first */
    public function recent(int $limit = 100): array;
}
