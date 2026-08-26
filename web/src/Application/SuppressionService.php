<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Order\Customer;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\MessageRepository;

/**
 * Opt-out handling (CLAUDE.md §9.4).
 *
 * Four properties, all of them requirements rather than choices:
 *
 *  1. **Zero latency and zero AI in the path.** The deterministic keyword match
 *     runs before any other classification, and this runs as soon as it fires.
 *     A suppression that waited for a model, a queue, or a person would be a
 *     compliance breach measured in messages.
 *  2. **Pending sends are cancelled**, not merely future ones. A message
 *     already in the outbox is a message the customer has not yet received and
 *     has just told us not to send.
 *  3. **Never reversible by automation or AI.** There is deliberately no
 *     `unsuppress()` here. Re-consent is an explicit, recorded customer act,
 *     and building the automated path back would be building the way to get it
 *     wrong.
 *  4. **Not an RTS signal.** Withdrawing consent to messaging says nothing
 *     about willingness to accept a parcel; the risk model is not told.
 */
final class SuppressionService
{
    public function __construct(
        private readonly CustomerRepository $customers,
        private readonly MessageRepository $messages,
    ) {
    }

    /** @return int how many queued messages were cancelled */
    public function suppress(Customer $customer, int $nowMillis, string $reason): int
    {
        if (!$customer->suppressed) {
            $this->customers->save(new Customer(
                customerId: $customer->customerId,
                name: $customer->name,
                phoneE164: $customer->phoneE164,
                suppressed: true,
                pancakeCustomerId: $customer->pancakeCustomerId,
            ));
        }

        return $this->messages->cancelQueuedFor(
            $customer->customerId,
            MessageStatus::CANCELLED,
            sprintf('suppressed: %s', $reason),
        );
    }

    public function isSuppressed(string $customerId): bool
    {
        return $this->customers->find($customerId)?->suppressed ?? false;
    }
}
