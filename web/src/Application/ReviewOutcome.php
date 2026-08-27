<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Review\CustomerOrderView;
use Rts\Domain\Review\ReviewToken;
use Rts\Domain\Review\TokenValidity;
use Rts\Domain\Review\ValidationResult;

/**
 * What happened when a customer opened or submitted the form.
 *
 * Carries the operator-facing reason **and** the single generic sentence the
 * customer sees. Keeping both on one object is what stops the two drifting
 * apart - the audit trail says "the token had been revoked" while the page says
 * only "this link is no longer valid".
 */
final readonly class ReviewOutcome
{
    /** @param list<string> $requestIds */
    private function __construct(
        public bool $accessGranted,
        public TokenValidity $validity,
        public ?CustomerOrderView $view = null,
        public ?ReviewToken $token = null,
        public ?ValidationResult $validation = null,
        public ?string $submissionId = null,
        public array $requestIds = [],
        public bool $submitted = false,
        public bool $confirmed = false,
    ) {
    }

    public static function denied(TokenValidity $validity): self
    {
        return new self(false, $validity);
    }

    public static function viewable(ReviewToken $token, CustomerOrderView $view): self
    {
        return new self(true, TokenValidity::VALID, $view, $token);
    }

    public static function invalidInput(
        ReviewToken $token,
        CustomerOrderView $view,
        ValidationResult $validation,
    ): self {
        return new self(true, TokenValidity::VALID, $view, $token, $validation);
    }

    /** @param list<string> $requestIds */
    public static function accepted(
        ReviewToken $token,
        CustomerOrderView $view,
        string $submissionId,
        array $requestIds,
        bool $confirmed,
    ): self {
        return new self(true, TokenValidity::VALID, $view, $token, null, $submissionId, $requestIds, true, $confirmed);
    }

    public function customerMessage(): string
    {
        return $this->validity->customerMessage();
    }

    public function hasValidationErrors(): bool
    {
        return $this->validation !== null && !$this->validation->isValid();
    }
}
