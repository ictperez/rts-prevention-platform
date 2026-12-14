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
    /**
     * Fields that may say which store or landing page an order came from.
     * Undocumented which one does (§14.3); all are kept, and staff decide.
     */
    public const SOURCE_FIELDS = [
        'order_sources', 'order_sources_name', 'page_id', 'account', 'account_name',
        'ads_source', 'p_utm_source', 'p_utm_campaign',
    ];

    /**
     * The order's source values as "field:value" pairs.
     *
     * Scalars only, trimmed and bounded. Nothing about the customer: none of
     * these fields carries a name, phone or address.
     *
     * @param array<string,mixed> $raw
     * @return list<string>
     */
    public static function sourceKeys(array $raw): array
    {
        $keys = [];
        foreach (self::SOURCE_FIELDS as $field) {
            $value = $raw[$field] ?? null;
            if (is_int($value)) {
                $value = (string) $value;
            }
            if (!is_string($value)) {
                continue;
            }
            $value = trim((string) preg_replace('/\s+/u', ' ', $value));
            if ($value === '' || preg_match('~^https?://~i', $value) === 1) {
                continue;
            }
            $keys[] = $field . ':' . mb_substr($value, 0, 80);
        }

        return $keys;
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
