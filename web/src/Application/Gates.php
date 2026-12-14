<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Order\PhoneNumber;

/**
 * The default-off safety gates (CLAUDE.md §3.2).
 *
 * Every one **fails closed**. A flag that is missing, empty, or says anything
 * other than exactly "true" is treated as the safe value and the side effect is
 * refused. There is deliberately no `!== 'false'` anywhere here: that idiom
 * turns a typo into an open gate, which is precisely the failure mode these
 * flags exist to prevent.
 */
final readonly class Gates
{
    /**
     * The only value of `SMS_RECIPIENT_SCOPE` that lets an open gate reach
     * customers. Anything else - absent, empty, misspelled - keeps sending
     * confined to the allowlist.
     */
    public const SCOPE_ALL_CUSTOMERS = 'ALL_CUSTOMERS';
    public const SCOPE_ALLOWLIST = 'ALLOWLIST';

    /**
     * @param list<string> $recipientAllowlist E.164 numbers an open gate may
     *        reach while the scope is the allowlist: staff phones, never
     *        customers
     */
    private function __construct(
        public bool $dryRun,
        public bool $safeMode,
        public bool $smsAllowSend,
        public bool $pancakeAllowWrites,
        public bool $jntAllowBooking,
        public bool $aiAllowActions,
        public bool $smsToAllCustomers = false,
        public array $recipientAllowlist = [],
        public bool $pancakeAllowReads = false,
    ) {
    }

    public static function fromEnvironment(?array $env = null): self
    {
        $env ??= $_ENV + $_SERVER + getenv();

        return new self(
            // DRY_RUN and SAFE_MODE default to ON: absent configuration must
            // mean "simulate", never "act".
            dryRun: self::isOff($env, 'DRY_RUN') === false,
            safeMode: self::isOff($env, 'SAFE_MODE') === false,
            smsAllowSend: self::isOn($env, 'SMS_ALLOW_SEND'),
            pancakeAllowWrites: self::isOn($env, 'PANCAKE_ALLOW_WRITES'),
            jntAllowBooking: self::isOn($env, 'JNT_ALLOW_BOOKING'),
            aiAllowActions: self::isOn($env, 'AI_ALLOW_ACTIONS'),
            // Opening SMS_ALLOW_SEND is not enough to reach a customer. The
            // first live sends go to staff phones only, and widening that is a
            // second, separate, deliberate act - not a side effect of the first.
            smsToAllCustomers: ($env['SMS_RECIPIENT_SCOPE'] ?? null) === self::SCOPE_ALL_CUSTOMERS,
            recipientAllowlist: self::parseAllowlist((string) ($env['SMS_RECIPIENT_ALLOWLIST'] ?? '')),
            // Reading the owner's live Pancake shop is a connection to a
            // production service (§3.1.1), so it has its own switch, closed by
            // default, separate from the one that would let us change orders.
            pancakeAllowReads: self::isOn($env, 'PANCAKE_ALLOW_READS'),
        );
    }

    /**
     * Comma-separated numbers, normalized to E.164.
     *
     * An entry that cannot be read as a PH mobile number is **dropped, not
     * repaired** - a guessed number on a list of people we may message is a
     * message to a stranger.
     *
     * @return list<string>
     */
    public static function parseAllowlist(string $raw): array
    {
        $numbers = [];
        foreach (explode(',', $raw) as $entry) {
            $e164 = PhoneNumber::normalize(trim($entry));
            if ($e164 !== null && PhoneNumber::isValid($e164)) {
                $numbers[$e164] = true;
            }
        }

        return array_keys($numbers);
    }

    /** Everything closed. What a test starts from, and what production starts from. */
    public static function allClosed(): self
    {
        return new self(true, true, false, false, false, false);
    }

    /**
     * Opens SMS sending. **Tests only** - there is no product path to this.
     *
     * Even then the fake transport is what receives the message, so "open" here
     * means "the pipeline ran to completion", not "an SMS existed".
     */
    public static function withSmsSendingOpenForTests(): self
    {
        return new self(true, true, true, false, false, false, true);
    }

    /**
     * Opens SMS sending to the listed numbers only. **Tests only.** The shape
     * the first live tests run in: the gate open, the scope the allowlist.
     *
     * @param list<string> $allowlist
     */
    public static function withSmsSendingOpenToAllowlistForTests(array $allowlist): self
    {
        return new self(true, true, true, false, false, false, false, self::parseAllowlist(implode(',', $allowlist)));
    }

    /** Pancake reads open, everything else closed. **Tests only.** */
    public static function withPancakeReadsOpenForTests(): self
    {
        return new self(true, true, false, false, false, false, false, [], true);
    }

    /**
     * Why an outbound send is refused, or null when it may proceed.
     *
     * Two separate checks. SMS_ALLOW_SEND says whether anything may be sent at
     * all; the recipient scope says **to whom**. With the scope at its default,
     * an open gate reaches only numbers on SMS_RECIPIENT_ALLOWLIST, so the
     * first message ever transmitted from the business SIM cannot land on a
     * customer's phone by accident. A caller that cannot name the recipient is
     * refused: a scope check that passes on "unknown" is not a check.
     */
    public function blocksSending(?string $toE164 = null): ?string
    {
        if (!$this->smsAllowSend) {
            return 'SMS_ALLOW_SEND is closed - the message was written to the outbox and not transmitted';
        }

        if ($this->smsToAllCustomers) {
            return null;
        }

        if ($toE164 === null || !in_array($toE164, $this->recipientAllowlist, true)) {
            return 'recipient is not on SMS_RECIPIENT_ALLOWLIST - while SMS_RECIPIENT_SCOPE is not '
                . self::SCOPE_ALL_CUSTOMERS . ' only listed staff numbers can be sent to';
        }

        return null;
    }

    /** True when a recipient is on the staff allowlist. */
    public function allowsRecipient(string $e164): bool
    {
        return in_array($e164, $this->recipientAllowlist, true);
    }

    /** Operator-facing description of who an open gate can reach. Numbers masked. */
    public function recipientScopeSummary(): string
    {
        if ($this->smsToAllCustomers) {
            return 'ALL_CUSTOMERS - an open SMS_ALLOW_SEND reaches any customer';
        }

        $masked = array_map(static fn (string $n): string => PhoneNumber::mask($n), $this->recipientAllowlist);

        return $masked === []
            ? 'ALLOWLIST - empty, so an open SMS_ALLOW_SEND reaches nobody'
            : 'ALLOWLIST - only ' . implode(', ', $masked);
    }

    /** @return array<string,bool> for the operator-facing safety panel */
    public function toArray(): array
    {
        return [
            'DRY_RUN' => $this->dryRun,
            'SAFE_MODE' => $this->safeMode,
            'SMS_ALLOW_SEND' => $this->smsAllowSend,
            'PANCAKE_ALLOW_READS' => $this->pancakeAllowReads,
            'PANCAKE_ALLOW_WRITES' => $this->pancakeAllowWrites,
            'JNT_ALLOW_BOOKING' => $this->jntAllowBooking,
            'AI_ALLOW_ACTIONS' => $this->aiAllowActions,
        ];
    }

    /**
     * These gates written back as configuration, so stored switches can be
     * laid over them ({@see GateSettings::apply()}). Reading the result back
     * with fromEnvironment() gives the same gates.
     *
     * @return array<string,string>
     */
    public function toEnvironment(): array
    {
        $flag = static fn (bool $on): string => $on ? 'true' : 'false';

        return [
            'DRY_RUN' => $flag($this->dryRun),
            'SAFE_MODE' => $flag($this->safeMode),
            'SMS_ALLOW_SEND' => $flag($this->smsAllowSend),
            'PANCAKE_ALLOW_READS' => $flag($this->pancakeAllowReads),
            'PANCAKE_ALLOW_WRITES' => $flag($this->pancakeAllowWrites),
            'JNT_ALLOW_BOOKING' => $flag($this->jntAllowBooking),
            'AI_ALLOW_ACTIONS' => $flag($this->aiAllowActions),
            'SMS_RECIPIENT_SCOPE' => $this->smsToAllCustomers ? self::SCOPE_ALL_CUSTOMERS : self::SCOPE_ALLOWLIST,
            'SMS_RECIPIENT_ALLOWLIST' => implode(',', $this->recipientAllowlist),
        ];
    }

    private static function isOn(array $env, string $name): bool
    {
        return ($env[$name] ?? null) === 'true';
    }

    /** True only for an explicit "false"; anything else keeps the safe value. */
    private static function isOff(array $env, string $name): bool
    {
        return ($env[$name] ?? null) === 'false';
    }
}
