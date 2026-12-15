<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * What a word or phrase staff add to the reply keywords means (owner,
 * 2026-12-15: "add keyword creation"). A fixed list, never code: each meaning
 * becomes an ordinary dictionary entry, or a word in the "needs no answer" /
 * "is a question" lists.
 *
 * The two safety meanings (did not order, stop texting) are Layer 0, as the
 * built-in ones are; "stop texting" matches only a whole reply, never a word
 * inside a longer one, because an opt-out cannot be undone by staff (§9.4).
 * "Yes to a confirmation" is a whole reply too, and counts only after a text
 * that asked (§9.3).
 */
enum KeywordMeaning: string
{
    case NO_REPLY_NEEDED = 'NO_REPLY_NEEDED';
    case QUESTION = 'QUESTION';
    case CONFIRMS = 'ORDER_INFORMATION_CORRECT';
    case CANCEL = 'CANCELLATION_REQUEST';
    case UNAVAILABLE = 'CUSTOMER_UNAVAILABLE';
    case SCHEDULING = 'DELIVERY_SCHEDULING';
    case STATUS = 'ORDER_STATUS';
    case CALL = 'CALL_REQUEST';
    case ADDRESS = 'ADDRESS_CORRECTION';
    case DID_NOT_ORDER = 'DID_NOT_ORDER';
    case OPT_OUT = 'OPT_OUT';

    public function label(): string
    {
        return match ($this) {
            self::NO_REPLY_NEEDED => 'No answer needed (like "ok", "noted")',
            self::QUESTION => 'A question: needs an answer',
            self::CONFIRMS => 'Yes, the order is correct (only after a text that asked)',
            self::CANCEL => 'Wants to cancel',
            self::UNAVAILABLE => 'Will not be there to receive it',
            self::SCHEDULING => 'Says when to deliver',
            self::STATUS => 'Asks where the order is',
            self::CALL => 'Wants a call',
            self::ADDRESS => 'The address is wrong',
            self::DID_NOT_ORDER => 'Did not order this',
            self::OPT_OUT => 'Stop texting me (whole reply only)',
        };
    }

    /** The intent it reads as, or null for the two word lists. */
    public function intent(): ?Intent
    {
        return match ($this) {
            self::NO_REPLY_NEEDED, self::QUESTION => null,
            default => Intent::from($this->value),
        };
    }

    /** The dictionary entry for a phrase, already normalized; null for the two word lists. */
    public function rule(string $id, string $normalized): ?Rule
    {
        $intent = $this->intent();
        if ($intent === null) {
            return null;
        }

        return new Rule(
            ruleId: 'staff_' . $id,
            intent: $intent,
            type: in_array($this, [self::OPT_OUT, self::CONFIRMS], true) ? MatchType::EXACT : MatchType::PHRASE,
            value: Rule::unstretch($normalized),
            layer: in_array($this, [self::OPT_OUT, self::DID_NOT_ORDER], true) ? 0 : 1,
            contextDependent: $this === self::CONFIRMS,
            stretchy: true,
        );
    }
}
