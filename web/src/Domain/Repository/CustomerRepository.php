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

    /** Sets the wording this customer's texts use; null chooses by the delivery province. */
    public function setTextLanguage(string $customerId, ?string $language): void;
}
