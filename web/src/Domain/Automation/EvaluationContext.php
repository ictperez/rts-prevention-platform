<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

use Rts\Domain\Order\Customer;
use Rts\Domain\Order\Order;

/**
 * The fields a condition may read.
 *
 * A closed namespace, built once from the order and its customer. An automation
 * cannot reach anything that is not on this list, which is what makes "unknown
 * field evaluates to false" (§8.5) a meaningful rule rather than a hope.
 *
 * **What is deliberately absent:** barangay, city, province, postcode. §10.3
 * forbids risk signals that proxy for where someone lives, and an automation
 * that messaged only certain areas would reach the same place by another route.
 * If area-based automation is ever wanted, it is an owner decision with a
 * fairness review, not a field someone quietly adds here.
 */
final readonly class EvaluationContext
{
    /** @param array<string,mixed> $fields */
    private function __construct(public array $fields)
    {
    }

    /**
     * @param bool|null $awarenessIssued whether this order took the awareness
     *        path (its ORDER_CONFIRMATION was issued). Null when the caller
     *        cannot tell: the field is then absent, and a condition on it
     *        evaluates to false (§8.5) - a status update is not sent on a guess.
     */
    public static function forOrder(
        Order $order,
        ?Customer $customer,
        ?bool $awarenessIssued = null,
        ?bool $customerDeniedOrder = null,
        ?string $storeId = null,
    ): self
    {
        $fields = [
            'order.order_id' => $order->orderId,
            'order.lifecycle_state' => $order->lifecycleState->value,
            'order.rts_risk_level' => $order->riskLevel->value,
            'order.rts_risk_score' => $order->riskScore,
            // Money is stored as a decimal string; comparison needs a number.
            // §8.5's own example compares order.total_amount numerically.
            'order.total_amount' => (float) $order->codAmount,
            'order.currency' => $order->currency,
            'order.item_count' => count($order->items),
            'order.is_dispatched' => $order->isDispatched(),
            'order.has_complete_address' => $order->hasCompleteAddress(),
            'customer.customer_id' => $order->customerId,
            'customer.has_valid_phone' => $customer?->hasWellFormedPhone() ?? false,
            'customer.suppressed' => $customer?->suppressed ?? false,
        ];
        if ($awarenessIssued !== null) {
            $fields['order.awareness_issued'] = $awarenessIssued;
        }
        // Whether a reply on this order was classified DID_NOT_ORDER. Absent
        // when unknown, so a condition on it is false, not a guess.
        if ($customerDeniedOrder !== null) {
            $fields['order.customer_denied_order'] = $customerDeniedOrder;
        }
        // The store the order's page is linked to; "" when it is linked to none,
        // so a "only these stores" rule is false for it rather than unknown.
        if ($storeId !== null) {
            $fields['order.store_id'] = $storeId;
        }

        return new self($fields);
    }

    /** @param array<string,mixed> $fields for tests and for future sources */
    public static function of(array $fields): self
    {
        return new self($fields);
    }

    public function has(string $field): bool
    {
        return array_key_exists($field, $this->fields);
    }

    public function get(string $field): mixed
    {
        return $this->fields[$field] ?? null;
    }

    /** @return list<string> */
    public function knownFields(): array
    {
        return array_keys($this->fields);
    }
}
