<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Inbound\Normalizer;

/**
 * The eight normalization steps (INBOUND_SMS_INTENT_CATALOG.md §3).
 */
final class NormalizerTest extends TestCase
{
    private Normalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new Normalizer();
    }

    private function n(string $raw): string
    {
        return $this->normalizer->normalize($raw)->normalized;
    }

    #[Test]
    public function step_1_trims_and_collapses_internal_whitespace(): void
    {
        self::assertSame('CANCEL PO', $this->n('  cancel   po '));
        self::assertSame('WALA AKO SA BAHAY', $this->n("wala\tako\nsa   bahay"));
    }

    #[Test]
    public function step_2_uppercases(): void
    {
        self::assertSame('CANCEL', $this->n('cancel'));
        self::assertSame('CANCEL', $this->n('CaNcEl'));
    }

    #[Test]
    public function step_3_strips_diacritics(): void
    {
        self::assertSame('NONO', $this->n('Ñoño'));
        self::assertSame('JOSE', $this->n('José'));
    }

    #[Test]
    public function step_4_normalizes_curly_quotes_to_ascii(): void
    {
        // The dictionary spells it DIDN'T with an ASCII apostrophe. A phone
        // that produces the curly one would otherwise never match.
        self::assertSame("DIDN'T ORDER", $this->n("didn\u{2019}t order"));
    }

    #[Test]
    public function step_5_strips_emoji_while_keeping_plus_and_digits(): void
    {
        self::assertSame('CALL ME', $this->n('call me 😊'));
        // Digits and + survive; §3 does not strip spacing inside a number, and
        // the normalized form is not the place to reformat one.
        self::assertSame('+63 917 123 4567', $this->n('+63 917 123 4567'));
    }

    #[Test]
    public function step_6_collapses_runs_of_three_or_more(): void
    {
        self::assertSame('CANCELL', $this->n('CANCELLLL'));
        self::assertSame('HELLO', $this->n('HELLO'));
    }

    #[Test]
    public function step_7_expands_shorthand_as_whole_tokens_only(): void
    {
        self::assertSame('PLEASE CALL YOU', $this->n('pls call u'));
        self::assertSame('NUMBER 09171234567', $this->n('no. 09171234567'));
        // Whole tokens only. A substring rule would turn PULSO into PULSOYOU,
        // which is the kind of bug that survives review because nobody tests a
        // word that happens to contain U.
        self::assertSame('PULSO', $this->n('pulso'));
    }

    #[Test]
    public function step_8_always_preserves_the_raw_original(): void
    {
        $raw = '  Wala   ako sa bahay bukas 😊  ';
        $message = $this->normalizer->normalize($raw);

        self::assertSame($raw, $message->raw);
        self::assertNotSame($raw, $message->normalized);
    }

    #[Test]
    public function normalization_never_translates(): void
    {
        // Mapping HINDI to NO here would destroy exactly the information the
        // matcher needs, and would do it invisibly.
        self::assertStringContainsString('HINDI', $this->n('hindi ako umorder'));
        self::assertStringContainsString('WALA', $this->n('wala akong order'));
    }

    #[Test]
    public function normalization_is_idempotent(): void
    {
        foreach (['  cancel po ', 'CANCELLLL', 'pls call me', 'Ñoño', 'wala ako'] as $raw) {
            $once = $this->n($raw);
            self::assertSame($once, $this->n($once), "not idempotent for: $raw");
        }
    }

    #[Test]
    public function normalization_is_deterministic_across_repeated_calls(): void
    {
        $raw = 'Pa cancel na po yung order ko 😊';
        $first = $this->n($raw);
        for ($i = 0; $i < 5; $i++) {
            self::assertSame($first, $this->n($raw));
        }
    }

    #[Test]
    public function a_message_of_symbols_only_has_nothing_to_classify(): void
    {
        // Collision register row 15.
        foreach (['?!?!', '', '   ', '...', '!!!'] as $raw) {
            self::assertTrue(
                $this->normalizer->normalize($raw)->isEmpty(),
                sprintf('%s should have no classifiable content', json_encode($raw)),
            );
        }

        self::assertFalse($this->normalizer->normalize('OK')->isEmpty());
    }

    #[Test]
    public function the_shorthand_map_is_configuration(): void
    {
        // §3 step 7 calls this configuration and warns that aggressive
        // expansion creates false matches - so it has to be replaceable
        // without touching this class.
        $custom = new Normalizer(['CP' => 'MOBILE']);

        self::assertSame('MOBILE NUMBER KO', $custom->normalize('cp number ko')->normalized);
        // The default map is not silently merged in underneath.
        self::assertSame('PLS', $custom->normalize('pls')->normalized);
    }
}
