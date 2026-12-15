<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * "Ok", "noted", "salamat po": a reply that only acknowledges an automatic
 * text (owner, 2026-12-15: "if the customer replies in the first automated
 * text with Ok, okay, noted and with similar wordings... don't include it in
 * to-do list that needs reply in messages").
 *
 * Deliberately narrow, so a reply that says anything else still reaches a
 * person: **every** word must be an acknowledgement word or a polite filler
 * ("po", "sir", "ate"), and nothing may ask something (owner: "if they say
 * kailan, kelan, when and other questions, that automatically goes to needs
 * reply"). A question mark, or any question word, misspelt or shortened
 * ("kln", "wen", "pano", "hm"), makes it not an acknowledgement. Misspellings
 * and shortcuts of the acknowledgement words count too (owner: "include
 * misspelled words and keywords and shortcut words"): "k", "oki", "okey",
 * "nted", "tnx", "slmt"; and letters held down ("okkkk", "salamaaat").
 *
 * An acknowledgement is not a confirmation of the order's details: the first
 * text asks for nothing, so "ok" to it says the customer saw it, not that the
 * address is right. Pure: no I/O.
 */
final class Acknowledgement
{
    /**
     * Acknowledgement words. Both these lists and the reply have every run of
     * a repeated letter cut to one before they are compared, so "okkk" is
     * "ok" and "good" matches "goood".
     */
    private const WORDS = [
        // ok
        'ok', 'k', 'oc', 'oki', 'okie', 'okies', 'oky', 'okey', 'okay', 'okai', 'okei', 'oke', 'oks', 'okz', 'okdo', 'okidoki',
        'okiedokie', 'alright', 'alryt', 'aight', 'ight', 'sure', 'g', 'gege', 'ge',
        // noted / received / copy
        'noted', 'nted', 'notd', 'noetd', 'notted', 'note', 'nuted', 'noting', 'received', 'recieved', 'receive', 'rcvd', 'rcv',
        'recvd', 'natanggap', 'natangap', 'copy', 'copied', 'kopya', 'gotit', 'got', 'gotcha', 'understood', 'roger',
        'fine', 'goods', 'gud', 'good', 'great', 'nice', 'perfect', 'cool',
        // sige
        'sige', 'sge', 'cge', 'sigi', 'sgi', 'cgi', 'sigeh', 'cgeh', 'sigue',
        // thanks
        'thanks', 'thank', 'thanx', 'thnx', 'thnks', 'thks', 'thx', 'tnx', 'tnks', 'tanks', 'tenks', 'tenkyu', 'tenkyou', 'tq',
        'ty', 'tyvm', 'tysm', 'thankyou', 'thanku', 'tnku', 'tnq',
        'salamat', 'slamat', 'salamt', 'slmat', 'salmat', 'slmt', 'salamatpo', 'smat', 'salamuch',
        // emoji, read as words by normalize()
        'thumbsup', 'okhand', 'pray', 'heart', 'smile',
    ];

    /** Polite fillers that say nothing on their own. */
    private const FILLERS = [
        'po', 'poh', 'pow', 'opo', 'na', 'lang', 'lng', 'din', 'rin', 'dn', 'rn', 'naman', 'nmn', 'nman', 'man',
        'ma', 'mam', 'maam', 'madam', 'mdm', 'sir', 'ser', 'sr', 'boss', 'ate', 'te', 'kuya', 'ya', 'mare', 'pare',
        'you', 'u', 'yu', 'yo', 'much', 'so', 'very', 'sm', 'vm', 'maraming', 'marami', 'mrming', 'madami',
        'and', 'n', 'with', 'w', 'it', 'all', 'ah', 'ahh', 'a', 'oh', 'eh', 'e', 'yes', 'yep', 'yup', 'oo',
        'god', 'bless', 'gb', 'ingat',
    ];

    /**
     * Question words, misspelt and shortened too. Any of them makes the reply
     * a question for a person, whatever else it says.
     */
    private const QUESTIONS = [
        // when
        'kailan', 'kelan', 'kailn', 'kln', 'kylan', 'kalan', 'kaylan', 'kelen', 'klan', 'kilan', 'when', 'wen', 'whn',
        'anong', 'oras', 'anongoras',
        // where
        'saan', 'san', 'asan', 'nasaan', 'nasan', 'nsan', 'nsaan', 'where', 'wer', 'whr', 'hanap',
        // how / how much / how many / how long
        'paano', 'pano', 'panu', 'pnu', 'pno', 'how', 'hw', 'magkano', 'magkno', 'mgkano', 'mgkno', 'mkano', 'hm', 'hmuch',
        'ilan', 'ilang', 'gaano', 'gano', 'tagal', 'matagal',
        // what / why / who / which
        'ano', 'anu', 'what', 'wat', 'wht', 'bakit', 'bkt', 'bkit', 'baket', 'why', 'sino', 'who', 'which', 'alin',
        // can / is it / will it / question particles
        'pwede', 'pwd', 'pde', 'puede', 'pwedi', 'pede', 'can', 'could', 'ba', 'kaya', 'diba', 'dba', 'is', 'are',
        'will', 'did', 'does', 'do', 'nasaan', 'darating', 'dadating', 'dating', 'arrive', 'arrival', 'eta',
        'status', 'track', 'tracking', 'update', 'balita', 'help', 'tulong',
    ];

    /** Longest reply still read as a plain acknowledgement, in words. */
    private const MAX_WORDS = 8;

    /**
     * @param list<string> $extra phrases staff added as "no answer needed"
     * @param list<string> $extraQuestions phrases staff added as questions
     */
    public static function isPlain(string $body, array $extra = [], array $extraQuestions = []): bool
    {
        if (self::asksSomething($body, $extraQuestions)) {
            return false;
        }
        $words = self::words($body);
        if ($words === [] || count($words) > self::MAX_WORDS) {
            return false;
        }
        $added = [];
        foreach ($extra as $phrase) {
            foreach (self::words($phrase) as $w) {
                $added[$w] = true;
            }
        }
        $acknowledged = false;
        foreach ($words as $word) {
            if (isset(self::set(self::WORDS)[$word]) || isset($added[$word])) {
                $acknowledged = true;
            } elseif (!isset(self::set(self::FILLERS)[$word])) {
                return false;
            }
        }

        return $acknowledged;
    }

    /** A question mark, or any question word, misspelt or shortened. */
    /** @param list<string> $extra phrases staff added as questions */
    public static function asksSomething(string $body, array $extra = []): bool
    {
        if (str_contains($body, '?') || str_contains($body, '？')) {
            return true;
        }
        $words = self::words($body);
        foreach ($words as $word) {
            if (isset(self::set(self::QUESTIONS)[$word])) {
                return true;
            }
        }
        $joined = ' ' . implode(' ', $words) . ' ';
        foreach ($extra as $phrase) {
            $p = self::words($phrase);
            if ($p !== [] && str_contains($joined, ' ' . implode(' ', $p) . ' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A word list cut the same way as the reply's words, as a lookup.
     *
     * @param list<string> $list
     * @return array<string,true>
     */
    private static function set(array $list): array
    {
        static $cache = [];
        $key = $list[0] . count($list);

        return $cache[$key] ??= array_fill_keys(array_map(self::cut(...), $list), true);
    }

    private static function cut(string $word): string
    {
        return (string) preg_replace('/(\p{L})\1+/u', '$1', $word);
    }

    /**
     * Lower-case words with held-down letters cut to one, so "Okkk!!" is
     * ["ok"] and "Salamaaat po" is ["salamat", "po"]. Common emoji become
     * words; everything else that is not a letter or digit separates words.
     *
     * @return list<string>
     */
    private static function words(string $body): array
    {
        $text = strtr(mb_strtolower(mb_substr($body, 0, 400)), [
            '👍' => ' thumbsup ', '👌' => ' okhand ', '🙏' => ' pray ', '❤' => ' heart ', '♥' => ' heart ',
            '😊' => ' smile ', '🙂' => ' smile ', '😀' => ' smile ', '😁' => ' smile ', '☺' => ' smile ',
            "'" => '', '’' => '',
            // "thank you" and "got it" are one acknowledgement in two words.
            'thank you' => ' thankyou ', 'thank u' => ' thankyou ', 'got it' => ' gotit ',
        ]);
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_map(self::cut(...), $parts));
    }
}
