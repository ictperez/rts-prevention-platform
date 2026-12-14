<?php

declare(strict_types=1);

namespace Rts\Domain\Pancake;

/**
 * One Pancake POS order, reduced to the fields the platform has a use for.
 *
 * This is the edge: vendor field names stop here (CLAUDE.md §14.4). Fields the
 * platform does not use - email, notes, ad and UTM data, marketer assignments -
 * are not carried at all (§13.3.4, data minimization).
 */
final readonly class PancakeOrder
{
    /**
     * @param list<array{sku:string,name:string,qty:int,unitPrice:string}> $items
     */
    public function __construct(
        public string $pancakeOrderId,
        public int $status,
        public int $insertedAtMillis,
        public int $updatedAtMillis,
        public string $recipientName,
        public ?string $phoneE164,
        public string $rawPhone,
        public ?string $pancakeCustomerId,
        public string $codAmount,
        public string $currency,
        public string $addressLine,
        public string $barangay,
        public string $cityMunicipality,
        public string $province,
        public array $items,
        public ?string $waybillNo,
    ) {
    }
}
