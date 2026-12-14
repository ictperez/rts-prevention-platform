<?php

declare(strict_types=1);

namespace Rts\Tests\Support;

use Rts\Infrastructure\Pancake\PancakeApiException;
use Rts\Infrastructure\Pancake\PancakeClient;

/**
 * An in-memory Pancake shop. Orders are synthetic (CLAUDE.md §20.3): built by
 * {@see self::order()}, shaped like the documented single-order response.
 */
final class FakePancakeClient implements PancakeClient
{
    /** @var array<string,array<string,mixed>> */
    public array $orders = [];
    public int $calls = 0;
    public ?PancakeApiException $failWith = null;
    /** @var list<array{int,int}> windows asked for */
    public array $windows = [];

    public function put(array $order): void
    {
        $this->orders[(string) $order['id']] = $order;
    }

    public function ordersUpdatedBetween(int $startUnixSeconds, int $endUnixSeconds, int $pageNumber, int $pageSize): array
    {
        $this->calls++;
        $this->windows[] = [$startUnixSeconds, $endUnixSeconds];
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        // Like the real list: a subset of fields, no order_currency.
        $all = array_values(array_map(
            static fn (array $o): array => ['id' => $o['id'], 'status' => $o['status'], 'updated_at' => $o['updated_at']],
            $this->orders,
        ));
        $pages = array_chunk($all, $pageSize);

        return ['orders' => $pages[$pageNumber - 1] ?? [], 'totalPages' => count($pages)];
    }

    public function order(string $pancakeOrderId): array
    {
        $this->calls++;
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        return $this->orders[$pancakeOrderId] ?? throw new PancakeApiException('Pancake answered HTTP 404', 404);
    }

    public function shops(): array
    {
        $this->calls++;

        return [['id' => '1001', 'name' => 'Synthetic Shop']];
    }

    /** @var list<array{id:string,name:string,alias_name:string,parent_id:string,link:string}> */
    public array $sources = [];

    public function orderSources(): array
    {
        $this->calls++;

        return $this->sources;
    }

    /**
     * A synthetic order in the documented single-order shape.
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    public static function syntheticOrder(int $id, string $phone, string $insertedAtUtc, array $overrides = []): array
    {
        return array_replace([
            'id' => $id,
            'system_id' => $id + 90000,
            'status' => 0,
            'status_name' => 'new',
            'inserted_at' => $insertedAtUtc,
            'updated_at' => $insertedAtUtc,
            'bill_full_name' => 'Billing Name',
            'bill_phone_number' => '09000000999',
            'bill_email' => 'not-used@example.invalid',
            'note' => 'a note the platform must not keep',
            'cod' => 1250,
            'total_price' => 1250,
            'money_to_collect' => 1250,
            'order_currency' => 'PHP',
            'customer' => ['id' => 'c-' . $id, 'name' => 'Synthetic Customer'],
            'shipping_address' => [
                'full_name' => 'Synthetic Recipient',
                'phone_number' => $phone,
                'address' => '12 Sample Street',
                'full_address' => '12 Sample Street, Sample Barangay, Sample City, Sample Province',
                'commnue_name' => 'Sample Barangay',
                'district_name' => 'Sample City',
                'province_name' => 'Sample Province',
            ],
            'items' => [[
                'id' => 'i-' . $id,
                'variation_id' => 'v-1',
                'quantity' => 2,
                'variation_info' => ['name' => 'Sample Shirt', 'retail_price' => 625, 'display_id' => 'SKU-1'],
            ]],
            'partner' => ['extend_code' => null, 'partner_name' => 'J&T Express'],
        ], $overrides);
    }
}
