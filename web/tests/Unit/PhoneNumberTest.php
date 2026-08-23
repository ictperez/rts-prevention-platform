<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Order\PhoneNumber;

/**
 * The one checkable rule about a number: +63 then ten digits starting with 9.
 */
final class PhoneNumberTest extends TestCase
{
    #[Test]
    public function it_normalizes_the_forms_a_philippine_order_actually_arrives_in(): void
    {
        foreach ([
            '+639000000101',
            '639000000101',
            '09000000101',
            '9000000101',
            '0900 000 0101',
            '+63 900-000-0101',
        ] as $input) {
            self::assertSame('+639000000101', PhoneNumber::normalize($input), $input);
        }
    }

    #[Test]
    public function it_returns_null_rather_than_repairing_something_unreadable(): void
    {
        // A number invented to make a record look complete is a message sent to
        // a stranger.
        foreach ([null, '', 'not a number', '12345', '+1 555 0100', '+6390000001010', '+638000000101'] as $input) {
            self::assertNull(PhoneNumber::normalize($input), var_export($input, true));
        }
    }

    #[Test]
    public function validation_accepts_only_well_formed_ph_mobile_numbers(): void
    {
        self::assertTrue(PhoneNumber::isValid('+639000000101'));

        foreach ([
            null,
            '',
            '+63000000101',      // does not start with 9 after the country code
            '+6390000001',       // too short
            '+63900000010101',   // too long
            '09000000101',       // not normalized
            '+639O00000101',     // letter O
        ] as $bad) {
            self::assertFalse(PhoneNumber::isValid($bad), var_export($bad, true));
        }
    }

    #[Test]
    public function masking_never_reveals_the_full_number(): void
    {
        $masked = PhoneNumber::mask('+639000000101');

        self::assertStringNotContainsString('9000000', $masked);
        self::assertStringEndsWith('0101', $masked);
        self::assertSame('no number', PhoneNumber::mask(null));
    }

    #[Test]
    public function a_well_formed_number_is_not_a_claim_that_it_is_reachable(): void
    {
        // The point of the two-route INVALID_PHONE rule: format is what we can
        // check, reachability is what a delivery receipt answers.
        self::assertTrue(PhoneNumber::isValid('+639999999999'));
    }
}
