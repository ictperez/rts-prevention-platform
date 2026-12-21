<?php

declare(strict_types=1);

namespace Rts\Application;

/**
 * Priority customers (owner, 2026-12-21): a customer who has bought before is
 * ready to buy again, and their texts should not wait in the same queue as
 * everyone else's.
 *
 * A customer is a priority customer when a staff member switched it on, or,
 * when nobody has chosen, automatically once they have a delivered order. A
 * staff member's choice, on or off, always wins (`customers.priority`: null
 * automatic, 1 on, 0 off).
 *
 * Priority only orders a person's work. It never changes risk, reach or what
 * a customer is sent (CLAUDE.md §10.3).
 */
final class PriorityCustomers
{
    private const DELIVERED = \Rts\Infrastructure\Persistence\PrioritySql::DELIVERED;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * The SQL test for a priority customer, on a customers table aliased as
     * `$alias`. Used by the lists that filter on it.
     */
    public static function sql(string $alias = 'c'): string
    {
        return \Rts\Infrastructure\Persistence\PrioritySql::where($alias);
    }

    /**
     * @param list<string> $customerIds
     * @return array<string,bool> only the priority customers among them
     */
    public function forCustomers(array $customerIds): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($customerIds)), 400) as $chunk) {
            $stmt = $this->app->db->pdo->prepare(
                'SELECT c.customer_id FROM customers c WHERE c.customer_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') AND ' . self::sql('c'),
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $found[(string) $id] = true;
            }
        }

        return $found;
    }

    /**
     * Where one customer stands: on or off, whether a person chose it, and
     * how many delivered orders they have.
     *
     * @return array{on:bool, chosen:?bool, delivered:int}
     */
    public function status(string $customerId): array
    {
        $stmt = $this->app->db->pdo->prepare(
            'SELECT c.priority, (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.customer_id AND o.lifecycle_state IN ' . self::DELIVERED . ') AS delivered
             FROM customers c WHERE c.customer_id = ?',
        );
        $stmt->execute([$customerId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return ['on' => false, 'chosen' => null, 'delivered' => 0];
        }
        $chosen = $row['priority'] === null ? null : ((int) $row['priority'] === 1);
        $delivered = (int) $row['delivered'];

        return ['on' => $chosen ?? $delivered > 0, 'chosen' => $chosen, 'delivered' => $delivered];
    }

    /** A person's choice: on, off, or null to go back to automatic. */
    public function set(string $customerId, ?bool $on): void
    {
        $this->app->db->pdo->prepare('UPDATE customers SET priority = ? WHERE customer_id = ?')
            ->execute([$on === null ? null : ($on ? 1 : 0), $customerId]);
    }
}
