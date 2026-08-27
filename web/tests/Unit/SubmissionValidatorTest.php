<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Review\SubmissionAction;
use Rts\Domain\Review\SubmissionValidator;

/**
 * Server-side validation of the customer form (CLAUDE.md §17.4, §19.3).
 *
 * Client-side validation is a convenience and never a control: the form is a
 * public endpoint and every request to it is assumed hostile.
 */
final class SubmissionValidatorTest extends TestCase
{
    private SubmissionValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new SubmissionValidator();
    }

    #[Test]
    public function a_confirmation_needs_nothing_else(): void
    {
        $result = $this->validator->validate(['action' => 'CONFIRMED']);

        self::assertTrue($result->isValid());
        self::assertSame(SubmissionAction::CONFIRMED, $result->input->action);
        self::assertFalse($result->input->hasChanges());
    }

    #[Test]
    public function a_correction_records_only_the_fields_that_were_filled_in(): void
    {
        $result = $this->validator->validate([
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::ADDRESS_LINE->value => '',
            ChangeField::PROVINCE->value => '   ',
        ]);

        self::assertTrue($result->isValid());
        self::assertSame([ChangeField::BARANGAY->value => 'San Antonio'], $result->input->changes);
    }

    #[Test]
    public function an_unknown_action_fails_closed(): void
    {
        // Guessing which was meant is how a "confirm" becomes a "cancel".
        foreach (['', 'DELETE', 'confirmed', 'CANCEL_EVERYTHING', '<script>'] as $action) {
            $result = $this->validator->validate(['action' => $action]);
            self::assertFalse($result->isValid(), sprintf('for %s', json_encode($action)));
            self::assertNotNull($result->errorFor('action'));
        }
    }

    #[Test]
    public function a_missing_action_fails_closed(): void
    {
        self::assertFalse($this->validator->validate([])->isValid());
    }

    #[Test]
    public function a_correction_that_changes_nothing_is_refused(): void
    {
        $result = $this->validator->validate(['action' => 'CORRECTION_REQUESTED']);

        self::assertFalse($result->isValid());
        self::assertNotNull($result->errorFor('form'));
    }

    #[Test]
    public function a_phone_number_is_normalized_to_e164(): void
    {
        foreach (['09171234567', '+63 917 123 4567', '639171234567', '0917-123-4567'] as $written) {
            $result = $this->validator->validate([
                'action' => 'CORRECTION_REQUESTED',
                ChangeField::CONTACT_NUMBER->value => $written,
            ]);

            self::assertTrue($result->isValid(), "for: $written");
            self::assertSame(
                '+639171234567',
                $result->input->changes[ChangeField::CONTACT_NUMBER->value],
                "for: $written",
            );
        }
    }

    #[Test]
    public function an_unreadable_phone_number_is_rejected_not_repaired(): void
    {
        foreach (['0917', 'not a number', '12345678901234', '+1 555 0100'] as $bad) {
            $result = $this->validator->validate([
                'action' => 'CORRECTION_REQUESTED',
                ChangeField::CONTACT_NUMBER->value => $bad,
            ]);

            self::assertFalse($result->isValid(), "for: $bad");
            self::assertNotNull($result->errorFor(ChangeField::CONTACT_NUMBER->value));
        }
    }

    #[Test]
    public function every_field_is_length_bounded(): void
    {
        // An unbounded field is a denial of service and a storage surprise, and
        // no real Philippine address is 40kB long.
        $result = $this->validator->validate([
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::ADDRESS_LINE->value => str_repeat('a', 5000),
        ]);

        self::assertFalse($result->isValid());
        self::assertNotNull($result->errorFor(ChangeField::ADDRESS_LINE->value));
    }

    #[Test]
    public function the_note_is_length_bounded(): void
    {
        $result = $this->validator->validate([
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
            'note' => str_repeat('x', 2000),
        ]);

        self::assertFalse($result->isValid());
        self::assertNotNull($result->errorFor('note'));
    }

    #[Test]
    public function control_characters_are_stripped(): void
    {
        $result = $this->validator->validate([
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => "San\x00 Anto\x07nio",
        ]);

        self::assertTrue($result->isValid());
        self::assertSame('San Antonio', $result->input->changes[ChangeField::BARANGAY->value]);
    }

    #[Test]
    public function markup_is_stored_as_text_and_never_interpreted(): void
    {
        // Storing it verbatim is correct: it is what the customer typed, and
        // escaping is the renderer's job. What must not happen is silent
        // rewriting that makes the stored value differ from the submission.
        $payload = '<script>alert(1)</script>';
        $result = $this->validator->validate([
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => $payload,
        ]);

        self::assertTrue($result->isValid());
        self::assertSame($payload, $result->input->changes[ChangeField::BARANGAY->value]);
    }

    #[Test]
    public function non_string_input_is_ignored_rather_than_coerced(): void
    {
        // A crafted request can send arrays where strings are expected.
        $result = $this->validator->validate([
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => ['nested' => 'array'],
            ChangeField::PROVINCE->value => 'Laguna',
        ]);

        self::assertTrue($result->isValid());
        self::assertArrayNotHasKey(ChangeField::BARANGAY->value, $result->input->changes);
        self::assertSame('Laguna', $result->input->changes[ChangeField::PROVINCE->value]);
    }

    #[Test]
    public function a_field_the_form_does_not_offer_is_ignored(): void
    {
        // A field the enum cannot name is a field the form cannot change.
        $result = $this->validator->validate([
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
            'cod_amount' => '1.00',
            'lifecycle_state' => 'DELIVERED',
            'risk_level' => 'NONE',
            'order_id' => 'ord_other',
        ]);

        self::assertTrue($result->isValid());
        self::assertSame([ChangeField::BARANGAY->value => 'San Antonio'], $result->input->changes);
    }

    #[Test]
    public function cancellation_is_recognised_from_a_checkbox(): void
    {
        foreach (['1', 'on', 'yes', 'true'] as $checked) {
            $result = $this->validator->validate([
                'action' => 'CORRECTION_REQUESTED',
                ChangeField::CANCELLATION->value => $checked,
            ]);

            self::assertTrue($result->isValid(), "for: $checked");
            self::assertTrue($result->input->cancellationRequested, "for: $checked");
            self::assertContains(ChangeField::CANCELLATION, $result->input->changedFields());
        }
    }

    #[Test]
    public function an_unchecked_cancellation_box_is_not_a_cancellation(): void
    {
        $result = $this->validator->validate([
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::CANCELLATION->value => '0',
        ]);

        self::assertTrue($result->isValid());
        self::assertFalse($result->input->cancellationRequested);
    }

    #[Test]
    public function validation_is_deterministic(): void
    {
        $post = [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
            ChangeField::CONTACT_NUMBER->value => '0917 123 4567',
        ];

        $first = $this->validator->validate($post);
        for ($i = 0; $i < 5; $i++) {
            $again = $this->validator->validate($post);
            self::assertSame($first->input->changes, $again->input->changes);
        }
    }

    #[Test]
    public function the_validator_holds_no_collaborators(): void
    {
        // Pure: raw request data in, a decision out. A validator that could
        // reach a repository could change something, and then a validation bug
        // would be a data bug.
        self::assertSame([], (new \ReflectionClass(SubmissionValidator::class))->getProperties());
    }
}
