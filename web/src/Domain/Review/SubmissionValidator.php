<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

use Rts\Domain\Change\ChangeField;
use Rts\Domain\Order\PhoneNumber;

/**
 * Server-side validation of the customer form (CLAUDE.md §17.4, §19.3).
 *
 * Pure. Raw request data in, a decision out - it touches nothing and can change
 * nothing, so a validator bug cannot become a data change.
 *
 * **Everything is validated at the boundary against an explicit schema, and
 * rejected rather than coerced** (§19.3). Every length is bounded, because an
 * unbounded field is a denial-of-service and a storage surprise waiting to
 * happen, and because a customer's address is not 40kB long.
 *
 * The one place coercion *is* right: a phone number. `09171234567` and
 * `+63 917 123 4567` are the same number written by two people, and normalising
 * to E.164 is reading the input correctly rather than silently changing it.
 */
final class SubmissionValidator
{
    /** Bounds. Generous for a real Philippine address, hostile to a payload. */
    private const MAX_ADDRESS_LINE = 200;
    private const MAX_COMPONENT = 100;
    private const MAX_NAME = 120;
    private const MAX_ITEMS_NOTE = 500;
    private const MAX_NOTE = 1000;

    /**
     * @param array<string,mixed> $post the raw request body
     */
    public function validate(array $post): ValidationResult
    {
        $action = SubmissionAction::tryFrom(trim((string) ($post['action'] ?? '')));
        if ($action === null) {
            // Fail closed on an unknown action. Guessing which one was meant is
            // how a "confirm" becomes a "cancel".
            return ValidationResult::failed(['action' => 'Please choose confirm or request a change.']);
        }

        if ($action === SubmissionAction::CONFIRMED) {
            return ValidationResult::ok(new SubmissionInput(SubmissionAction::CONFIRMED));
        }

        $errors = [];
        $changes = [];

        foreach ([
            ChangeField::ADDRESS_LINE->value => self::MAX_ADDRESS_LINE,
            ChangeField::BARANGAY->value => self::MAX_COMPONENT,
            ChangeField::CITY_MUNICIPALITY->value => self::MAX_COMPONENT,
            ChangeField::PROVINCE->value => self::MAX_COMPONENT,
            ChangeField::RECIPIENT_NAME->value => self::MAX_NAME,
            ChangeField::ITEMS->value => self::MAX_ITEMS_NOTE,
        ] as $field => $maxLength) {
            $value = $this->clean($post[$field] ?? null);
            if ($value === '') {
                continue;
            }
            if (mb_strlen($value) > $maxLength) {
                $errors[$field] = sprintf('Please keep this under %d characters.', $maxLength);
                continue;
            }
            $changes[$field] = $value;
        }

        $phone = $this->clean($post[ChangeField::CONTACT_NUMBER->value] ?? null);
        if ($phone !== '') {
            $normalized = PhoneNumber::normalize($phone);
            if ($normalized === null) {
                $errors[ChangeField::CONTACT_NUMBER->value] =
                    'Please enter a Philippine mobile number, like 0917 123 4567.';
            } else {
                $changes[ChangeField::CONTACT_NUMBER->value] = $normalized;
            }
        }

        $note = $this->clean($post['note'] ?? null);
        if (mb_strlen($note) > self::MAX_NOTE) {
            $errors['note'] = sprintf('Please keep your note under %d characters.', self::MAX_NOTE);
            $note = '';
        }

        $cancellation = $this->isChecked($post['CANCELLATION'] ?? null);

        if ($errors === [] && $changes === [] && !$cancellation) {
            // A "request a change" submission that changes nothing is almost
            // always a customer who filled in the wrong box. Saying so is more
            // useful than creating an empty request nobody can action.
            $errors['form'] = 'Please tell us what needs to change, or choose "Everything is correct".';
        }

        if ($errors !== []) {
            return ValidationResult::failed($errors);
        }

        return ValidationResult::ok(new SubmissionInput(
            SubmissionAction::CORRECTION_REQUESTED,
            $changes,
            $cancellation,
            $note,
        ));
    }

    /**
     * Trims and strips control characters.
     *
     * Escaping for output happens at render time; this removes the bytes that
     * have no business in a stored value at all - nulls, and the control
     * characters that make a log line lie about what was submitted.
     */
    private function clean(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));
    }

    private function isChecked(mixed $value): bool
    {
        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'on', 'yes', 'true'], true);
    }
}
