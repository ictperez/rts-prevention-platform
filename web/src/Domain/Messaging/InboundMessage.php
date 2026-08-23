<?php

declare(strict_types=1);

namespace Rts\Domain\Messaging;

/**
 * A customer's reply, exactly as it arrived.
 *
 * **The raw body is preserved and never edited** (CLAUDE.md §9.2.2) - not
 * normalised in place, not translated, not trimmed of the words that make it
 * ambiguous. Classification happens later, over a copy; the original is what
 * an operator reads when the classification turns out to be wrong.
 */
final readonly class InboundMessage
{
    public function __construct(
        public string $deviceMessageId,
        public string $fromE164,
        public string $body,
        public int $receivedAtMillis,
        public string $correlationId = '',
    ) {
    }
}
