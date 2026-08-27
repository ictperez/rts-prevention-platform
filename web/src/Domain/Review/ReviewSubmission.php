<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

/**
 * One form submission (DATA_MODEL.md §4.7).
 *
 * > IP and user agent are **hashed, not stored raw** - enough for abuse
 * > detection, not a tracking record.
 *
 * The submission records that something was asked for. It does **not** record
 * the change: the requested values live in `OrderChangeRequests`, because a
 * submission is evidence and a change request is work.
 */
final readonly class ReviewSubmission
{
    /** @param list<string> $requestIds the change requests this submission created */
    public function __construct(
        public string $submissionId,
        public string $orderId,
        public string $tokenId,
        public SubmissionAction $action,
        public int $submittedAtMillis,
        public string $ipHash = '',
        public string $userAgentHash = '',
        public string $correlationId = '',
        public array $requestIds = [],
    ) {
    }

    public function isConfirmation(): bool
    {
        return $this->action === SubmissionAction::CONFIRMED;
    }
}
