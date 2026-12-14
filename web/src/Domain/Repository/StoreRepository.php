<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Store\Store;

interface StoreRepository
{
    /** @param list<string> $sourceKeys "field:value" pairs read from Pancake */
    public function recordSourceKeys(string $orderId, array $sourceKeys): void;

    /** @return list<string> */
    public function sourceKeysForOrder(string $orderId): array;

    public function save(Store $store): void;

    public function find(string $storeId): ?Store;

    /** @return list<Store> by name */
    public function all(): array;

    public function delete(string $storeId): void;

    /** Ties a source value to a store; a value belongs to one store at most. */
    public function assignKey(string $sourceKey, string $storeId): void;

    public function unassignKey(string $sourceKey): void;

    public function storeNameForOrder(string $orderId): ?string;

    /**
     * Source values seen on orders and not yet tied to a store, most common
     * first.
     *
     * @return list<array{key:string,orders:int}>
     */
    public function unassignedKeys(int $limit = 100): array;

    /** @return array<string,int> source key => orders carrying it */
    public function orderCountsByKey(): array;
}
