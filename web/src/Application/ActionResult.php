<?php

declare(strict_types=1);

namespace Rts\Application;

/** What a button did, in words for the person who pressed it. */
final readonly class ActionResult
{
    private function __construct(public bool $ok, public string $message, public string $id = '')
    {
    }

    /** Done, and something new was made: its id, for the page that shows it. */
    public static function created(string $message, string $id): self
    {
        return new self(true, $message, $id);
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
