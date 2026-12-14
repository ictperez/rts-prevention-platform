<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Pancake;

/**
 * Read-only access to one Pancake POS shop.
 *
 * Every method is a documented `GET` (Pancake POS Open API, read 2026-12-14).
 * There is no write method, and there will not be one here: writes, when they
 * come, sit behind PANCAKE_ALLOW_WRITES in a separate, audited path (§14.4).
 */
interface PancakeClient
{
    /**
     * `GET /shops/{SHOP_ID}/orders` with `updateStatus=updated_at`.
     *
     * @return array{orders:list<array<string,mixed>>,totalPages:int}
     * @throws PancakeApiException
     */
    public function ordersUpdatedBetween(int $startUnixSeconds, int $endUnixSeconds, int $pageNumber, int $pageSize): array;

    /**
     * `GET /shops/{SHOP_ID}/orders/{ORDER_ID}` - the full order, unwrapped.
     *
     * @return array<string,mixed>
     * @throws PancakeApiException
     */
    public function order(string $pancakeOrderId): array;

    /**
     * `GET /shops` - the shops the key can see: id and name only.
     *
     * @return list<array{id:string,name:string}>
     * @throws PancakeApiException
     */
    public function shops(): array;
}
