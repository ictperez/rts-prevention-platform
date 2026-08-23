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
}
