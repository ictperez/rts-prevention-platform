<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Risk\ReasonCode;
use Rts\Infrastructure\Http\Template;

/**
 * The plain-language layer of the staff screens: every risk reason tells a
 * person what to do, and codes and store sources are shown as words.
 */
final class StaffScreenWordingTest extends TestCase
{
    #[Test]
    public function every_reason_that_raises_the_risk_says_what_to_do(): void
    {
        foreach (ReasonCode::cases() as $code) {
            $step = $code->nextStep();
            if ($code->isRiskReducing()) {
                self::assertSame('', $step, "{$code->value} is good news: nothing to do");
                continue;
            }
            self::assertNotSame('', $step, "{$code->value} has no next step");
            self::assertDoesNotMatchRegularExpression('~https?://|www\.~i', $step);
        }
    }

    #[Test]
    public function a_next_step_never_claims_the_platform_changes_pancake(): void
    {
        // PANCAKE_ALLOW_WRITES is closed: a step that changes the order must
        // send the person to Pancake, not imply the platform will do it.
        foreach ([ReasonCode::CANCELLATION_REQUESTED, ReasonCode::DID_NOT_ORDER, ReasonCode::INCOMPLETE_ADDRESS] as $code) {
            self::assertStringContainsString('in Pancake', $code->nextStep(), $code->value);
        }
    }

    #[Test]
    public function a_store_source_reads_as_the_page_name(): void
    {
        self::assertSame('Home Haven PH', Template::source('page:Home Haven PH'));
        self::assertSame('Page 1234 (Pancake gives no name)', Template::source('page_id:1234'));
    }

    #[Test]
    public function codes_read_as_words(): void
    {
        self::assertSame('In progress', Template::words('IN_PROGRESS'));
        self::assertSame('Send failed', Template::words('SEND_FAILED'));
    }

    #[Test]
    public function icons_are_decoration_hidden_from_screen_readers(): void
    {
        $svg = Template::icon('home');
        self::assertStringContainsString('aria-hidden="true"', $svg);
        self::assertStringNotContainsString('http', str_replace('http://www.w3.org', '', $svg));
        self::assertStringStartsWith('<svg', Template::icon('no-such-icon'), 'an unknown name draws nothing, not an error');
    }
}
