<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * The keyword and pattern dictionaries (INBOUND_SMS_INTENT_CATALOG.md §5).
 *
 * > **These keywords are not a customer interface.** Customers are never asked
 * > to learn a command syntax; they reply in whatever words they choose, in
 * > English, Filipino, or a mix. This vocabulary exists so the platform can
 * > *understand* natural replies. The only keyword ever surfaced to a customer
 * > is the opt-out instruction, and only because that is a compliance
 * > obligation.
 *
 * Every entry below is transcribed from §5. Nothing is added: an invented
 * keyword is an invented business rule, and it would fire on real customer
 * traffic before anyone noticed.
 *
 * The dictionaries are **configuration** (§12) - versioned and attributable, so
 * a classification made under version 1 stays explainable after version 2 ships.
 * `default()` is a starting point to be tuned against real inbound data, not a
 * finished language model.
 */
final class IntentDictionary
{
    public const DEFAULT_VERSION = 'dict-2026-12-14.1';

    /** @param list<Rule> $rules */
    private function __construct(
        public readonly array $rules,
        public readonly string $version,
    ) {
    }

    /** @param list<Rule> $rules */
    public static function of(array $rules, string $version): self
    {
        return new self($rules, $version);
    }

    /** @return list<Rule> the Layer 0 safety overrides, in conflict-resolution order */
    public function layerZeroRules(): array
    {
        $rules = array_values(array_filter($this->rules, static fn (Rule $r): bool => $r->layer === 0));
        usort($rules, static fn (Rule $a, Rule $b): int => $a->intent->rank() <=> $b->intent->rank());

        return $rules;
    }

    /** @return list<Rule> everything below Layer 0 */
    public function ordinaryRules(): array
    {
        return array_values(array_filter($this->rules, static fn (Rule $r): bool => $r->layer > 0));
    }

    /**
     * The same dictionary with the entries staff added (owner, 2026-12-15),
     * under a version that names them, so a reply read with them stays
     * explainable.
     *
     * @param list<Rule> $extra
     */
    public function withExtra(array $extra, string $suffix): self
    {
        return $extra === [] ? $this : new self([...$this->rules, ...$extra], $this->version . '+' . $suffix);
    }

    public static function default(): self
    {
        return new self([...self::layerZero(), ...self::layerOneAndTwo()], self::DEFAULT_VERSION);
    }

    /**
     * Layer 0 — the two safety overrides (§5.10, §5.11).
     *
     * Always evaluated first, never skipped, never model-dependent. One is a
     * compliance obligation that cannot wait for a provider to come back up;
     * the other is the highest-value RTS signal in the system, because a missed
     * one ships a parcel that was always going to come back.
     *
     * @return list<Rule>
     */
    private static function layerZero(): array
    {
        $rules = [];

        // --- OPT_OUT (§5.11) ------------------------------------------------
        //
        // EXACT ONLY for the single-word terms. This is the most consequential
        // disambiguation in the catalogue: STOP THE DELIVERY is a cancellation,
        // and reading it as an opt-out would lose the cancellation *and*
        // suppress a customer who never asked to be suppressed.
        foreach ([
            'STOP', 'STOP PO', 'UNSUBSCRIBE', 'UNSUB', 'REMOVE ME', 'REMOVE',
            'OPT OUT', 'OPTOUT', 'END', 'QUIT', 'CANCEL SUBSCRIPTION',
        ] as $i => $value) {
            $rules[] = new Rule('optout_exact_' . $i, Intent::OPT_OUT, MatchType::EXACT, $value, 0);
        }
        foreach ([
            'DO NOT TEXT', 'DONT TEXT ME', 'DONT TEXT ME AGAIN', 'NO MORE SMS', 'NO MORE TEXT',
            'STOP TEXTING', 'STOP SENDING', 'HUWAG MO AKO TEXTAN', 'WAG MO NA AKO TEXTAN',
            'TIGILAN MO AKO', 'ALISIN MO AKO', 'REMOVE MY NUMBER',
        ] as $i => $value) {
            $rules[] = new Rule('optout_phrase_' . $i, Intent::OPT_OUT, MatchType::PHRASE, $value, 0);
        }
        $rules[] = new Rule(
            'optout_pattern_standalone',
            Intent::OPT_OUT,
            MatchType::PATTERN,
            '/^(STOP|UNSUBSCRIBE|UNSUB|END|QUIT|REMOVE)( ME)?( PO)?[.! ]*$/u',
            0,
        );

        // --- DID_NOT_ORDER (§5.10) -----------------------------------------
        foreach ([
            'I DID NOT ORDER', 'DIDNT ORDER', 'DID NOT ORDER', 'I DIDNT ORDER',
            'NOT MY ORDER', 'NOT MINE', 'I HAVE NO ORDER', 'NO ORDER', 'WRONG PERSON',
            'HINDI AKO UMORDER', 'HINDI AKO NAG ORDER', 'DI AKO UMORDER', 'DI AKO NAG ORDER',
            'WALA AKONG ORDER', 'WALA AKONG INORDER', 'WALA AKONG BINILI',
            'HINDI KO ITO INORDER', 'HINDI AKIN', 'HINDI AKIN YAN',
            'SINO TO', 'WHO IS THIS', 'SCAM', 'HINDI KO ALAM ITO',
        ] as $i => $value) {
            // SCAM and WHO IS THIS carry reduced confidence - §5.10 includes
            // them because that is genuinely how a customer who does not
            // recognise an order replies, and they always route to a human.
            $weak = in_array($value, ['SCAM', 'WHO IS THIS', 'SINO TO'], true);
            $rules[] = new Rule('dno_phrase_' . $i, Intent::DID_NOT_ORDER, MatchType::PHRASE, $value, 0, false, $weak);
        }
        $rules[] = new Rule(
            'dno_pattern_hindi_ako',
            Intent::DID_NOT_ORDER,
            MatchType::PATTERN,
            '/\b(HINDI|DI)\s+AKO\s+(UM|NAG\s?)ORDER\b/u',
            0,
        );
        $rules[] = new Rule(
            'dno_pattern_wala_akong',
            Intent::DID_NOT_ORDER,
            MatchType::PATTERN,
            '/\bWALA\s+AKO(NG)?\s+(ORDER|INORDER|BINILI|PINABILI)\b/u',
            0,
        );
        $rules[] = new Rule(
            'dno_pattern_not_mine',
            Intent::DID_NOT_ORDER,
            MatchType::PATTERN,
            "/\\b(NOT MY|NOT MINE|DIDN'?T|DID NOT)\\b.{0,15}\\bORDER(ED)?\\b/u",
            0,
        );

        return $rules;
    }

    /** @return list<Rule> */
    private static function layerOneAndTwo(): array
    {
        return [
            ...self::orderInformationCorrect(),
            ...self::addressCorrection(),
            ...self::phoneCorrection(),
            ...self::recipientCorrection(),
            ...self::cancellation(),
            ...self::statusAndTracking(),
            ...self::customerUnavailable(),
            ...self::deliveryScheduling(),
            ...self::callRequest(),
            ...self::ambiguous(),
        ];
    }

    /**
     * §5.1. **Every entry here is context-dependent** - these words affirm
     * whatever was last asked, and the awareness SMS asks nothing.
     *
     * @return list<Rule>
     */
    private static function orderInformationCorrect(): array
    {
        $rules = [];
        $weakTerms = ['SALAMAT', 'SALAMAT PO', 'THANK YOU', 'NOTED', 'NOTED PO', 'OK', 'OKAY', 'OK PO'];

        foreach ([
            'YES', 'Y', 'YES PO', 'OK', 'OKAY', 'OK PO', 'SIGE', 'SIGE PO',
            'CORRECT', 'CORRECT PO', 'TAMA', 'TAMA PO', 'TAMA NA', 'TAMA LAHAT',
            'ALL GOOD', 'CONFIRMED', 'CONFIRM', 'NOTED', 'NOTED PO',
            'THANK YOU', 'SALAMAT', 'SALAMAT PO', 'G',
            // Added 2026-12-14: the staff confirmation request asks for "OO o
            // YES", so the commonest Filipino yes must be read as one. Still
            // context-dependent: OO answers only what a sent text asked.
            'OO', 'OO PO', 'OPO',
        ] as $i => $value) {
            $rules[] = new Rule(
                'oic_exact_' . $i,
                Intent::ORDER_INFORMATION_CORRECT,
                MatchType::EXACT,
                $value,
                1,
                true,
                in_array($value, $weakTerms, true),
            );
        }
        foreach ([
            'ALL CORRECT', 'EVERYTHING IS CORRECT', 'WALANG PROBLEMA', 'NO CHANGES',
            'NO CORRECTION', 'TAMA ANG ADDRESS', 'CONFIRM ORDER',
        ] as $i => $value) {
            $rules[] = new Rule(
                'oic_phrase_' . $i,
                Intent::ORDER_INFORMATION_CORRECT,
                MatchType::PHRASE,
                $value,
                1,
                true,
            );
        }
        $rules[] = new Rule(
            'oic_pattern_affirmative',
            Intent::ORDER_INFORMATION_CORRECT,
            MatchType::PATTERN,
            '/^(?:(?:YES|OK|OKAY|SIGE|TAMA|CORRECT|OO|OPO)(?: PO)?(?: NA)?(?: YAN| YUN)?[.!, ]*){1,3}$/u',
            2,
            true,
        );

        return $rules;
    }

    /** §5.2. @return list<Rule> */
    private static function addressCorrection(): array
    {
        $rules = [];
        foreach ([
            'CHANGE ADDRESS', 'CHANGE MY ADDRESS', 'ADDRESS CHANGE', 'WRONG ADDRESS',
            'NEW ADDRESS', 'UPDATE ADDRESS', 'MALI ADDRESS', 'MALI ANG ADDRESS',
            'MALI PO ANG ADDRESS', 'PALIT ADDRESS', 'PAKI CHANGE ADDRESS',
            'IBA ANG ADDRESS', 'IBANG ADDRESS', 'LIPAT NA KAMI', 'WRONG LOCATION',
            'INCOMPLETE ADDRESS',
        ] as $i => $value) {
            $rules[] = new Rule('addr_phrase_' . $i, Intent::ADDRESS_CORRECTION, MatchType::PHRASE, $value, 1);
        }
        $rules[] = new Rule(
            'addr_pattern_wrong_address',
            Intent::ADDRESS_CORRECTION,
            MatchType::PATTERN,
            '/(MALI|WRONG|IBA|PALIT|CHANGE|UPDATE|NEW).{0,20}(ADDRESS|ADRES|LOCATION|BAHAY)/u',
            2,
        );
        $rules[] = new Rule(
            'addr_pattern_address_wrong',
            Intent::ADDRESS_CORRECTION,
            MatchType::PATTERN,
            '/(ADDRESS|ADRES).{0,20}(MALI|WRONG|IBA|PALIT)/u',
            2,
        );

        return $rules;
    }

    /** §5.3. @return list<Rule> */
    private static function phoneCorrection(): array
    {
        $rules = [];
        foreach ([
            'CHANGE NUMBER', 'CHANGE MY NUMBER', 'WRONG NUMBER', 'NEW NUMBER',
            'NEW CONTACT', 'UPDATE NUMBER', 'MY NUMBER IS', 'CONTACT NUMBER KO',
            'NUMBER KO', 'MALI NUMBER', 'MALI ANG NUMBER', 'IBANG NUMBER',
            'PALIT NUMBER', 'USE THIS NUMBER', 'TEXT THIS NUMBER',
        ] as $i => $value) {
            $rules[] = new Rule('phone_phrase_' . $i, Intent::PHONE_CORRECTION, MatchType::PHRASE, $value, 1);
        }
        $rules[] = new Rule(
            'phone_pattern_wrong_number',
            Intent::PHONE_CORRECTION,
            MatchType::PATTERN,
            '/(MALI|WRONG|IBA|PALIT|CHANGE|UPDATE|NEW|BAGO).{0,20}(NUMBER|NUMERO|CONTACT|CP|MOBILE)/u',
            2,
        );
        $rules[] = new Rule(
            'phone_pattern_number_given',
            Intent::PHONE_CORRECTION,
            MatchType::PATTERN,
            '/(MY NUMBER IS|NUMBER KO( AY)?|CONTACT KO( AY)?|TEXT.{0,10}(SA|AT))\s*(\+?63|0)9\d{9}/u',
            2,
        );

        return $rules;
    }

    /** §5.4. @return list<Rule> */
    private static function recipientCorrection(): array
    {
        $rules = [];
        foreach ([
            'WRONG NAME', 'CHANGE NAME', 'CHANGE RECIPIENT', 'DIFFERENT PERSON',
            'SOMEONE ELSE WILL RECEIVE', 'MALI ANG PANGALAN', 'MALI PANGALAN',
            'IBA ANG PANGALAN', 'IBANG TAO', 'IBA ANG TATANGGAP',
            'ASAWA KO ANG TATANGGAP', 'NANAY KO ANG TATANGGAP',
            'KAPATID KO ANG TATANGGAP', 'RECEIVER IS', 'RECIPIENT IS',
        ] as $i => $value) {
            $rules[] = new Rule('recip_phrase_' . $i, Intent::RECIPIENT_CORRECTION, MatchType::PHRASE, $value, 1);
        }
        $rules[] = new Rule(
            'recip_pattern_wrong_name',
            Intent::RECIPIENT_CORRECTION,
            MatchType::PATTERN,
            '/(MALI|WRONG|IBA|CHANGE|PALIT).{0,20}(NAME|PANGALAN|RECIPIENT|RECEIVER|TATANGGAP)/u',
            2,
        );
        $rules[] = new Rule(
            'recip_pattern_who_receives',
            Intent::RECIPIENT_CORRECTION,
            MatchType::PATTERN,
            '/(\bSI\b|\bANG\b).{0,30}(ANG )?(TATANGGAP|MAG RECEIVE|WILL RECEIVE|RECEIVE)/u',
            2,
        );

        return $rules;
    }

    /** §5.5. @return list<Rule> */
    private static function cancellation(): array
    {
        $rules = [];
        foreach ([
            'CANCEL', 'CANCEL PO', 'CANCEL NA', 'CANCEL NA PO',
            'PACANCEL', 'PA CANCEL', 'PA CANCEL PO', 'CANCELLED',
        ] as $i => $value) {
            $rules[] = new Rule('cancel_exact_' . $i, Intent::CANCELLATION_REQUEST, MatchType::EXACT, $value, 1);
        }
        foreach ([
            'CANCEL ORDER', 'CANCEL MY ORDER', 'CANCEL THE ORDER', 'PLEASE CANCEL',
            'PAKI CANCEL', 'PAKICANCEL', 'GUSTO KO MAG CANCEL', 'AYAW KO NA',
            'AYOKO NA', 'AYAW KO NA PO', 'HINDI KO NA KAILANGAN', 'DI KO NA KAILANGAN',
            'HUWAG NA', 'WAG NA', 'WAG NA PO', 'DONT SEND', 'DO NOT SEND',
            'STOP THE ORDER', 'STOP THE DELIVERY', 'RETURN IT',
        ] as $i => $value) {
            $rules[] = new Rule('cancel_phrase_' . $i, Intent::CANCELLATION_REQUEST, MatchType::PHRASE, $value, 1);
        }
        $rules[] = new Rule(
            'cancel_pattern_cancel',
            Intent::CANCELLATION_REQUEST,
            MatchType::PATTERN,
            '/\b(PA\s?)?CANCEL\b/u',
            2,
        );

        return $rules;
    }

    /** §5.6. @return list<Rule> */
    private static function statusAndTracking(): array
    {
        $rules = [];
        foreach ([
            'WHERE IS MY ORDER', 'WHERE IS MY PARCEL', 'WHERES MY ORDER',
            'NASAN NA ORDER KO', 'NASAAN NA ANG ORDER KO', 'ANO NA', 'ANONG STATUS',
            'UPDATE PO', 'ANY UPDATE', 'STATUS PO', 'NOT YET RECEIVED',
            'WALA PA', 'WALA PA PO', 'HINDI PA DUMATING',
        ] as $i => $value) {
            $rules[] = new Rule('status_phrase_' . $i, Intent::ORDER_STATUS, MatchType::PHRASE, $value, 1);
        }
        foreach (['NASAN NA', 'NASAN NA PO', 'NASAAN NA', 'NASAAN NA PO'] as $i => $value) {
            $rules[] = new Rule('status_exact_' . $i, Intent::ORDER_STATUS, MatchType::EXACT, $value, 1);
        }
        $rules[] = new Rule(
            'status_pattern_nasaan',
            Intent::ORDER_STATUS,
            MatchType::PATTERN,
            '/^(NASAN|NASAAN)( NA)?( PO)?( ANG| YUNG)?( ORDER| PARCEL| PADALA)?[?. ]*$/u',
            2,
        );

        foreach (['TRACK', 'TRACKING'] as $i => $value) {
            $rules[] = new Rule('track_exact_' . $i, Intent::TRACKING_REQUEST, MatchType::EXACT, $value, 1);
        }
        foreach ([
            'TRACKING NUMBER', 'TRACKING NO', 'WAYBILL', 'PATRACK', 'PA TRACK',
            'PAKI TRACK', 'SEND TRACKING',
        ] as $i => $value) {
            $rules[] = new Rule('track_phrase_' . $i, Intent::TRACKING_REQUEST, MatchType::PHRASE, $value, 1);
        }

        // §5.6 "Both (timing)" - listed under both intents in the catalogue.
        // ORDER_STATUS carries them here because the two resolve to the same
        // reply action and ORDER_STATUS outranks nothing that TRACKING_REQUEST
        // does not; duplicating them under both would double-count the match.
        foreach ([
            'WHEN DELIVERY', 'WHEN WILL IT ARRIVE', 'WHEN WILL I RECEIVE',
            'KAILAN DARATING', 'KAILAN DUMATING', 'KAILAN PO DARATING',
            'ANONG ORAS', 'ANONG ARAW', 'WHAT TIME', 'ETA',
        ] as $i => $value) {
            $rules[] = new Rule('timing_phrase_' . $i, Intent::ORDER_STATUS, MatchType::PHRASE, $value, 1);
        }

        return $rules;
    }

    /** §5.7. @return list<Rule> */
    private static function customerUnavailable(): array
    {
        $rules = [];
        foreach ([
            'NOT HOME', 'IM NOT HOME', 'I AM NOT HOME', 'NOT AVAILABLE', 'NOT AROUND',
            'WONT BE HOME', 'WILL NOT BE HOME', 'WALA AKO', 'WALA PO AKO',
            'WALA AKO SA BAHAY', 'WALA AKO BUKAS', 'HINDI AKO AVAILABLE',
            'DI AKO AVAILABLE', 'NASA WORK AKO', 'NASA OFFICE AKO', 'NASA TRABAHO AKO',
            'NASA PROBINSYA AKO', 'WALANG TAO', 'WALANG TAO SA BAHAY',
            'OUT OF TOWN', 'NASA BIYAHE',
        ] as $i => $value) {
            $rules[] = new Rule('unavail_phrase_' . $i, Intent::CUSTOMER_UNAVAILABLE, MatchType::PHRASE, $value, 1);
        }
        // The negative lookahead exists for exactly one input: WALA AKONG ORDER
        // must not be captured here (register row 1).
        $rules[] = new Rule(
            'unavail_pattern_wala_ako',
            Intent::CUSTOMER_UNAVAILABLE,
            MatchType::PATTERN,
            '/\b(WALA|HINDI|DI)\s+(AKO|PO AKO|KAMI)\b(?!.{0,15}\bORDER\b)/u',
            2,
        );

        return $rules;
    }

    /** §5.8. @return list<Rule> */
    private static function deliveryScheduling(): array
    {
        $rules = [];
        foreach ([
            'DELIVER TOMORROW', 'DELIVER ON', 'CAN YOU DELIVER', 'PWEDE BA',
            'PWEDE BUKAS', 'PWEDE SA', 'BUKAS NA LANG', 'SA MAKALAWA', 'NEXT WEEK',
            'SA SABADO', 'SA LINGGO', 'RESCHED', 'RESCHEDULE', 'PA RESCHED',
            'MOVE THE DELIVERY', 'ANOTHER DAY', 'IBANG ARAW', 'AFTER 5PM', 'PAG UWI KO',
        ] as $i => $value) {
            $rules[] = new Rule('sched_phrase_' . $i, Intent::DELIVERY_SCHEDULING, MatchType::PHRASE, $value, 1);
        }
        // "~SA (MONDAY…SUNDAY)" in §5.8, expanded.
        foreach ([
            'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY',
        ] as $i => $day) {
            $rules[] = new Rule('sched_sa_' . $i, Intent::DELIVERY_SCHEDULING, MatchType::PHRASE, 'SA ' . $day, 1);
        }
        $rules[] = new Rule(
            'sched_pattern_day',
            Intent::DELIVERY_SCHEDULING,
            MatchType::PATTERN,
            '/\b(BUKAS|MAMAYA|SABADO|LINGGO|LUNES|MARTES|MIYERKULES|HUWEBES|BIYERNES'
                . '|MONDAY|TUESDAY|WEDNESDAY|THURSDAY|FRIDAY|SATURDAY|SUNDAY|TOMORROW|NEXT WEEK)\b/u',
            2,
        );
        $rules[] = new Rule(
            'sched_pattern_time',
            Intent::DELIVERY_SCHEDULING,
            MatchType::PATTERN,
            '/\b([01]?\d|2[0-3])(:[0-5]\d)?\s*(AM|PM|NG UMAGA|NG HAPON|NG GABI)\b/u',
            2,
        );

        return $rules;
    }

    /** §5.9. @return list<Rule> */
    private static function callRequest(): array
    {
        $rules = [];
        foreach ([
            'CALL ME', 'CALL PO', 'TAWAG PO', 'TAWAGAN MO AKO',
            'PATAWAG', 'PA TAWAG', 'PAKI TAWAG', 'PAKITAWAG',
        ] as $i => $value) {
            $rules[] = new Rule('call_exact_' . $i, Intent::CALL_REQUEST, MatchType::EXACT, $value, 1);
        }
        foreach ([
            'PLEASE CALL', 'PLEASE CALL ME', 'CALL ME PO', 'CAN YOU CALL',
            'TAWAGAN NIYO AKO', 'TAWAGAN PO', 'PAKI TAWAGAN', 'CONTACT ME', 'PATAWAG PO SA',
        ] as $i => $value) {
            $rules[] = new Rule('call_phrase_' . $i, Intent::CALL_REQUEST, MatchType::PHRASE, $value, 1);
        }
        $rules[] = new Rule(
            'call_pattern_tawag',
            Intent::CALL_REQUEST,
            MatchType::PATTERN,
            '/\b(PA\s?|PAKI\s?)?TAWAG(AN)?\b/u',
            2,
        );
        $rules[] = new Rule(
            'call_pattern_call_me',
            Intent::CALL_REQUEST,
            MatchType::PATTERN,
            '/\bCALL (ME|US|PO)\b/u',
            2,
        );

        return $rules;
    }

    /**
     * Bare affirmations and negations that mean nothing on their own.
     *
     * Register rows 4 and 9: `MALI PO` says something is wrong without saying
     * what, and a bare `HINDI` answers whatever was asked. Both are
     * context-dependent; unresolved, they are `NEEDS_HUMAN_REVIEW` - "we
     * understood, and a person must decide" - never a guess at which field the
     * customer meant.
     *
     * @return list<Rule>
     */
    private static function ambiguous(): array
    {
        $rules = [];
        foreach ([
            'MALI', 'MALI PO', 'HINDI', 'HINDI PO', 'NO', 'NOT CORRECT', 'DI', 'AYAW',
        ] as $i => $value) {
            $rules[] = new Rule(
                'ambig_negation_' . $i,
                Intent::NEEDS_HUMAN_REVIEW,
                MatchType::EXACT,
                $value,
                3,
                true,
            );
        }

        return $rules;
    }
}
