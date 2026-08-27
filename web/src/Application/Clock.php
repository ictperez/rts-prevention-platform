<?php

declare(strict_types=1);

namespace Rts\Application;

/**
 * The current time, as a dependency.
 *
 * Every domain service in this platform takes `nowMillis` as a parameter -
 * scoring, rendering, token validity, classification - precisely so that a
 * result can be reproduced exactly a month later while investigating why it
 * happened. The HTTP layer is where that discipline would otherwise break: a
 * controller has nobody to pass it a time, so it reaches for the system clock,
 * and the whole flow beneath it becomes untestable without waiting.
 *
 * This is the seam. In production it is the system clock; in a test it is
 * whatever instant the test is about.
 */
final class Clock
{
    private function __construct(private readonly ?int $fixedMillis)
    {
    }

    public static function system(): self
    {
        return new self(null);
    }

    /** For tests, and for replaying a moment that has already happened. */
    public static function fixedAt(int $millis): self
    {
        return new self($millis);
    }

    public function now(): int
    {
        return $this->fixedMillis ?? (int) (microtime(true) * 1000);
    }
}
