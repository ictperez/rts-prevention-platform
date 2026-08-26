<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Inbound\OrderMatchMethod;
use Rts\Domain\Messaging\InboundMessage;

/**
 * Raw inbound messages (DATA_MODEL.md §4.13).
 *
 * **Every inbound message is stored, including unmatched ones.** An unmatched
 * message is still evidence of a live customer trying to reach the seller -
 * possibly about an order placed under a different number - and discarding one
 * loses a person, not a row.
 *
 * The body is immutable once written. Normalization output is derived and
 * recomputable when the rules change; the original never moves.
 */
interface InboundMessageRepository
{
    /** Stores the message. A repeated device message id is a no-op, never an overwrite. */
    public function store(InboundMessage $message): void;

    public function isProcessed(string $deviceMessageId): bool;

    public function markProcessed(
        string $deviceMessageId,
        string $customerId,
        ?string $orderId,
        OrderMatchMethod $matchMethod,
        int $atMillis,
        string $correlationId,
    ): void;

    /** An unmatched sender: kept, flagged, and routed to staff - never dropped. */
    public function markQuarantined(string $deviceMessageId, int $atMillis, string $correlationId): void;

    /** @return list<array<string,mixed>> newest first */
    public function recent(int $limit = 50): array;

    /** @return list<array<string,mixed>> senders the platform could not identify */
    public function quarantined(int $limit = 50): array;
}
