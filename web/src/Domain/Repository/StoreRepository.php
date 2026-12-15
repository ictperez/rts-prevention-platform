<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Store\Store;

interface StoreRepository
{
    /**
     * Sets where an order came from: one source per order, "page:<name>" or,
     * for a page Pancake gives no name for, "page_id:<id>". When a page id
     * gains a name, a store link on the id moves to the name.
     */
    public function setOrderSource(string $orderId, string $sourceKey): void;

    /**
     * One-time clean-up of the source kinds recorded before 2026-12-14
     * (order source ids, UTM values, ad sources): account names become page
     * names, page ids stay, the rest is dropped with its links.
     *
     * @return int rows removed or rewritten
     */
    public function normalizeLegacyKeys(): int;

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
     * Whether the order's store hides product names in texts. False for an
     * order with no store: the default is to name the product.
     */
    public function hidesItemsForOrder(string $orderId): bool;

    /** The id of the store an order's page/account is linked to, if any. */
    public function storeIdForOrder(string $orderId): ?string;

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
