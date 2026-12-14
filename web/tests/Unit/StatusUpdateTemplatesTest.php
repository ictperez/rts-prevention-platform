<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Template\ExpectedReplyContext;
use Rts\Domain\Template\StatusUpdateTemplates;
use Rts\Domain\Template\TemplateRenderer;

final class StatusUpdateTemplatesTest extends TestCase
{
    /** Synthetic values, at the long end of what a real order carries. */
    private const VALUES = [
        'brand_name' => 'VELOTIX',
        'customer_name' => 'Maria Synthetic Dela Cruz',
        'order_number' => '1284567',
        'total_payable' => 'PHP 1,299.00',
        'tracking_number' => '900000000001',
        'support_contact' => 'reply HELP',
        'website' => 'shop.example.ph',
    ];

    #[Test]
    public function each_renders_brand_first_in_gsm7_within_two_segments(): void
    {
        foreach (StatusUpdateTemplates::all(0) as $template) {
            $render = (new TemplateRenderer())->render($template, self::VALUES);

            self::assertTrue($render->ok, $template->templateId . ': ' . $render->failureReason);
            self::assertStringStartsWith('VELOTIX: ', $render->body, 'the brand leads - there is no sender ID');
            self::assertStringContainsString('1284567', $render->body);
            self::assertSame('GSM-7', $render->segments?->encoding, $template->templateId . ' must stay GSM-7');
            self::assertLessThanOrEqual(2, $render->segments?->segments, $template->templateId);
            self::assertSame(ExpectedReplyContext::NONE, $render->expectedReplyContext, 'none of them asks a question');
            if ($template->templateId !== StatusUpdateTemplates::CANCELLED) {
                self::assertStringNotContainsStringIgnoringCase('cancel', $render->body, 'cancellation is not advertised');
            }
        }
    }

    #[Test]
    public function the_cancelled_text_is_not_sent_without_a_website(): void
    {
        $values = self::VALUES;
        unset($values['website']);

        $render = (new TemplateRenderer())->render(StatusUpdateTemplates::cancelled(0), $values);

        self::assertFalse($render->ok);
        self::assertContains('website', $render->missingVariables);
    }

    #[Test]
    public function a_website_setting_is_used_only_when_it_looks_like_one(): void
    {
        self::assertSame('shop.example.ph', \Rts\Application\App::cleanWebsite(' shop.example.ph '));
        self::assertSame('https://example.ph/shop', \Rts\Application\App::cleanWebsite('https://example.ph/shop'));
        foreach (['', 'not a site', 'javascript:alert(1)', 'example', 'https://ex ample.ph', str_repeat('a', 60) . '.ph'] as $bad) {
            self::assertSame('', \Rts\Application\App::cleanWebsite($bad), $bad);
        }
    }

    #[Test]
    public function the_shipped_text_is_not_sent_without_a_tracking_number(): void
    {
        $values = self::VALUES;
        unset($values['tracking_number']);

        $render = (new TemplateRenderer())->render(StatusUpdateTemplates::courierReceived(0), $values);

        self::assertFalse($render->ok);
        self::assertContains('tracking_number', $render->missingVariables);
    }
}
