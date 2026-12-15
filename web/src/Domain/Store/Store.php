<?php

declare(strict_types=1);

namespace Rts\Domain\Store;

/**
 * One of the owner's stores, as staff named it.
 *
 * Which Pancake field says which store an order came from is not documented
 * (CLAUDE.md §14.3), so the platform does not guess. Every order records the
 * source values Pancake gave it ("page_id:123", "order_sources:-7"), and a
 * person ties those values to a store name on the Stores screen. The name
 * then leads the store's texts in place of the default brand.
 *
 * `hideItems` is the store's privacy switch (owner, 2026-12-15): for a store
 * that sells products a customer may not want named on a lock screen, its
 * texts say "1 item" instead of the product. Off by default: naming the
 * product is what lets a customer recognise the order (§6.3).
 */
final readonly class Store
{
    /** @param list<string> $sourceKeys */
    public function __construct(
        public string $storeId,
        public string $name,
        public array $sourceKeys,
        public int $createdAtMillis,
        public int $updatedAtMillis,
        public string $updatedBy,
        public bool $hideItems = false,
    ) {
    }

    /** What a store name may be: shown at the start of a customer's text. */
    public static function validName(string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 40) {
            return null;
        }
        // Letters, digits, spaces and a little punctuation. No dots: a name
        // like "shop.ph" would put a web address in every text (no links).
        if (preg_match("/^[\\p{L}\\p{N} &'_-]+$/u", $name) !== 1) {
            return null;
        }

        return $name;
    }
}
