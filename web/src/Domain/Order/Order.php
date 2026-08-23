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

    public function totalPayable(): string
    {
        return $this->currency . ' ' . $this->codAmount;
    }

    /** Past the point where the platform can still hold a dispatch. */
    public function isDispatched(): bool
    {
        return $this->lifecycleState->isDispatched();
    }
}
