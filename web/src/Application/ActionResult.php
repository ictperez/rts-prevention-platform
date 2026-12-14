<?php

declare(strict_types=1);

namespace Rts\Application;

/** What a button did, in words for the person who pressed it. */
final readonly class ActionResult
{
    private function __construct(public bool $ok, public string $message)
    {
    }

    public static function ok(string $message): self
    {
        return new self(true, $message);
    }

    public static function refused(string $message): self
    {
        return new self(false, $message);
    }
}
