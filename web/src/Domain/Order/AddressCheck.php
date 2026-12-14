<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * Checks whether a delivery address looks like one a rider can find.
 *
 * Pure: an order's own address in, findings out. It looks only at what the
 * customer typed. It never asks *where* the address is, so there is no
 * barangay- or city-level judgement in here, and there must never be one
 * (CLAUDE.md §10.3 fairness constraint).
 *
 * Two kinds of finding:
 *
 *  - **missing**: a required part is empty, or the street line is
 *    placeholder text ("n/a", "test", "asdf"). The parcel cannot be routed.
 *    Scored as `INCOMPLETE_ADDRESS`.
 *  - **unclear**: every part is there, but the street line gives a rider
 *    nothing to find the door with: too short, no house/lot/block number,
 *    no street or landmark, or it just repeats the barangay or city.
 *    Scored as `ADDRESS_UNCLEAR`, a weaker signal.
 *
 * Every rule is written so an operator can read the finding and agree or
 * disagree with it in a glance.
 */
final class AddressCheck
{
    public const MIN_STREET_LINE_LENGTH = 8;

    /**
     * Words that tell a rider where the door is. Filipino and English, the
     * way customers actually type them. Matched as whole words.
     */
    private const LOCATOR_WORDS = [
        'blk', 'block', 'lot', 'phase', 'ph', 'purok', 'sitio', 'zone', 'prk',
        'street', 'st', 'str', 'ave', 'avenue', 'road', 'rd', 'highway', 'hwy', 'drive', 'dr', 'lane', 'ln',
        'extension', 'ext', 'boulevard', 'blvd', 'kalye', 'daan', 'kanto', 'corner', 'cor',
        'subd', 'subdivision', 'village', 'vill', 'homes', 'heights', 'compound', 'cmpd', 'estate',
        'bldg', 'building', 'tower', 'unit', 'floor', 'flr', 'apt', 'apartment', 'condo', 'room', 'rm',
        'near', 'beside', 'behind', 'front', 'across', 'infront', 'opposite', 'tapat', 'harap', 'likod',
        'katabi', 'malapit', 'gilid', 'landmark', 'church', 'chapel', 'school', 'store', 'sari',
        'market', 'palengke', 'hall', 'plaza', 'gate', 'terminal', 'gasoline', 'station',
        'house', 'bahay', 'no', 'number', 'household',
    ];

    /** Typed when a form insisted on something and the customer had nothing to give. */
    private const PLACEHOLDERS = [
        'na', 'n/a', 'n.a', 'none', 'wala', 'test', 'testing', 'asdf', 'asd', 'qwe', 'qwerty',
        'xxx', 'x', 'tbd', 'same', 'same as above', 'unknown', 'idk', 'null', '-', '.', '..', '...', '0',
    ];

    /**
     * @return list<array{kind:string,message:string}> kind is "missing" or "unclear"
     */
    public static function findings(
        string $addressLine,
        string $barangay,
        string $cityMunicipality,
        string $province,
    ): array {
        $findings = [];
        $line = trim($addressLine);

        $parts = [
            'house/unit and street' => $line,
            'barangay' => $barangay,
            'city or municipality' => $cityMunicipality,
            'province' => $province,
        ];
        foreach ($parts as $label => $value) {
            if (trim($value) === '') {
                $findings[] = ['kind' => 'missing', 'message' => sprintf('No %s', $label)];
            }
        }

        if ($line === '') {
            return $findings;
        }

        $normalized = self::normalize($line);

        if (self::isPlaceholder($normalized)) {
            $findings[] = ['kind' => 'missing', 'message' => 'The street line is placeholder text, not an address'];

            return $findings;
        }

        if (preg_match('/\p{L}/u', $line) !== 1) {
            $findings[] = ['kind' => 'unclear', 'message' => 'The street line has numbers only, no street or place name'];

            return $findings;
        }

        foreach (['barangay' => $barangay, 'city' => $cityMunicipality, 'province' => $province] as $label => $value) {
            if (trim($value) !== '' && $normalized === self::normalize($value)) {
                $findings[] = [
                    'kind' => 'unclear',
                    'message' => sprintf('The street line only repeats the %s', $label),
                ];

                return $findings;
            }
        }

        if (mb_strlen(preg_replace('/\s+/u', '', $line) ?? $line) < self::MIN_STREET_LINE_LENGTH) {
            $findings[] = ['kind' => 'unclear', 'message' => 'The street line is very short'];
        }

        $hasNumber = preg_match('/\d/', $line) === 1;
        $hasLocator = self::hasLocatorWord($normalized);
        if (!$hasNumber && !$hasLocator) {
            $findings[] = [
                'kind' => 'unclear',
                'message' => 'No house/lot/block number, street name or landmark',
            ];
        }

        return $findings;
    }

    /** @param list<array{kind:string,message:string}> $findings */
    public static function hasMissing(array $findings): bool
    {
        foreach ($findings as $finding) {
            if ($finding['kind'] === 'missing') {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{kind:string,message:string}> $findings */
    public static function hasUnclear(array $findings): bool
    {
        foreach ($findings as $finding) {
            if ($finding['kind'] === 'unclear') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{kind:string,message:string}> $findings
     * @return list<string>
     */
    public static function messages(array $findings, string $kind): array
    {
        $out = [];
        foreach ($findings as $finding) {
            if ($finding['kind'] === $kind) {
                $out[] = $finding['message'];
            }
        }

        return $out;
    }

    private static function normalize(string $text): string
    {
        $lower = mb_strtolower(trim($text));
        $lower = (string) preg_replace('/[^\p{L}\p{N}\/\s.-]+/u', ' ', $lower);

        return trim((string) preg_replace('/\s+/u', ' ', $lower));
    }

    private static function isPlaceholder(string $normalized): bool
    {
        if (in_array($normalized, self::PLACEHOLDERS, true)) {
            return true;
        }

        $compact = (string) preg_replace('/[\s.\/-]+/u', '', $normalized);
        if ($compact === '') {
            return true;
        }

        // One character repeated: "aaaa", "xxxxxx", "1111".
        return mb_strlen($compact) >= 3 && preg_match('/^(.)\1+$/u', $compact) === 1;
    }

    private static function hasLocatorWord(string $normalized): bool
    {
        $words = preg_split('/[\s.\/-]+/u', $normalized) ?: [];
        foreach ($words as $word) {
            if ($word !== '' && in_array($word, self::LOCATOR_WORDS, true)) {
                return true;
            }
        }

        // "#12" was already caught by the digit test; "brgy hall" and
        // similar are caught by the word list above.
        return false;
    }
}
