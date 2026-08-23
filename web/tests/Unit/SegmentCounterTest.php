<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Template\SegmentCounter;

/**
 * Segment counting (CLAUDE.md §7.4).
 *
 * Carriers bill by segment. One character outside GSM-7 moves the whole message
 * to UCS-2 and can double the cost without changing a word, so the count has to
 * be right before anyone quotes a price from it.
 */
final class SegmentCounterTest extends TestCase
{
    private SegmentCounter $counter;

    protected function setUp(): void
    {
        $this->counter = new SegmentCounter();
    }

    #[Test]
    public function gsm7_fits_160_characters_in_one_segment(): void
    {
        $result = $this->counter->count(str_repeat('a', 160));

        self::assertSame(1, $result->segments);
        self::assertSame('GSM-7', $result->encoding);
        self::assertTrue($result->isSingleSegment());
    }

    #[Test]
    public function one_character_over_costs_two_segments(): void
    {
        // Because concatenation spends 7 septets per part on the header, 161
        // characters do not fit in 160 + 1 - they need 153 + 8.
        $result = $this->counter->count(str_repeat('a', 161));

        self::assertSame(2, $result->segments);
        self::assertSame(153, $result->unitsPerSegment);
    }

    #[Test]
    public function concatenated_gsm7_uses_153_septets_per_part(): void
    {
        self::assertSame(2, $this->counter->count(str_repeat('a', 306))->segments);
        self::assertSame(3, $this->counter->count(str_repeat('a', 307))->segments);
        self::assertSame(4, $this->counter->count(str_repeat('a', 500))->segments);
    }

    #[Test]
    public function extended_gsm7_characters_cost_two_septets_each(): void
    {
        // The euro sign lives in the extension table.
        $result = $this->counter->count('€');

        self::assertSame('GSM-7', $result->encoding);
        self::assertSame(2, $result->units);
        self::assertSame(1, $result->characters);
    }

    #[Test]
    public function a_single_non_gsm_character_moves_the_whole_message_to_ucs2(): void
    {
        // A curly quote pasted into a template is enough. This is the failure
        // that doubles a bill without changing a word.
        $result = $this->counter->count('Your order is ready' . "\u{201C}");

        self::assertSame('UCS-2', $result->encoding);
        self::assertSame(70, $result->unitsPerSegment);
    }

    #[Test]
    public function ucs2_fits_70_units_in_one_segment_and_67_when_concatenated(): void
    {
        $accented = str_repeat("\u{0107}", 70);
        self::assertSame(1, $this->counter->count($accented)->segments);

        $longer = str_repeat("\u{0107}", 71);
        self::assertSame(2, $this->counter->count($longer)->segments);
        self::assertSame(67, $this->counter->count($longer)->unitsPerSegment);
    }

    #[Test]
    public function an_emoji_costs_two_code_units(): void
    {
        $result = $this->counter->count("\u{1F600}");

        self::assertSame('UCS-2', $result->encoding);
        self::assertSame(2, $result->units);
        self::assertSame(1, $result->characters);
    }

    #[Test]
    public function an_empty_body_is_still_one_segment(): void
    {
        self::assertSame(1, $this->counter->count('')->segments);
    }

    #[Test]
    public function the_ordinary_characters_of_a_philippine_order_stay_in_gsm7(): void
    {
        // Money, punctuation and the characters a Manila address uses must not
        // silently double the cost of every message.
        $result = $this->counter->count(
            'VELOTIX: Hi Maria Santos, your order ord_5001 (Wireless earbuds) is confirmed. '
            . 'Please prepare PHP 1,250.00 for payment on delivery to Poblacion, Makati, Metro Manila.',
        );

        self::assertSame('GSM-7', $result->encoding);
    }

    #[Test]
    public function the_description_is_readable_by_an_operator(): void
    {
        self::assertSame(
            '2 segments (GSM-7, 161/306 units)',
            $this->counter->count(str_repeat('a', 161))->describe(),
        );
    }
}
