<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * A customer (DATA_MODEL.md §4.1 `Customers`).
 *
 * Only the fields the platform has a defined use for - data minimisation is a
 * design commitment (CLAUDE.md §13.3.4), not an aspiration, and the way to keep
 * it is to have nowhere to put the extra field.
 */
final readonly class Customer
{
    public function __construct(
        public string $customerId,
        public string $name,
        public string $phoneE164,
        public bool $suppressed = false,
        public ?string $pancakeCustomerId = null,
    ) {
    }

    /** Masked for display and logs. A full number never appears in either. */
    public function maskedPhone(): string
    {
        $digits = preg_replace('/\D/', '', $this->phoneE164) ?? '';
        $tail = substr($digits, -4);

        return '+63' . str_repeat('•', 6) . $tail;
    }
}
