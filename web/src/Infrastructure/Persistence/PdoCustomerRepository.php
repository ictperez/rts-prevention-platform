<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Order\Customer;
use Rts\Domain\Repository\CustomerRepository;

final class PdoCustomerRepository implements CustomerRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(Customer $customer): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO customers (customer_id, pancake_customer_id, name, phone_e164, suppressed, created_at)
             VALUES (:id, :pancake, :name, :phone, :suppressed, :created)
             ON CONFLICT(customer_id) DO UPDATE SET
                name = excluded.name,
                phone_e164 = excluded.phone_e164,
                suppressed = excluded.suppressed',
        )->execute([
            'id' => $customer->customerId,
            'pancake' => $customer->pancakeCustomerId,
            'name' => $customer->name,
            'phone' => $customer->phoneE164,
            'suppressed' => $customer->suppressed ? 1 : 0,
            'created' => (int) (microtime(true) * 1000),
        ]);
    }

    public function find(string $customerId): ?Customer
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM customers WHERE customer_id = ?');
        $stmt->execute([$customerId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function findByPhone(string $phoneE164): ?Customer
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM customers WHERE phone_e164 = ?');
        $stmt->execute([$phoneE164]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function all(int $limit = 200): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM customers ORDER BY name LIMIT ?');
        $stmt->execute([$limit]);

        return array_map($this->hydrate(...), $stmt->fetchAll());
    }

    private function hydrate(array $row): Customer
    {
        return new Customer(
            $row['customer_id'],
            $row['name'],
            $row['phone_e164'],
            (bool) $row['suppressed'],
            $row['pancake_customer_id'],
        );
    }
}
