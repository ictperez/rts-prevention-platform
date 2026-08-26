<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Intervention\InterventionStatus;
use Rts\Domain\Intervention\RtsIntervention;

interface InterventionRepository
{
    public function save(RtsIntervention $intervention): void;

    public function find(string $interventionId): ?RtsIntervention;

    /**
     * The operator's work list: open interventions, most urgent first.
     *
     * Ordered by risk level at creation and then by age, because an
     * intervention nobody works is not an intervention - the ordering is what
     * decides which ones get worked when there are more than there is time for.
     *
     * @return list<RtsIntervention>
     */
    public function queue(int $limit = 100): array;

    /** @return list<RtsIntervention> */
    public function forOrder(string $orderId): array;

    /** @return list<RtsIntervention> */
    public function all(int $limit = 200): array;

    /**
     * True when this idempotency key already produced an intervention.
     *
     * A redelivered inbound message must not open a second case for the same
     * sentence - a queue with the same cancellation in it three times is a
     * queue an operator stops trusting.
     */
    public function hasWithIdempotencyKey(string $key): bool;

    /** @return array<string,int> status => count */
    public function countsByStatus(): array;
}
