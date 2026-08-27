<?php

declare(strict_types=1);

namespace Rts\Domain\Change;

/** Where a change request came from (DATA_MODEL.md §4.8). */
enum ChangeSource: string
{
    case CUSTOMER_FORM = 'CUSTOMER_FORM';
    case INBOUND_SMS = 'INBOUND_SMS';
    case STAFF = 'STAFF';
    case AI = 'AI';

    /** True where the value was supplied by the customer and is untrusted input. */
    public function isFromCustomer(): bool
    {
        return $this === self::CUSTOMER_FORM || $this === self::INBOUND_SMS;
    }
}
