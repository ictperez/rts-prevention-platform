<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * A cash-on-delivery order (DATA_MODEL.md §4.2 `Orders`).
 *
 * Two state fields, not one, and this is load-bearing: `lifecycleState` says
 * where the parcel is, `riskLevel` says how likely it is to come back. An order
 * can be IN_TRANSIT and CRITICAL at once, and a model with a single field would
 * have to discard one of those facts (CLAUDE.md §5.3).
 *
 * The platform's copy of order data is a cache. Pancake is authoritative; on a
 * conflict Pancake wins and the divergence is recorded.
 */
final class Order
{
    /**
     * @param list<array{sku:string,name:string,qty:int,unitPrice:string}> $items
     */
    public function __construct(
        public readonly string $orderId,
        public readonly string $customerId,
        public LifecycleState $lifecycleState,
        public RiskLevel $riskLevel,
        public readonly string $codAmount,
        public readonly string $currency,
        public readonly string $addressLine,
        public readonly string $barangay,
        public readonly string $cityMunicipality,
        public readonly string $province,
        public readonly int $createdAtMillis,
        public array $items = [],
        public ?string $pancakeOrderId = null,
        public ?string $waybillNo = null,
        public float $riskScore = 0.0,
    ) {
    }

    /** Abbreviated, as the awareness SMS shows it (§6.3). */
    public function shortAddress(): string
    {
        return implode(', ', array_filter([$this->barangay, $this->cityMunicipality, $this->province]));
    }

    public function itemSummary(): string
    {
        if ($this->items === []) {
            return 'no items recorded';
        }

        $first = $this->items[0];
        $rest = count($this->items) - 1;

        // Truncate deterministically, never mid-word (§7.4).
        return $rest > 0
            ? sprintf('%s and %d more', $first['name'], $rest)
            : $first['name'];
    }

    /**
     * What was ordered without naming it, for a store whose texts must not
     * say the product (a private purchase read on a shared phone or a lock
     * screen): "1 item", "3 items". Counts pieces, not lines.
     */
    public function privateItemSummary(): string
    {
        if ($this->items === []) {
            return 'no items recorded';
        }
        $pieces = 0;
        foreach ($this->items as $item) {
            $pieces += max(1, (int) ($item['qty'] ?? 1));
        }

        return $pieces === 1 ? '1 item' : $pieces . ' items';
    }

    public function totalPayable(): string
    {
        return $this->currency . ' ' . $this->codAmount;
    }

    /** Past the point where the platform can still hold a dispatch. */
    public function isDispatched(): bool
    {
        return $this->lifecycleState->isDispatched();
    }

    /**
     * Address components that are required and missing.
     *
     * The component list is the one the customer form uses (CLAUDE.md §17.2):
     * house/unit and street - held together in `addressLine` - then barangay,
     * city or municipality, and province. **Postcode is not required here**,
     * because the platform does not store one; requiring a field that cannot
     * be present would flag every order in the book.
     *
     * @return list<string> operator-readable names, in the order a form asks
     */
    public function missingAddressParts(): array
    {
        $required = [
            'house/unit and street' => $this->addressLine,
            'barangay' => $this->barangay,
            'city or municipality' => $this->cityMunicipality,
            'province' => $this->province,
        ];

        $missing = [];
        foreach ($required as $label => $value) {
            if (trim($value) === '') {
                $missing[] = $label;
            }
        }

        return $missing;
    }

    /**
     * What a rider would struggle with in this address (AddressCheck).
     *
     * @return list<array{kind:string,message:string}>
     */
    public function addressFindings(): array
    {
        return AddressCheck::findings($this->addressLine, $this->barangay, $this->cityMunicipality, $this->province);
    }

    public function hasCompleteAddress(): bool
    {
        return $this->missingAddressParts() === [];
    }
}
