<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Order\AddressCheck;

/** The address check reads only what the customer typed, never where it is. */
final class AddressCheckTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function findableAddresses(): iterable
    {
        yield 'house number and street' => ['123 Rizal St'];
        yield 'block and lot' => ['Blk 5 Lot 12 Phase 2'];
        yield 'purok' => ['Purok Mabuhay, near chapel'];
        yield 'landmark only, Filipino' => ['Tapat ng sari sari store ni Aling Nena'];
        yield 'unit in a building' => ['Unit 4B Sunrise Tower'];
        yield 'hash number' => ['#45 Mabini'];
    }

    #[Test]
    #[DataProvider('findableAddresses')]
    public function a_findable_address_has_no_findings(string $line): void
    {
        self::assertSame([], AddressCheck::findings($line, 'San Isidro', 'Quezon City', 'Metro Manila'));
    }

    #[Test]
    public function a_missing_part_is_named(): void
    {
        $findings = AddressCheck::findings('123 Rizal St', '', 'Quezon City', 'Metro Manila');

        self::assertTrue(AddressCheck::hasMissing($findings));
        self::assertSame(['No barangay'], AddressCheck::messages($findings, 'missing'));
    }

    /** @return iterable<string,array{string}> */
    public static function placeholders(): iterable
    {
        foreach (['n/a', 'NA', 'none', 'test', 'asdf', 'xxxx', '...', '-', 'wala', 'same'] as $p) {
            yield $p => [$p];
        }
    }

    #[Test]
    #[DataProvider('placeholders')]
    public function placeholder_text_counts_as_missing(string $line): void
    {
        $findings = AddressCheck::findings($line, 'San Isidro', 'Quezon City', 'Metro Manila');

        self::assertTrue(AddressCheck::hasMissing($findings));
    }

    /** @return iterable<string,array{string,string}> */
    public static function unclearAddresses(): iterable
    {
        yield 'name of a place, nothing else' => ['Santos residence', 'No house/lot/block number'];
        yield 'too short' => ['Bayan', 'very short'];
        yield 'repeats the barangay' => ['San Isidro', 'repeats the barangay'];
        yield 'repeats the city' => ['quezon city', 'repeats the city'];
        yield 'numbers only' => ['12345', 'numbers only'];
    }

    #[Test]
    #[DataProvider('unclearAddresses')]
    public function a_hard_to_find_address_is_unclear_not_missing(string $line, string $expected): void
    {
        $findings = AddressCheck::findings($line, 'San Isidro', 'Quezon City', 'Metro Manila');

        self::assertFalse(AddressCheck::hasMissing($findings));
        self::assertTrue(AddressCheck::hasUnclear($findings));
        self::assertStringContainsString($expected, implode(' | ', AddressCheck::messages($findings, 'unclear')));
    }
}
