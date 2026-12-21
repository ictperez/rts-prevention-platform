<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Order\Customer;

interface CustomerRepository
{
    public function save(Customer $customer): void;

    public function find(string $customerId): ?Customer;

    public function findByPhone(string $phoneE164): ?Customer;

    /** @return list<Customer> */
    public function all(int $limit = 200): array;

    /**
     * The customers with these ids, however many there are.
     *
     * @param list<string> $customerIds
     * @return array<string,Customer> keyed by customer id
     */
    public function findMany(array $customerIds): array;

    /** Sets the wording this customer's texts use; null chooses by the delivery province. */
    public function setTextLanguage(string $customerId, ?string $language): void;
}
