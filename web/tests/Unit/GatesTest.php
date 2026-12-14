<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\Gates;

/**
 * The safety gates - the tests CLAUDE.md §20.3 marks mandatory.
 *
 * These protect §3. They must fail loudly, because the thing on the other side
 * of a gate is a real message to a real customer.
 */
final class GatesTest extends TestCase
{
    #[Test]
    public function the_default_configuration_sends_nothing(): void
    {
        $gates = Gates::fromEnvironment([]);

        self::assertFalse($gates->smsAllowSend);
        self::assertFalse($gates->pancakeAllowWrites);
        self::assertFalse($gates->pancakeAllowReads, 'not even reading Pancake by default');
        self::assertFalse($gates->jntAllowBooking);
        self::assertFalse($gates->aiAllowActions);
        self::assertTrue($gates->dryRun);
        self::assertTrue($gates->safeMode);
        self::assertNotNull($gates->blocksSending());
    }

    #[Test]
    public function a_gate_opens_only_for_the_exact_string_true(): void
    {
        // "yes", "1", "TRUE" and a typo must all leave the gate shut. A flag
        // read as `!== 'false'` would open on every one of them.
        foreach (['1', 'yes', 'TRUE', 'True', 'on', '', ' true', 'true ', 'flase'] as $value) {
            $gates = Gates::fromEnvironment(['SMS_ALLOW_SEND' => $value]);
            self::assertFalse($gates->smsAllowSend, "SMS_ALLOW_SEND opened for '$value'");
        }

        self::assertTrue(Gates::fromEnvironment(['SMS_ALLOW_SEND' => 'true'])->smsAllowSend);

        foreach (['1', 'yes', 'TRUE', ''] as $value) {
            self::assertFalse(Gates::fromEnvironment(['PANCAKE_ALLOW_READS' => $value])->pancakeAllowReads);
        }
        self::assertTrue(Gates::fromEnvironment(['PANCAKE_ALLOW_READS' => 'true'])->pancakeAllowReads);
        self::assertFalse(
            Gates::fromEnvironment(['PANCAKE_ALLOW_READS' => 'true'])->pancakeAllowWrites,
            'opening reads never opens writes',
        );
    }

    #[Test]
    public function a_missing_or_unparseable_flag_keeps_the_safe_value(): void
    {
        self::assertTrue(Gates::fromEnvironment(['DRY_RUN' => 'maybe'])->dryRun);
        self::assertTrue(Gates::fromEnvironment(['SAFE_MODE' => ''])->safeMode);
        self::assertTrue(Gates::fromEnvironment([])->dryRun);
    }

    #[Test]
    public function dry_run_and_safe_mode_turn_off_only_when_explicitly_false(): void
    {
        self::assertFalse(Gates::fromEnvironment(['DRY_RUN' => 'false'])->dryRun);
        self::assertFalse(Gates::fromEnvironment(['SAFE_MODE' => 'false'])->safeMode);
    }

    #[Test]
    public function the_blocking_reason_explains_what_happened_to_the_message(): void
    {
        $reason = Gates::allClosed()->blocksSending();

        self::assertNotNull($reason);
        self::assertStringContainsString('outbox', $reason);
        self::assertNull(Gates::withSmsSendingOpenForTests()->blocksSending());
    }

    #[Test]
    public function opening_the_gate_alone_reaches_nobody(): void
    {
        // The first live configuration: sending switched on, no allowlist.
        // That must reach no one - not "everyone", which is what an absent
        // scope would mean if the check failed open.
        $gates = Gates::fromEnvironment(['SMS_ALLOW_SEND' => 'true']);

        self::assertNotNull($gates->blocksSending('+639000000101'));
        self::assertStringContainsString('SMS_RECIPIENT_ALLOWLIST', (string) $gates->blocksSending('+639000000101'));
    }

    #[Test]
    public function an_open_gate_reaches_only_allowlisted_staff_numbers(): void
    {
        $gates = Gates::fromEnvironment([
            'SMS_ALLOW_SEND' => 'true',
            'SMS_RECIPIENT_ALLOWLIST' => '0900 000 0901, +639000000902',
        ]);

        self::assertNull($gates->blocksSending('+639000000901'), 'local format is normalized');
        self::assertNull($gates->blocksSending('+639000000902'));
        self::assertNotNull($gates->blocksSending('+639000000101'), 'a customer is not on the list');
        self::assertNotNull($gates->blocksSending(null), 'an unnamed recipient is refused');
    }

    #[Test]
    public function the_allowlist_does_not_open_a_closed_gate(): void
    {
        $gates = Gates::fromEnvironment(['SMS_RECIPIENT_ALLOWLIST' => '+639000000901']);

        self::assertNotNull($gates->blocksSending('+639000000901'));
    }

    #[Test]
    public function only_the_exact_scope_value_widens_sending_to_customers(): void
    {
        foreach (['', 'all', 'ALL', 'all_customers', 'ALL_CUSTOMERS ', 'true', 'ALLOWLIST'] as $value) {
            $gates = Gates::fromEnvironment(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_SCOPE' => $value]);
            self::assertNotNull($gates->blocksSending('+639000000101'), "scope '$value' must not widen sending");
        }

        $wide = Gates::fromEnvironment(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_SCOPE' => 'ALL_CUSTOMERS']);
        self::assertNull($wide->blocksSending('+639000000101'));
    }

    #[Test]
    public function unreadable_allowlist_entries_are_dropped_not_repaired(): void
    {
        self::assertSame(
            ['+639000000901'],
            Gates::parseAllowlist('12345, +1 415 555 0100, , 09000000901, 09000000901'),
        );
    }

    #[Test]
    public function the_scope_summary_never_shows_a_full_number(): void
    {
        $gates = Gates::fromEnvironment(['SMS_RECIPIENT_ALLOWLIST' => '+639000000901']);

        self::assertStringNotContainsString('+639000000901', $gates->recipientScopeSummary());
        self::assertStringContainsString('0901', $gates->recipientScopeSummary());
        self::assertStringContainsString('reaches nobody', Gates::allClosed()->recipientScopeSummary());
    }
}
