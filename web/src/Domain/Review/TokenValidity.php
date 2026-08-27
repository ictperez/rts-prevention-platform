<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

/**
 * Why a review token was accepted, or was not (CLAUDE.md §17.3).
 *
 * Every rejection reason is distinct **internally** and identical **externally**.
 * An operator investigating a failed link needs to know whether it expired or
 * was revoked; a stranger probing the endpoint must learn nothing at all -
 * "expired" tells them the token existed, which is one bit more than they should
 * get. `customerMessage()` is deliberately the same sentence for every failure.
 */
enum TokenValidity: string
{
    case VALID = 'VALID';
    case NOT_FOUND = 'NOT_FOUND';
    case EXPIRED = 'EXPIRED';
    case CONSUMED = 'CONSUMED';
    case REVOKED = 'REVOKED';
    /** The stored row is not in a state the code can reason about - refuse it. */
    case MALFORMED = 'MALFORMED';
    case RATE_LIMITED = 'RATE_LIMITED';

    public function isValid(): bool
    {
        return $this === self::VALID;
    }

    /**
     * The one sentence a customer ever sees for a failure.
     *
     * Generically worded on purpose (§17.3). It names no token, no order, and
     * no reason, and it is the same string whether the token never existed or
     * expired an hour ago.
     */
    public function customerMessage(): string
    {
        return $this === self::VALID
            ? ''
            : 'This link is no longer valid. Please reply to our text message and we will help you.';
    }

    /** For the operator's screen and the audit trail - never for the customer. */
    public function operatorDetail(): string
    {
        return match ($this) {
            self::VALID => 'accepted',
            self::NOT_FOUND => 'no token matched',
            self::EXPIRED => 'the token had expired',
            self::CONSUMED => 'the token had already been used to submit',
            self::REVOKED => 'the token had been revoked',
            self::MALFORMED => 'the token record is not in a readable state',
            self::RATE_LIMITED => 'too many attempts',
        };
    }
}
