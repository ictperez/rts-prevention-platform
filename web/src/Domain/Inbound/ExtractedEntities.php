<?php

declare(strict_types=1);

namespace Rts\Domain\Inbound;

/**
 * Values a customer offered, captured as **proposals only** (catalogue §5.2-5.8).
 *
 * Register row 12 states the rule this class exists to enforce: extraction
 * records a proposal, it never applies a value. A phone number lifted from an
 * SMS and written to the customer record would be an account-takeover primitive
 * with a friendly name - anyone who can text the platform could redirect
 * someone else's parcel.
 *
 * Nothing here is authoritative and nothing here is applied. These are notes
 * for a human, and the type has no method that could change that.
 */
final readonly class ExtractedEntities
{
    public function __construct(
        public ?string $proposedPhone = null,
        public ?string $proposedAddressText = null,
        public ?string $proposedSchedulingText = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->proposedPhone === null
            && $this->proposedAddressText === null
            && $this->proposedSchedulingText === null;
    }

    /** @return array<string,string|null> */
    public function toArray(): array
    {
        return [
            'proposed_phone' => $this->proposedPhone,
            'proposed_address_text' => $this->proposedAddressText,
            'proposed_scheduling_text' => $this->proposedSchedulingText,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            isset($data['proposed_phone']) ? (string) $data['proposed_phone'] : null,
            isset($data['proposed_address_text']) ? (string) $data['proposed_address_text'] : null,
            isset($data['proposed_scheduling_text']) ? (string) $data['proposed_scheduling_text'] : null,
        );
    }
}
