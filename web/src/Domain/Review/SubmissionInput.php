<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

use Rts\Domain\Change\ChangeField;

/**
 * A validated form submission.
 *
 * Built only by {@see SubmissionValidator}. Nothing else may construct one with
 * unchecked values, which is what makes "server-side validation of everything"
 * (§17.4) a property rather than a habit - client-side validation is a
 * convenience and never a control.
 */
final readonly class SubmissionInput
{
    /** @param array<string,string> $changes field value => proposed value */
    public function __construct(
        public SubmissionAction $action,
        public array $changes = [],
        public bool $cancellationRequested = false,
        public string $note = '',
    ) {
    }

    /** @return list<ChangeField> */
    public function changedFields(): array
    {
        $fields = [];
        foreach (array_keys($this->changes) as $name) {
            $field = ChangeField::parse($name);
            if ($field !== null) {
                $fields[] = $field;
            }
        }
        if ($this->cancellationRequested) {
            $fields[] = ChangeField::CANCELLATION;
        }

        return $fields;
    }

    public function hasChanges(): bool
    {
        return $this->changes !== [] || $this->cancellationRequested;
    }
}
