<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * GSM 03.38 / UCS-2 segment counting.
 *
 * Carriers bill by segment, not by character, and the two encodings differ by
 * more than a factor of two. A single character outside the GSM-7 alphabet -
 * one curly quote pasted into a template, one "ñ" in a customer's name - moves
 * the whole message to UCS-2 and can double its cost without changing a word.
 * Counting properly is what makes that visible before it is billed.
 *
 * Pure and deterministic, like every other rendering rule (§7.4).
 *
 *  - **GSM-7**: 160 septets alone, 153 per part when concatenated (7 septets
 *    go to the multipart header).
 *  - **GSM-7 extended** characters cost two septets each.
 *  - **UCS-2**: 70 code units alone, 67 per part concatenated.
 */
final class SegmentCounter
{
    public const GSM_SINGLE = 160;
    public const GSM_CONCATENATED = 153;
    public const UCS2_SINGLE = 70;
    public const UCS2_CONCATENATED = 67;

    /** The GSM 03.38 basic alphabet. */
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?"
        . "¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** Characters that exist only in the extension table, at two septets each. */
    private const GSM_EXTENDED = ['^', '{', '}', '\\', '[', '~', ']', '|', '€'];

    public function count(string $body): SegmentCount
    {
        $characters = mb_strlen($body, 'UTF-8');
        $septets = $this->septets($body);

        if ($septets === null) {
            // Something outside GSM-7. The whole message becomes UCS-2 - the
            // encoding is a property of the message, not of the character.
            $units = $this->ucs2Units($body);
            $perSegment = $units <= self::UCS2_SINGLE ? self::UCS2_SINGLE : self::UCS2_CONCATENATED;

            return new SegmentCount(
                segments: max(1, (int) ceil($units / $perSegment)),
                characters: $characters,
                units: $units,
                encoding: 'UCS-2',
                unitsPerSegment: $perSegment,
            );
        }

        $perSegment = $septets <= self::GSM_SINGLE ? self::GSM_SINGLE : self::GSM_CONCATENATED;

        return new SegmentCount(
            segments: max(1, (int) ceil($septets / $perSegment)),
            characters: $characters,
            units: $septets,
            encoding: 'GSM-7',
            unitsPerSegment: $perSegment,
        );
    }

    /** Septet count, or null when the body cannot be sent as GSM-7 at all. */
    private function septets(string $body): ?int
    {
        $basic = preg_split('//u', self::GSM_BASIC, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $basicIndex = array_flip($basic);
        $extendedIndex = array_flip(self::GSM_EXTENDED);

        $total = 0;
        foreach (preg_split('//u', $body, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
            if (isset($extendedIndex[$character])) {
                $total += 2;
                continue;
            }
            if (isset($basicIndex[$character])) {
                $total += 1;
                continue;
            }

            return null;
        }

        return $total;
    }

    /**
     * UTF-16 code units. Characters outside the Basic Multilingual Plane -
     * emoji, most notably - take two each.
     */
    private function ucs2Units(string $body): int
    {
        $units = 0;
        foreach (preg_split('//u', $body, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
            $units += mb_ord($character, 'UTF-8') > 0xFFFF ? 2 : 1;
        }

        return $units;
    }
}
