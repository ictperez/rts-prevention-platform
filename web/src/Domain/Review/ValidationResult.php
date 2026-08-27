<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

/**
 * Validated input, or the reasons it was refused.
 *
 * Errors are keyed by field so the form can put each message next to the input
 * it belongs to - a customer on a phone, on mobile data, told only "invalid
 * submission" will abandon the correction, and an abandoned correction is a
 * parcel that ships to the wrong address.
 */
final readonly class ValidationResult
{
    /** @param array<string,string> $errors field => message */
    private function __construct(
        public ?SubmissionInput $input,
        public array $errors,
    ) {
    }

    public static function ok(SubmissionInput $input): self
    {
        return new self($input, []);
    }

    /** @param array<string,string> $errors */
    public static function failed(array $errors): self
    {
        return new self(null, $errors);
    }

    public function isValid(): bool
    {
        return $this->input !== null && $this->errors === [];
    }

    public function errorFor(string $field): ?string
    {
        return $this->errors[$field] ?? null;
    }
}
