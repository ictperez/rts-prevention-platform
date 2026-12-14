<?php

declare(strict_types=1);

namespace Rts\Domain\Pancake;

use Rts\Domain\Order\PhoneNumber;

/**
 * Pancake POS order JSON → {@see PancakeOrder}. Pure: no I/O, no clock.
 *
 * Field names follow the Pancake POS Open API docs as read on 2026-12-14
 * (`docs/PANCAKE_POS_API_NOTES.md`). Everything arriving here is external input
 * (§19.3): each field is type-checked and length-bounded, and a malformed order
 * is **rejected with reasons**, never repaired. In particular a money amount is
 * never guessed: an order whose currency the platform does not understand is
 * refused, because the amount ends up in a text telling a customer how much
 * cash to prepare.
 *
 * Expects the **single-order** response (`GET /shops/{id}/orders/{id}`). The
 * list response omits `order_currency`, `total_price` and the address names, so
 * a list item is refused for missing currency rather than half-mapped.
 */
final class PancakeOrderMapper
{
    /**
     * Pancake's currency codes and how many storage units make one peso.
     *
     * Docs: "Money amounts are integers in the storage unit of their currency";
     * PHP is listed among the whole-unit currencies, and `PHP100` is a
     * POS-internal code for amounts multiplied by 100.
     */
    private const CURRENCIES = ['PHP' => 1, 'PHP100' => 100];

    private const MAX_ITEMS = 50;

    /**
     * @param array<string,mixed> $raw
     * @return PancakeOrder|list<string> the order, or the reasons it was refused
     */
    public static function map(array $raw): PancakeOrder|array
    {
        $errors = [];

        $id = self::id($raw['id'] ?? null);
        if ($id === null) {
            $errors[] = 'id missing or malformed';
        }

        $status = is_int($raw['status'] ?? null) ? $raw['status'] : null;
        if ($status === null) {
            $errors[] = 'status missing or not an integer';
        }

        $inserted = self::timestamp($raw['inserted_at'] ?? null);
        $updated = self::timestamp($raw['updated_at'] ?? null);
        if ($inserted === null) {
            $errors[] = 'inserted_at missing or unreadable';
        }
        if ($updated === null) {
            $errors[] = 'updated_at missing or unreadable';
        }

        $currencyCode = is_string($raw['order_currency'] ?? null) ? $raw['order_currency'] : null;
        $divisor = $currencyCode !== null ? (self::CURRENCIES[$currencyCode] ?? null) : null;
        if ($currencyCode === null) {
            $errors[] = 'order_currency missing (the list response omits it; read the single order)';
        } elseif ($divisor === null) {
            $errors[] = sprintf('order_currency %s is not one the platform understands', substr($currencyCode, 0, 12));
        }

        $codRaw = $raw['cod'] ?? null;
        if (!is_int($codRaw) || $codRaw < 0) {
            $errors[] = 'cod missing, negative or not an integer';
        }

        if ($errors !== []) {
            return $errors;
        }

        $shipping = is_array($raw['shipping_address'] ?? null) ? $raw['shipping_address'] : [];
        $rawPhone = self::text($shipping['phone_number'] ?? null, 32)
            ?? self::text($raw['bill_phone_number'] ?? null, 32)
            ?? '';
        $partner = is_array($raw['partner'] ?? null) ? $raw['partner'] : [];
        $customer = is_array($raw['customer'] ?? null) ? $raw['customer'] : [];

        return new PancakeOrder(
            pancakeOrderId: $id,
            status: $status,
            insertedAtMillis: $inserted,
            updatedAtMillis: $updated,
            recipientName: self::text($shipping['full_name'] ?? null, 100)
                ?? self::text($raw['bill_full_name'] ?? null, 100)
                ?? '',
            phoneE164: PhoneNumber::normalize($rawPhone),
            rawPhone: $rawPhone,
            pancakeCustomerId: self::id($customer['id'] ?? null),
            codAmount: self::money($codRaw, $divisor),
            currency: 'PHP',
            addressLine: self::text($shipping['address'] ?? null, 200)
                ?? self::text($shipping['full_address'] ?? null, 200)
                ?? '',
            // The docs spell it `commnue_name`; the schema also has `commune_name`.
            barangay: self::text($shipping['commnue_name'] ?? null, 100)
                ?? self::text($shipping['commune_name'] ?? null, 100)
                ?? '',
            cityMunicipality: self::text($shipping['district_name'] ?? null, 100) ?? '',
            province: self::text($shipping['province_name'] ?? null, 100) ?? '',
            items: self::items($raw['items'] ?? null, $divisor),
            waybillNo: self::text($partner['extend_code'] ?? null, 64),
        );
    }

    /** @return list<array{sku:string,name:string,qty:int,unitPrice:string}> */
    /** The prefix of a source named by its account/page. */
    public const PAGE_KEY = 'page:';
    /** The prefix of a page Pancake gave no name for: its id, so it can still be linked. */
    public const PAGE_ID_KEY = 'page_id:';

    /**
     * Where the order came from, as its account/page name (owner,
     * 2026-12-14: "Source should just be Account/page name").
     *
     * Which order field names the store is not documented (U18). The order's
     * `account_name` is used when present; otherwise its `page_id` is looked
     * up in the shop's order-source list, whose page entries carry the page
     * name (documented). A page with no name anywhere is kept by id, so it can
     * still be linked. Nothing about the customer is read.
     *
     * @param array<string,mixed> $raw
     * @param array<string,string> $pageNames page id => page name, from {@see self::pageNames()}
     */
    public static function sourceKey(array $raw, array $pageNames = []): ?string
    {
        $name = self::sourceText($raw['account_name'] ?? null);
        $pageId = self::sourceText($raw['page_id'] ?? null);
        if ($name === null && $pageId !== null) {
            $name = self::sourceText($pageNames[$pageId] ?? null);
        }
        if ($name !== null) {
            return self::PAGE_KEY . $name;
        }

        return $pageId !== null ? self::PAGE_ID_KEY . $pageId : null;
    }

    /** True when {@see self::sourceKey()} would need the page-name list. */
    public static function needsPageNames(array $raw): bool
    {
        return self::sourceText($raw['account_name'] ?? null) === null && self::sourceText($raw['page_id'] ?? null) !== null;
    }

    /**
     * Page id => page name, from `GET order_source`.
     *
     * @param list<array{id:string,name:string,alias_name:string,parent_id:string,link:string}> $sources
     * @return array<string,string>
     */
    public static function pageNames(array $sources): array
    {
        $names = [];
        foreach ($sources as $source) {
            $id = self::sourceText($source['id'] ?? null);
            $name = self::sourceText($source['name'] ?? null);
            if ($id !== null && $name !== null) {
                $names[$id] = $name;
            }
        }

        return $names;
    }

    /** A bounded, single-line scalar, never a web address. */
    private static function sourceText(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($value === '' || preg_match('~^https?://~i', $value) === 1) {
            return null;
        }

        return mb_substr($value, 0, 80);
    }

    private static function items(mixed $raw, int $divisor): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $items = [];
        foreach (array_slice(array_values($raw), 0, self::MAX_ITEMS) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $info = is_array($item['variation_info'] ?? null) ? $item['variation_info'] : [];
            $name = self::text($info['name'] ?? null, 120);
            $qty = $item['quantity'] ?? null;
            if ($name === null || !is_int($qty) || $qty < 1) {
                continue;
            }
            $price = $info['retail_price'] ?? null;
            $items[] = [
                'sku' => self::text($info['display_id'] ?? null, 64) ?? (self::id($item['variation_id'] ?? null) ?? ''),
                'name' => $name,
                'qty' => $qty,
                'unitPrice' => is_int($price) && $price >= 0 ? self::money($price, $divisor) : '0.00',
            ];
        }

        return $items;
    }

    /** Integer storage units → a decimal string with two places. Never a float. */
    private static function money(int $units, int $divisor): string
    {
        $centavos = $divisor === 100 ? $units : $units * 100;

        return sprintf('%d.%02d', intdiv($centavos, 100), $centavos % 100);
    }

    private static function id(mixed $value): ?string
    {
        if (is_int($value) && $value > 0) {
            return (string) $value;
        }
        if (is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value) === 1) {
            return $value;
        }

        return null;
    }

    /**
     * Pancake sends UTC ("Times use ISO 8601 in UTC"), sometimes without a
     * zone suffix. A missing suffix is read as UTC, as documented.
     */
    private static function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || strlen($value) > 40) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})?$/', $value) !== 1) {
            return null;
        }

        try {
            $time = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }

        return (int) $time->format('Uv');
    }

    /** Trimmed, control characters removed, bounded. Null when absent or empty. */
    private static function text(mixed $value, int $max): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');
        if ($clean === '') {
            return null;
        }

        return mb_substr($clean, 0, $max);
    }
}
