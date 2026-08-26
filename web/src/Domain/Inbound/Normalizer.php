<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * The eight normalization steps (INBOUND_SMS_INTENT_CATALOG.md §3).
 *
 * Pure and deterministic: the same input always produces the same output, so a
 * classification can be reproduced months later while investigating why it was
 * wrong.
 *
 * ### Two rules that are easy to break and expensive to break
 *
 * **This must not translate.** Filipino stays Filipino. Mapping `HINDI` to `NO`
 * here would destroy the very information the matcher needs - and worse, it
 * would do so invisibly, leaving a dictionary that looks correct and a matcher
 * that cannot see the words it is looking for.
 *
 * **The raw message is never touched.** Step 8 is not a formality: normalization
 * is lossy by design (emoji stripped, repeats collapsed, shorthand expanded),
 * and the lost detail is sometimes exactly what a human needs.
 *
 * The shorthand map (step 7) is **configuration**, passed in and defaulted here
 * rather than compiled in, and §3 warns why: aggressive expansion creates false
 * matches. `D` → `DI` is in the catalogue's example map and is the sharpest
 * edge in it - a bare `D` is a real Filipino contraction of `DI` ("not"), but it
 * is also a letter people type by accident.
 */
final class Normalizer
{
    /**
     * The catalogue's example shorthand map (§3 step 7).
     *
     * Whole-token replacements only. A substring replacement here would turn
     * `PULSO` into `PULSOYOU`, which is the kind of bug that survives review
     * because nobody tests a word that happens to contain `U`.
     *
     * @var array<string,string>
     */
    public const DEFAULT_SHORTHAND = [
        'PLS' => 'PLEASE',
        'PLZ' => 'PLEASE',
        'U' => 'YOU',
        'NO.' => 'NUMBER',
        'D' => 'DI',
    ];

    /** @param array<string,string> $shorthand */
    public function __construct(private readonly array $shorthand = self::DEFAULT_SHORTHAND)
    {
    }

    public function normalize(string $raw): NormalizedMessage
    {
        $text = $raw;

        // Step 4 first, and deliberately: curly quotes must become ASCII before
        // step 5 decides what counts as a symbol, or DIDN'T loses its
        // apostrophe and stops matching DIDN'T in the dictionary.
        $text = $this->asciiQuotes($text);

        // Step 3: strip diacritics. Doing this before uppercasing keeps the
        // mapping table small and the behaviour identical either way.
        $text = $this->stripDiacritics($text);

        // Step 2: uppercase.
        $text = mb_strtoupper($text, 'UTF-8');

        // Step 5: strip emoji and non-text symbols, keeping + and digits.
        $text = $this->stripSymbols($text);

        // Step 1: trim and collapse internal whitespace. Applied after symbol
        // stripping so a removed emoji does not leave a double space behind.
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        // Step 6: collapse runs of 3 or more identical characters to 2.
        $text = (string) preg_replace('/(.)\1{2,}/u', '$1$1', $text);

        // Step 7: whole-token shorthand expansion.
        $text = $this->expandShorthand($text);

        // Step 8: the raw original travels alongside, untouched.
        return new NormalizedMessage($raw, $text);
    }

    private function asciiQuotes(string $text): string
    {
        return strtr($text, [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{2032}" => "'",
            "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2033}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2212}" => '-',
            "\u{00A0}" => ' ',
        ]);
    }

    private function stripDiacritics(string $text): string
    {
        // An explicit table rather than iconv//TRANSLIT, whose output depends on
        // the platform's locale. A normalizer whose result varies by host is not
        // deterministic, and determinism is the property this class exists for.
        return strtr($text, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ñ' => 'n', 'ç' => 'c',
            'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ã' => 'A', 'Å' => 'A',
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Ö' => 'O', 'Õ' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'Ñ' => 'N', 'Ç' => 'C',
        ]);
    }

    /**
     * Keeps letters, digits, whitespace, and the punctuation the dictionaries
     * actually rely on: `+` for phone numbers, `'` for DIDN'T, `?` and `!` and
     * `.` because several anchored patterns allow trailing punctuation, `-` and
     * `/` because customers write addresses and dates with them, and `:` for
     * times.
     */
    private function stripSymbols(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}\s\+\'\?\!\.\,\-\/\:]/u', '', $text);
    }

    private function expandShorthand(string $text): string
    {
        if ($this->shorthand === [] || $text === '') {
            return $text;
        }

        $tokens = explode(' ', $text);
        foreach ($tokens as $i => $token) {
            if (isset($this->shorthand[$token])) {
                $tokens[$i] = $this->shorthand[$token];
                continue;
            }

            // A token carrying trailing punctuation still expands, so "PLS."
            // becomes "PLEASE." rather than staying unmatched. The punctuation
            // is put back because several anchored patterns allow it.
            if (preg_match('/^([\p{L}\p{N}\.]+?)([\?\!\.\,]+)$/u', $token, $m) === 1
                && isset($this->shorthand[$m[1]])
            ) {
                $tokens[$i] = $this->shorthand[$m[1]] . $m[2];
            }
        }

        return implode(' ', $tokens);
    }
}
