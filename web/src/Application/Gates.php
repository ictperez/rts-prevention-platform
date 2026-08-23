<?php

declare(strict_types=1);

namespace Rts\Application;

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
    private function __construct(
        public bool $dryRun,
        public bool $safeMode,
        public bool $smsAllowSend,
        public bool $pancakeAllowWrites,
        public bool $jntAllowBooking,
        public bool $aiAllowActions,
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
        );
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
        return new self(true, true, true, false, false, false);
    }

    /** Why an outbound send is refused, or null when it may proceed. */
    public function blocksSending(): ?string
    {
        if (!$this->smsAllowSend) {
            return 'SMS_ALLOW_SEND is closed - the message was written to the outbox and not transmitted';
        }

        return null;
    }

    /** @return array<string,bool> for the operator-facing safety panel */
    public function toArray(): array
    {
        return [
            'DRY_RUN' => $this->dryRun,
            'SAFE_MODE' => $this->safeMode,
            'SMS_ALLOW_SEND' => $this->smsAllowSend,
            'PANCAKE_ALLOW_WRITES' => $this->pancakeAllowWrites,
            'JNT_ALLOW_BOOKING' => $this->jntAllowBooking,
            'AI_ALLOW_ACTIONS' => $this->aiAllowActions,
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
