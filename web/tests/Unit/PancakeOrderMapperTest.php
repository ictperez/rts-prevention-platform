<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Pancake\PancakeOrder;
use Rts\Domain\Pancake\PancakeOrderMapper;
use Rts\Domain\Pancake\PancakeStatusMap;
use Rts\Tests\Support\FakePancakeClient;

final class PancakeOrderMapperTest extends TestCase
{
    private function mapped(array $overrides = []): PancakeOrder
    {
        $result = PancakeOrderMapper::map(FakePancakeClient::syntheticOrder(1418, '0900 000 0101', '2026-12-14T01:00:00', $overrides));
        self::assertInstanceOf(PancakeOrder::class, $result, is_array($result) ? implode('; ', $result) : '');

        return $result;
    }

    #[Test]
    public function maps_the_documented_fields_and_keeps_nothing_else(): void
    {
        $o = $this->mapped();

        self::assertSame('1418', $o->pancakeOrderId);
        self::assertSame(0, $o->status);
        self::assertSame('Synthetic Recipient', $o->recipientName, 'the delivery recipient, not the billing name');
        self::assertSame('+639000000101', $o->phoneE164, 'the delivery phone, normalized');
        self::assertSame('c-1418', $o->pancakeCustomerId);
        self::assertSame('12 Sample Street', $o->addressLine);
        self::assertSame('Sample Barangay', $o->barangay, 'from the docs\' own spelling, commnue_name');
        self::assertSame('Sample City', $o->cityMunicipality);
        self::assertSame('Sample Province', $o->province);
        self::assertSame([['sku' => 'SKU-1', 'name' => 'Sample Shirt', 'qty' => 2, 'unitPrice' => '625.00']], $o->items);

        $kept = json_encode(get_object_vars($o));
        self::assertStringNotContainsString('not-used@example.invalid', $kept, 'email is not carried');
        self::assertStringNotContainsString('a note the platform must not keep', $kept, 'notes are not carried');
    }

    #[Test]
    public function times_without_a_zone_are_read_as_utc_as_documented(): void
    {
        self::assertSame(
            (new \DateTimeImmutable('2026-12-14T01:00:00Z'))->getTimestamp() * 1000,
            $this->mapped()->insertedAtMillis,
        );
    }

    #[Test]
    public function php_is_whole_pesos_and_php100_is_centavos(): void
    {
        self::assertSame('1250.00', $this->mapped()->codAmount);
        self::assertSame('12.50', $this->mapped(['order_currency' => 'PHP100'])->codAmount);
    }

    #[Test]
    public function an_order_in_a_currency_the_platform_does_not_understand_is_refused_not_converted(): void
    {
        $result = PancakeOrderMapper::map(FakePancakeClient::syntheticOrder(1, '09000000101', '2026-12-14T01:00:00', ['order_currency' => 'USD']));

        self::assertIsArray($result);
        self::assertStringContainsString('USD', $result[0]);
    }

    #[Test]
    public function a_list_item_without_order_currency_is_refused_rather_than_half_mapped(): void
    {
        $order = FakePancakeClient::syntheticOrder(1, '09000000101', '2026-12-14T01:00:00');
        unset($order['order_currency']);

        $result = PancakeOrderMapper::map($order);

        self::assertIsArray($result);
        self::assertStringContainsString('order_currency missing', $result[0]);
    }

    #[Test]
    public function malformed_core_fields_are_refused_with_reasons(): void
    {
        $result = PancakeOrderMapper::map(['id' => 'bad id!', 'status' => '0', 'inserted_at' => 'yesterday', 'cod' => -5]);

        self::assertIsArray($result);
        self::assertGreaterThanOrEqual(4, count($result));
    }

    #[Test]
    public function the_billing_phone_is_the_fallback_and_an_unreadable_one_is_kept_raw_not_repaired(): void
    {
        $fallback = $this->mapped(['shipping_address' => ['full_name' => 'X']]);
        self::assertSame('+639000000999', $fallback->phoneE164);

        $broken = $this->mapped(['shipping_address' => ['phone_number' => '12345'], 'bill_phone_number' => null]);
        self::assertNull($broken->phoneE164);
        self::assertSame('12345', $broken->rawPhone);
    }

    #[Test]
    public function the_waybill_is_the_partner_extend_code(): void
    {
        self::assertSame('JT0001', $this->mapped(['partner' => ['extend_code' => 'JT0001']])->waybillNo);
    }

    #[Test]
    public function statuses_map_onto_the_lifecycle_and_undecided_ones_stay_unknown(): void
    {
        self::assertSame(LifecycleState::ORDER_CREATED, PancakeStatusMap::toLifecycle(0));
        self::assertSame(LifecycleState::COURIER_HANDOVER, PancakeStatusMap::toLifecycle(2));
        self::assertSame(LifecycleState::DELIVERED, PancakeStatusMap::toLifecycle(3));
        self::assertSame(LifecycleState::RTS, PancakeStatusMap::toLifecycle(5));
        self::assertSame(LifecycleState::ORDER_CANCELLED, PancakeStatusMap::toLifecycle(6), 'D7, owner 2026-12-14');
        self::assertFalse(PancakeStatusMap::warrantsAwareness(6), 'an order first seen cancelled is never texted');
        foreach ([7, 15, 99] as $undecided) {
            self::assertSame(LifecycleState::UNKNOWN, PancakeStatusMap::toLifecycle($undecided));
        }

        self::assertTrue(PancakeStatusMap::warrantsAwareness(0));
        self::assertTrue(PancakeStatusMap::warrantsAwareness(9));
        self::assertFalse(PancakeStatusMap::warrantsAwareness(2), 'already with the courier');
        self::assertFalse(PancakeStatusMap::warrantsAwareness(6), 'cancelled');
    }
}
