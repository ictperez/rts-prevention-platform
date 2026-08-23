<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * A declared variable (CLAUDE.md §7.3 `variables`).
 *
 * Declaring them is what makes the render fail closed: a placeholder that is
 * not on this list is undeclared, and a declared-required one with no value
 * stops the send. Neither is repaired, and neither is emitted blank.
 */
final readonly class TemplateVariable
{
    public function __construct(
        public string $name,
        public bool $required = true,
        public string $description = '',
    ) {
    }

    public static function required(string $name, string $description = ''): self
    {
        return new self($name, true, $description);
    }

    /**
     * Optional, for a value that may legitimately not exist yet.
     *
     * Used sparingly. An optional variable whose absence would leave the
     * message misleading is not optional - it is a template that should not be
     * sent.
     */
    public static function optional(string $name, string $description = ''): self
    {
        return new self($name, false, $description);
    }
}
