<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Change\ChangeStatus;
use Rts\Domain\Change\OrderChangeRequest;

interface ChangeRequestRepository
{
    public function save(OrderChangeRequest $request): void;

    public function find(string $requestId): ?OrderChangeRequest;

    /** @return list<OrderChangeRequest> newest first */
    public function forOrder(string $orderId): array;

    /**
     * The approval queue: everything still waiting on a person.
     *
     * Ordered by priority then age - a cancellation prevents a certain return
     * and every hour it waits is an hour closer to a packed parcel.
     *
     * @return list<OrderChangeRequest>
     */
    public function queue(int $limit = 100): array;

    /** @return list<OrderChangeRequest> */
    public function withStatus(ChangeStatus $status, int $limit = 200): array;

    /** @return array<string,int> status => count */
    public function countsByStatus(): array;

    /** True when this exact proposal is already open - a re-submitted form is not a second request. */
    public function hasOpenDuplicate(string $orderId, string $field, string $requestedValue): bool;
}
