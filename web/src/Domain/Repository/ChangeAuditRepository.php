<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Change\OrderChangeAudit;

/**
 * The change audit (DATA_MODEL.md §4.9). **Append-only by construction.**
 *
 * There is no `update`, no `delete`, and no `save` that could overwrite - only
 * `append`. §16.3.3 says no process, human or AI, may edit or delete a row
 * here; the way to keep that promise is to expose no way to try.
 */
interface ChangeAuditRepository
{
    public function append(OrderChangeAudit $audit): void;

    /** @return list<OrderChangeAudit> oldest first - the history reads forwards */
    public function forOrder(string $orderId): array;

    /** @return list<OrderChangeAudit> */
    public function forRequest(string $requestId): array;

    /** @return list<OrderChangeAudit> newest first */
    public function recent(int $limit = 100): array;

    /** True when this idempotency key has already produced an audit row. */
    public function hasKey(string $idempotencyKey): bool;
}
