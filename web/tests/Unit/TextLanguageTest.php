<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Template\TextLanguage as L;

final class TextLanguageTest extends TestCase
{
    #[Test]
    public function luzon_gets_tagalog_and_the_visayas_and_mindanao_english(): void
    {
        foreach (['Metro Manila', 'NCR', 'Cavite', 'Pangasinan', 'Benguet', 'Albay', 'Batangas', 'Nueva Ecija'] as $p) {
            self::assertSame(L::TAGALOG, L::choose($p)['language'], $p);
        }
        foreach (['Cebu', 'Iloilo', 'Leyte', 'Bohol', 'Negros Occidental', 'Davao del Sur', 'Bukidnon', 'Sulu', 'Zamboanga del Sur'] as $p) {
            self::assertSame(L::ENGLISH, L::choose($p)['language'], $p);
        }
    }

    #[Test]
    public function the_owners_four_exceptions(): void
    {
        self::assertSame(L::TAGALOG, L::choose('Palawan')['language']);
        foreach (['Romblon', 'Marinduque', 'Masbate'] as $p) {
            self::assertSame(L::ENGLISH, L::choose($p)['language'], $p);
            self::assertSame(L::ENGLISH, L::choose($p, '', null, ['Luzon' => L::TAGALOG, 'Visayas' => L::TAGALOG, 'Mindanao' => L::TAGALOG])['language'], $p . ' even when every area is switched');
        }
    }

    #[Test]
    public function spellings_seen_in_addresses_are_recognised(): void
    {
        self::assertSame('Luzon', L::islandGroup('Mt. Province'));
        self::assertSame('Luzon', L::islandGroup('  metro manila '));
        self::assertSame('Mindanao', L::islandGroup('Compostela Valley'));
        self::assertSame('Mindanao', L::islandGroup('Cotabato (North Cotabato)'));
        self::assertSame('Visayas', L::islandGroup('Province of Cebu'));
        self::assertSame(L::TAGALOG, L::choose('', 'Las Piñas')['language'], 'a Metro Manila city with no province');
        self::assertSame(L::TAGALOG, L::choose('', 'Quezon City')['language']);
    }

    #[Test]
    public function missing_or_unknown_gets_english_and_a_staff_choice_wins(): void
    {
        self::assertSame(L::ENGLISH, L::choose('')['language']);
        self::assertSame(L::ENGLISH, L::choose('Sample Province')['language']);
        self::assertSame(L::TAGALOG, L::choose('Cebu', '', L::TAGALOG)['language']);
        self::assertSame(L::ENGLISH, L::choose('Cavite', '', L::ENGLISH)['language']);
        self::assertStringContainsString('staff', L::choose('Cavite', '', L::ENGLISH)['reason']);
        self::assertSame(L::TAGALOG, L::choose('Cavite', '', 'xx-XX')['language'], 'an unknown choice is ignored: the area decides');
    }

    #[Test]
    public function each_area_can_be_switched(): void
    {
        $areas = ['Luzon' => L::ENGLISH, 'Visayas' => L::TAGALOG, 'Mindanao' => L::ENGLISH];
        self::assertSame(L::ENGLISH, L::choose('Cavite', '', null, $areas)['language']);
        self::assertSame(L::TAGALOG, L::choose('Cebu', '', null, $areas)['language']);
        self::assertSame(L::ENGLISH, L::choose('Davao del Sur', '', null, $areas)['language']);
        self::assertSame(L::TAGALOG, L::choose('Cavite', '', null, ['Luzon' => 'bad'] + $areas)['language'], 'a bad stored value falls back to the starting choice');
    }

    #[Test]
    public function both_wordings_of_a_text_share_a_group(): void
    {
        self::assertSame('tpl_courier_received', L::groupOf('tpl_courier_received_fil_ph'));
        self::assertSame('tpl_courier_received', L::groupOf('tpl_courier_received_en_ph'));
        self::assertSame('tpl_c_1a2b3c4d', L::groupOf('tpl_c_1a2b3c4d'));
        self::assertSame('tpl_c_1a2b3c4d_en_ph', L::idFor('tpl_c_1a2b3c4d', L::ENGLISH));
    }
}
