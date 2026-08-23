<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/**
 * A configured automation (CLAUDE.md §8.4, DATA_MODEL.md §4.17).
 *
 * Every field the specification names. Conditions and actions are structured
 * data, never code - an administrator must never be able to inject an
 * expression into the engine, and the way to guarantee that is to have no path
 * from configuration to evaluation.
 *
 * `maxRetries`, `retryBackoff`, `delay` and `rateLimit` are **stored but not
 * yet enforced**. They are part of the specified record, so a stored automation
 * is complete and an administrator can configure them; the engine that honours
 * them is a later slice. Recording that plainly here is better than a field
 * that looks live and is not.
 */
final readonly class Automation
{
    /**
     * @param list<Condition> $conditions ANDed together (§8.5's `all` shape)
     * @param list<Action> $actions executed in order
     * @param array<string,int> $rateLimit stored, not yet enforced
     */
    public function __construct(
        public string $automationId,
        public string $name,
        public string $description,
        public bool $enabled,
        public AutomationTrigger $trigger,
        public array $conditions,
        public array $actions,
        /** ISO-8601 duration, e.g. `PT2H`. Stored, not yet enforced. */
        public string $delay,
        /** Lower number runs first on the same trigger (§8.6.6). */
        public int $priority,
        public int $maxRetries,
        public string $retryBackoff,
        public array $rateLimit,
        /** How the run's idempotency key is derived (§8.6.1). */
        public string $idempotencyKeyTemplate,
        public int $version,
        public int $createdAtMillis,
        public int $updatedAtMillis,
        public string $updatedBy,
    ) {
    }

    public const DEFAULT_IDEMPOTENCY_TEMPLATE = '{automation_id}:{order_id}:{trigger}:{source_event_id}';

    /**
     * Builds this run's idempotency key.
     *
     * The default is §8.6.1's: automation, order, trigger and source event. It
     * is what makes a redelivered courier webhook a no-op instead of a second
     * SMS to a customer who already has one.
     */
    public function idempotencyKeyFor(string $orderId, string $sourceEventId): string
    {
        $template = $this->idempotencyKeyTemplate !== ''
            ? $this->idempotencyKeyTemplate
            : self::DEFAULT_IDEMPOTENCY_TEMPLATE;

        return strtr($template, [
            '{automation_id}' => $this->automationId,
            '{order_id}' => $orderId,
            '{trigger}' => $this->trigger->value,
            '{source_event_id}' => $sourceEventId,
            '{version}' => (string) $this->version,
        ]);
    }
}
