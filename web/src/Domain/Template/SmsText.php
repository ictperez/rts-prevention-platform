<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * Tidies the layout of a text's wording (owner, 2026-12-30).
 *
 * Line breaks typed into a template are kept, so a text can have paragraphs:
 * a phone shows a line break as a new line, and in GSM-7 it costs one
 * character like any other. What is tidied is only what nobody would see on
 * purpose: Windows line endings (a browser posts a textarea with them), spaces
 * at the start or end of a line, doubled spaces, and more than one empty line
 * in a row, which would only cost characters.
 *
 * Pure and deterministic, like the renderer that uses it.
 */
final class SmsText
{
    public static function tidy(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[ \t]{2,}/', ' ', $text);
        $text = (string) preg_replace('/[ \t]*\n[ \t]*/', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }
}
