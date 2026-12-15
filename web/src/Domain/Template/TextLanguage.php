<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * Which wording of a text a customer gets (owner, 2026-12-15).
 *
 * The owner: *"all luzon customers should get the tagalog message and all
 * visayas and mindanao location should receive the english message"*, with
 * Palawan in Tagalog and Romblon, Marinduque and Masbate in English.
 *
 * This chooses **wording only**. It never decides whether a customer is texted,
 * how often, or how an order is scored: §10.3 forbids area-based risk, and
 * nothing here feeds the risk model. A staff choice for one customer wins over
 * the area; a province that is missing or not recognised gets English, the one
 * language understood in every region.
 *
 * Each island group's wording can be switched on the SMS templates screen
 * (owner: "just in case we change our mind"); the owner's four province
 * exceptions and a per-customer choice still win over it.
 *
 * Pure: the province list below is the official one (regions I-V, CAR, NCR,
 * MIMAROPA for Luzon; VI-VIII and NIR for the Visayas; IX-XIII and BARMM for
 * Mindanao), with the owner's four exceptions.
 */
final class TextLanguage
{
    public const TAGALOG = 'fil-PH';
    public const ENGLISH = 'en-PH';

    /**
     * The wording each island group gets unless an exception or a staff
     * choice says otherwise: the owner's choice of 2026-12-15, switchable on
     * the SMS templates screen ("just in case we change our mind").
     */
    public const DEFAULT_AREAS = ['Luzon' => self::TAGALOG, 'Visayas' => self::ENGLISH, 'Mindanao' => self::ENGLISH];

    /** The wordings, in the order the screens show them. */
    public const ALL = [self::TAGALOG => 'Tagalog', self::ENGLISH => 'English'];

    private const LUZON = [
        'metro manila', 'ncr', 'national capital region', 'manila',
        'abra', 'apayao', 'benguet', 'ifugao', 'kalinga', 'mountain province',
        'ilocos norte', 'ilocos sur', 'la union', 'pangasinan',
        'batanes', 'cagayan', 'isabela', 'nueva vizcaya', 'quirino',
        'aurora', 'bataan', 'bulacan', 'nueva ecija', 'pampanga', 'tarlac', 'zambales',
        'batangas', 'cavite', 'laguna', 'quezon', 'rizal',
        'occidental mindoro', 'oriental mindoro', 'palawan', 'marinduque', 'romblon',
        'albay', 'camarines norte', 'camarines sur', 'catanduanes', 'masbate', 'sorsogon',
    ];

    private const VISAYAS = [
        'aklan', 'antique', 'capiz', 'guimaras', 'iloilo', 'negros occidental',
        'bohol', 'cebu', 'negros oriental', 'siquijor',
        'biliran', 'eastern samar', 'leyte', 'northern samar', 'samar', 'western samar', 'southern leyte',
    ];

    private const MINDANAO = [
        'zamboanga del norte', 'zamboanga del sur', 'zamboanga sibugay',
        'bukidnon', 'camiguin', 'lanao del norte', 'misamis occidental', 'misamis oriental',
        'davao de oro', 'compostela valley', 'davao del norte', 'davao del sur', 'davao occidental', 'davao oriental',
        'cotabato', 'north cotabato', 'sarangani', 'south cotabato', 'sultan kudarat',
        'agusan del norte', 'agusan del sur', 'dinagat islands', 'surigao del norte', 'surigao del sur',
        'basilan', 'lanao del sur', 'maguindanao', 'maguindanao del norte', 'maguindanao del sur', 'sulu', 'tawi-tawi',
    ];

    /** The owner's exceptions to "Luzon is Tagalog" (2026-12-15). */
    private const OWNER_CHOICE = [
        'palawan' => self::TAGALOG,
        'romblon' => self::ENGLISH,
        'marinduque' => self::ENGLISH,
        'masbate' => self::ENGLISH,
    ];

    /** Cities of Metro Manila, for an address whose province field holds the city. */
    private const NCR_CITIES = [
        'caloocan', 'las pinas', 'makati', 'malabon', 'mandaluyong', 'marikina', 'muntinlupa',
        'navotas', 'paranaque', 'pasay', 'pasig', 'pateros', 'quezon city', 'san juan', 'taguig',
        'valenzuela', 'city of manila',
    ];

    /**
     * @param string|null $customerChoice a staff member's choice for this customer, or null for "by area"
     * @param array<string,string> $areas island group => wording, as set on the screen
     * @return array{language: string, reason: string}
     */
    public static function choose(string $province, string $city = '', ?string $customerChoice = null, array $areas = self::DEFAULT_AREAS): array
    {
        $areaLanguage = static fn (string $group): string => isset(self::ALL[$areas[$group] ?? '']) ? $areas[$group] : self::DEFAULT_AREAS[$group];
        if ($customerChoice !== null && isset(self::ALL[$customerChoice])) {
            return ['language' => $customerChoice, 'reason' => 'set for this customer by staff'];
        }

        $key = self::normalise($province);
        if ($key === '' || self::regionOf($key) === null) {
            $cityKey = self::normalise($city);
            if (in_array($cityKey, self::NCR_CITIES, true) || in_array(preg_replace('/ city$/', '', $cityKey), self::NCR_CITIES, true)) {
                return ['language' => $areaLanguage('Luzon'), 'reason' => sprintf('%s is in Metro Manila (Luzon)', trim($city))];
            }
        }
        if ($key === '') {
            return ['language' => self::ENGLISH, 'reason' => 'the province is missing, so English'];
        }
        if (isset(self::OWNER_CHOICE[$key])) {
            return ['language' => self::OWNER_CHOICE[$key], 'reason' => sprintf('%s: the owner chose %s', trim($province), self::ALL[self::OWNER_CHOICE[$key]])];
        }

        return match (self::regionOf($key)) {
            'Luzon' => ['language' => $areaLanguage('Luzon'), 'reason' => sprintf('%s is in Luzon', trim($province))],
            'Visayas' => ['language' => $areaLanguage('Visayas'), 'reason' => sprintf('%s is in the Visayas', trim($province))],
            'Mindanao' => ['language' => $areaLanguage('Mindanao'), 'reason' => sprintf('%s is in Mindanao', trim($province))],
            default => ['language' => self::ENGLISH, 'reason' => sprintf('"%s" is not a province on the list, so English', trim($province))],
        };
    }

    /** "Luzon", "Visayas", "Mindanao", or null for a name not on the list. */
    public static function islandGroup(string $province): ?string
    {
        return self::regionOf(self::normalise($province));
    }

    /** The template id with its language ending removed: both wordings of one text share it. */
    public static function groupOf(string $templateId): string
    {
        return (string) preg_replace('/_(fil|en)_ph$/', '', $templateId);
    }

    /** The id of one wording of a text. */
    public static function idFor(string $group, string $language): string
    {
        return $group . '_' . strtolower(str_replace('-', '_', $language));
    }

    public static function other(string $language): string
    {
        return $language === self::TAGALOG ? self::ENGLISH : self::TAGALOG;
    }

    public static function label(string $language): string
    {
        return self::ALL[$language] ?? $language;
    }

    private static function regionOf(string $key): ?string
    {
        return match (true) {
            in_array($key, self::LUZON, true) => 'Luzon',
            in_array($key, self::VISAYAS, true) => 'Visayas',
            in_array($key, self::MINDANAO, true) => 'Mindanao',
            default => null,
        };
    }

    private static function normalise(string $name): string
    {
        $s = mb_strtolower(trim($name));
        $s = strtr($s, ['ñ' => 'n', 'Ñ' => 'n']);
        $s = (string) preg_replace('/\(.*?\)/', ' ', $s);
        $s = (string) preg_replace('/^(the )?province of /', '', $s);
        $s = (string) preg_replace('/^mt\.? /', 'mountain ', $s);
        $s = str_replace(['.', ','], ' ', $s);
        $s = (string) preg_replace('/\s+/', ' ', trim($s));
        if ($s === 'mountain' ) {
            return 'mountain province';
        }
        if ($s !== 'mountain province') {
            $s = (string) preg_replace('/ province$/', '', $s);
        }
        $s = (string) preg_replace('/^tawi tawi$/', 'tawi-tawi', $s);

        return $s;
    }
}
