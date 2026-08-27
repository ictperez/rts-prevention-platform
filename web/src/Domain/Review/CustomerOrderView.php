<?php

declare(strict_types=1);

namespace Rts\Domain\Review;

use Rts\Domain\Order\Customer;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\PhoneNumber;

/**
 * Everything the customer form is allowed to show (CLAUDE.md §17.3).
 *
 * > A token in a URL can leak via referrer or a shared screenshot: keep expiry
 * > short, and **never expose full payment details or complete personal data**.
 * > Show only what is needed to verify - masked phone, abbreviated address,
 * > item summary, total.
 *
 * This class is that rule, made structural. It is built from an `Order` and a
 * `Customer` and then **holds nothing else**: no risk score, no risk reasons,
 * no lifecycle state, no intervention, no operator note, no internal id beyond
 * the order number the customer already has. A field that is not here cannot be
 * rendered, whatever a template asks for.
 *
 * The phone is masked even though it is the customer's own number, because the
 * page may be open on a shared screen or in a screenshot sent to someone else -
 * and the customer does not need to be told a number they typed.
 */
final readonly class CustomerOrderView
{
    /** @param list<array{name:string,qty:int}> $items name and quantity only - no SKU, no unit price */
    public function __construct(
        public string $orderNumber,
        public string $recipientName,
        public string $maskedPhone,
        public string $addressLine,
        public string $barangay,
        public string $cityMunicipality,
        public string $province,
        public array $items,
        public string $totalPayable,
        public string $currency,
        public bool $stillChangeable,
    ) {
    }

    public static function of(Order $order, ?Customer $customer): self
    {
        return new self(
            orderNumber: $order->orderId,
            recipientName: $customer?->name ?? '',
            maskedPhone: PhoneNumber::mask($customer?->phoneE164),
            addressLine: $order->addressLine,
            barangay: $order->barangay,
            cityMunicipality: $order->cityMunicipality,
            province: $order->province,
            // Names and quantities. The unit price and SKU are the seller's
            // business; the total is what the customer must produce at the door
            // and is the number worth checking.
            items: array_map(
                static fn (array $item): array => [
                    'name' => (string) $item['name'],
                    'qty' => (int) $item['qty'],
                ],
                $order->items,
            ),
            totalPayable: $order->codAmount,
            currency: $order->currency,
            // Whether a correction can still land before the parcel moves.
            // Shown so the page can be honest about what is still possible,
            // rather than promising a change it cannot make.
            stillChangeable: !$order->isDispatched(),
        );
    }

    public function fullAddress(): string
    {
        return implode(', ', array_filter([
            $this->addressLine,
            $this->barangay,
            $this->cityMunicipality,
            $this->province,
        ]));
    }
}
