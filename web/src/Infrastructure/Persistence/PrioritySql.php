<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

/**
 * The SQL test for a priority customer (owner, 2026-12-21), on a customers
 * table aliased as `$alias`: staff switched it on, or nobody chose and the
 * customer has a delivered order. See {@see \Rts\Application\PriorityCustomers}.
 */
final class PrioritySql
{
    public const DELIVERED = "('DELIVERED', 'RTS_PREVENTED')";

    public static function where(string $alias = 'c'): string
    {
        return sprintf(
            '(%1$s.priority = 1 OR (%1$s.priority IS NULL AND EXISTS (SELECT 1 FROM orders po WHERE po.customer_id = %1$s.customer_id AND po.lifecycle_state IN %2$s)))',
            $alias,
            self::DELIVERED,
        );
    }
}
