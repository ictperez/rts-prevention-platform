<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Template\ExpectedReplyContext;
use Rts\Domain\Template\StatusUpdateTemplates;
use Rts\Domain\Template\TemplateCategory;
use Rts\Domain\Template\TemplateRenderer;
use Rts\Domain\Template\TextLanguage;

final class StatusUpdateTemplatesTest extends TestCase
{
    /** Synthetic values, at the long end of what a real order carries. */
    private const VALUES = [
        'store_name' => 'VELOTIX',
        'customer_name' => 'Maria Synthetic Dela Cruz',
        'order_number' => '1284567',
        'total_payable' => 'PHP 1,299.00',
        'tracking_number' => '900000000001',
        'support_contact' => 'reply HELP',
    ];

    #[Test]
    public function each_renders_brand_first_in_gsm7_within_two_segments(): void
    {
        foreach (self::allOn() as $template) {
            if (in_array(TextLanguage::groupOf($template->templateId), [
                TextLanguage::groupOf(StatusUpdateTemplates::CONFIRMATION_REQUEST),
                TextLanguage::groupOf(StatusUpdateTemplates::ADDRESS_CHECK),
            ], true)) {
                continue; // asks a question on purpose; tested below
            }
            $render = (new TemplateRenderer())->render($template, self::VALUES);

            self::assertTrue($render->ok, $template->templateId . ': ' . $render->failureReason);
            self::assertStringStartsWith('VELOTIX: ', $render->body, 'the brand leads - there is no sender ID');
            self::assertStringContainsString('1284567', $render->body);
            self::assertSame('GSM-7', $render->segments?->encoding, $template->templateId . ' must stay GSM-7');
            self::assertLessThanOrEqual(2, $render->segments?->segments, $template->templateId);
            self::assertSame(ExpectedReplyContext::NONE, $render->expectedReplyContext, 'none of them asks a question');
            if (TextLanguage::groupOf($template->templateId) !== TextLanguage::groupOf(StatusUpdateTemplates::CANCELLED)) {
                self::assertStringNotContainsStringIgnoringCase('cancel', $render->body, 'cancellation is not advertised');
            }
        }
    }

    #[Test]
    public function the_address_check_asks_about_the_address_alone_in_two_parts(): void
    {
        $values = self::VALUES + ['full_address' => 'Blk 5 Lot 12 Phase 2, San Isidro, Quezon City, Metro Manila'];
        foreach ([StatusUpdateTemplates::addressCheck(0), StatusUpdateTemplates::english(StatusUpdateTemplates::addressCheck(0))] as $template) {
            $render = (new TemplateRenderer())->render($template, $values);

            self::assertTrue($render->ok, $render->failureReason);
            self::assertStringStartsWith('VELOTIX: ', $render->body);
            self::assertStringContainsString('Blk 5 Lot 12', $render->body, 'the address is what is being checked');
            self::assertStringContainsString('YES', $render->body);
            self::assertStringNotContainsString('PHP', $render->body, 'no amount: it asks about the address only');
            self::assertSame('GSM-7', $render->segments?->encoding);
            self::assertLessThanOrEqual(2, $render->segments?->segments, $template->templateId);
            self::assertSame(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION, $render->expectedReplyContext, 'a YES back is a confirmation');
            self::assertSame(TemplateCategory::ADDRESS_CHECK, $template->category);
            self::assertTrue($template->enabled, 'on: it goes only when a person presses the button');
        }
    }

    #[Test]
    public function the_confirmation_request_asks_a_question_that_a_yes_can_answer(): void
    {
        $render = (new TemplateRenderer())->render(self::on(StatusUpdateTemplates::confirmationRequest(0)), self::VALUES + [
            'item_summary' => 'Rice cooker and 1 more',
            'full_address' => 'Blk 5 Lot 12 Phase 2, San Isidro, Quezon City, Metro Manila',
        ]);

        self::assertTrue($render->ok, $render->failureReason);
        self::assertStringStartsWith('VELOTIX: ', $render->body);
        self::assertStringContainsString('Blk 5 Lot 12', $render->body, 'the full street line is what is being checked');
        self::assertSame(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION, $render->expectedReplyContext);
        self::assertSame('GSM-7', $render->segments?->encoding);
        self::assertLessThanOrEqual(3, $render->segments?->segments);
        self::assertStringNotContainsStringIgnoringCase('cancel', $render->body);
    }

    #[Test]
    public function no_default_template_carries_a_link(): void
    {
        $all = array_merge(
            self::allOn(),
            [\Rts\Domain\Template\OrderConfirmationTemplate::default(0)],
        );
        foreach ($all as $template) {
            self::assertFalse(TemplateRenderer::containsLink($template->body, true), $template->templateId);
        }
    }

    #[Test]
    public function a_template_with_a_link_never_renders(): void
    {
        foreach (['bisitahin ang shop.example.ph', 'see https://example.org/x', 'www.example.org', 'go to example.COM/sale'] as $link) {
            $template = self::on(StatusUpdateTemplates::delivered(0))->withBody('{{store_name}}: {{customer_name}} {{order_number}} ' . $link, 'test', 1);

            $render = (new TemplateRenderer())->render($template, self::VALUES);

            self::assertFalse($render->ok, $link);
            self::assertStringContainsString('link', $render->failureReason);
        }
    }

    #[Test]
    public function a_link_arriving_in_order_data_stops_the_text_but_ordinary_names_do_not(): void
    {
        $values = self::VALUES;
        $values['customer_name'] = 'see https://example.org';
        self::assertFalse((new TemplateRenderer())->render(self::on(StatusUpdateTemplates::delivered(0)), $values)->ok);

        foreach (['Ma. Cristina Reyes', 'Ma.Co Santos', 'J.R. dela Cruz'] as $name) {
            $values['customer_name'] = $name;
            self::assertTrue((new TemplateRenderer())->render(self::on(StatusUpdateTemplates::delivered(0)), $values)->ok, $name);
        }
    }

    #[Test]
    public function install_rewords_the_first_cancelled_text_that_named_a_website(): void
    {
        $db = \Rts\Infrastructure\Persistence\Database::inMemory();
        $db->migrate();
        $app = new \Rts\Application\App($db, \Rts\Application\Gates::allClosed(), new \Rts\Infrastructure\Sms\FakeSmsTransport(0));
        $new = StatusUpdateTemplates::cancelled(0);
        $app->templates->save(new \Rts\Domain\Template\SmsTemplate(
            $new->templateId, $new->category, $new->name, $new->description, $new->language,
            StatusUpdateTemplates::CANCELLED_BODY_WITH_WEBSITE,
            array_merge($new->variables, [\Rts\Domain\Template\TemplateVariable::required('website', 'old')]),
            $new->messageClass, $new->expectedReplyContext, true, $new->maxLength, 1, 0, 0, 'system',
        ));

        (new \Rts\Application\TestOrders($app))->installDefaults(1000);
        $stored = $app->templates->find(StatusUpdateTemplates::CANCELLED);

        self::assertSame($new->body, $stored->body);
        self::assertSame(3, $stored->version, 'reworded, then switched off: only two texts are on (owner, 2026-12-15)');
        self::assertFalse($stored->enabled);
        self::assertTrue((new TemplateRenderer())->render(self::on($stored), self::VALUES)->ok);
    }

    #[Test]
    public function install_rewords_the_shipped_text_from_before_the_j_and_t_line(): void
    {
        $db = \Rts\Infrastructure\Persistence\Database::inMemory();
        $db->migrate();
        $app = new \Rts\Application\App($db, \Rts\Application\Gates::allClosed(), new \Rts\Infrastructure\Sms\FakeSmsTransport(0));
        $old = array_search(StatusUpdateTemplates::COURIER_RECEIVED, StatusUpdateTemplates::SUPERSEDED, true);
        $app->templates->save(StatusUpdateTemplates::courierReceived(0)->withBody($old, 'system', 0));

        (new \Rts\Application\TestOrders($app))->installDefaults(1000);

        self::assertSame(StatusUpdateTemplates::COURIER_RECEIVED_BODY, $app->templates->find(StatusUpdateTemplates::COURIER_RECEIVED)->body);
    }

    #[Test]
    public function the_reworded_texts_cost_no_more_parts_than_the_ones_they_replace(): void
    {
        // Owner, 2026-12-15: "more professional but still friendly to all
        // ages". Politeness must not make a customer text cost more: each
        // text takes no more parts than the wording it replaced.
        $values = self::VALUES + ['item_summary' => 'Ceramic Mug Set and 2 more',
            'full_address' => '12 Rizal St, Poblacion, Makati City, Metro Manila'];
        $renderer = new TemplateRenderer();
        $checked = [];
        foreach (StatusUpdateTemplates::SUPERSEDED as $oldBody => $id) {
            if (str_contains($oldBody, '{{website}}')) {
                continue; // the wording with a link, which no longer renders at all
            }
            $current = array_values(array_filter(self::tagalogOn(), static fn ($t): bool => $t->templateId === $id))[0];
            $old = $renderer->render($current->withBody($oldBody, 'system', 0), $values);
            $new = $renderer->render($current, $values);
            self::assertTrue($new->ok, $id);
            self::assertLessThanOrEqual($old->segments?->segments, $new->segments?->segments, $id);
            $checked[$id] = true;
        }
        // The address check (2026-12-15) is new: it has no earlier wording.
        self::assertCount(count(self::tagalogOn()) - 1, $checked, 'every older text has its earlier wording on record');
    }

    #[Test]
    public function install_rewords_every_unedited_earlier_default_and_keeps_edited_ones(): void
    {
        $db = \Rts\Infrastructure\Persistence\Database::inMemory();
        $db->migrate();
        $app = new \Rts\Application\App($db, \Rts\Application\Gates::allClosed(), new \Rts\Infrastructure\Sms\FakeSmsTransport(0));
        $latestOld = [];
        foreach (StatusUpdateTemplates::SUPERSEDED as $oldBody => $id) {
            $latestOld[$id] = $oldBody;
        }
        foreach (self::reworded() as $t) {
            $body = $t->templateId === StatusUpdateTemplates::DELIVERED
                ? '{{store_name}}: {{customer_name}}, salamat sa order {{order_number}}!' // an edit by the shop
                : $latestOld[$t->templateId];
            $app->templates->save($t->withBody($body, 'staff:owner@example.test', 0));
        }

        (new \Rts\Application\TestOrders($app))->installDefaults(1000);

        foreach (self::reworded() as $t) {
            $stored = $app->templates->find($t->templateId);
            if ($t->templateId === StatusUpdateTemplates::DELIVERED) {
                self::assertStringContainsString('salamat sa order', $stored->body, 'an edited text is left alone');
                continue;
            }
            self::assertSame($t->body, $stored->body, $t->templateId);
            self::assertStringStartsWith('{{store_name}}: Hello {{customer_name}}, ', $stored->body);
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

    /** Most texts ship off (owner, 2026-12-15); these tests check the wording, so switch them on. */
    private static function on(\Rts\Domain\Template\SmsTemplate $t): \Rts\Domain\Template\SmsTemplate
    {
        return $t->enabled ? $t : $t->withEnabled(true, 'test', 0);
    }

    /** @return list<\Rts\Domain\Template\SmsTemplate> */
    /** The Tagalog texts that had an earlier wording: all but the address check. */
    private static function reworded(): array
    {
        return array_values(array_filter(self::tagalogOn(), static fn ($t): bool => $t->templateId !== StatusUpdateTemplates::ADDRESS_CHECK));
    }

    private static function tagalogOn(): array
    {
        return array_values(array_filter(self::allOn(), static fn ($t): bool => $t->language === TextLanguage::TAGALOG));
    }

    #[Test]
    public function every_text_has_an_english_wording_that_costs_no_more_parts_than_the_tagalog_one(): void
    {
        // Owner, 2026-12-15: Luzon gets Tagalog, the Visayas and Mindanao
        // English. The English wording must not make a text cost more.
        $values = self::VALUES + ['item_summary' => 'Ceramic Mug Set and 2 more',
            'full_address' => '12 Rizal St, Poblacion, Makati City, Metro Manila'];
        $renderer = new TemplateRenderer();
        foreach (self::tagalogOn() as $tagalog) {
            $english = array_values(array_filter(self::allOn(), static fn ($t): bool => $t->templateId === TextLanguage::idFor(TextLanguage::groupOf($tagalog->templateId), TextLanguage::ENGLISH)));
            self::assertCount(1, $english, $tagalog->templateId);
            self::assertSame(TextLanguage::ENGLISH, $english[0]->language);
            self::assertSame($tagalog->name, $english[0]->name, 'one text, two wordings');
            self::assertSame($tagalog->expectedReplyContext, $english[0]->expectedReplyContext);
            $t = $renderer->render($tagalog, $values);
            $e = $renderer->render($english[0], $values);
            self::assertTrue($e->ok, $english[0]->templateId . ': ' . $e->failureReason);
            self::assertSame('GSM-7', $e->segments?->encoding);
            self::assertLessThanOrEqual($t->segments?->segments, $e->segments?->segments, $english[0]->templateId);
        }
        // The first text, with the sample order the screens preview and a long one.
        foreach ([\Rts\Application\StaffActions::SAMPLE_VALUES, ['store_name' => 'VELOTIX', 'customer_name' => 'Maria Synthetic Dela Cruz', 'order_number' => '1284567',
            'item_summary' => 'Ceramic Mug Set and 2 more', 'total_payable' => 'PHP 1,299.00',
            'delivery_address' => 'Poblacion, Makati City, Metro Manila', 'support_contact' => 'reply HELP']] as $first) {
            $en = $renderer->render(\Rts\Domain\Template\OrderConfirmationTemplate::default(0), $first);
            $fil = $renderer->render(\Rts\Domain\Template\OrderConfirmationTemplate::tagalog(0), $first);
            self::assertTrue($fil->ok, $fil->failureReason);
            self::assertSame('GSM-7', $fil->segments?->encoding);
            self::assertLessThanOrEqual($en->segments?->segments, $fil->segments?->segments, 'the Tagalog first text costs no more than the English one');
        }
        // And every status text with the screens' sample order too.
        foreach (self::tagalogOn() as $tagalog) {
            $english = StatusUpdateTemplates::english($tagalog);
            $t = $renderer->render($tagalog, \Rts\Application\StaffActions::SAMPLE_VALUES);
            $e = $renderer->render($english, \Rts\Application\StaffActions::SAMPLE_VALUES);
            self::assertLessThanOrEqual($t->segments?->segments, $e->segments?->segments, $english->templateId . ' with the sample order');
        }
    }

    /** @return list<\Rts\Domain\Template\SmsTemplate> */
    private static function allOn(): array
    {
        return array_map(self::on(...), StatusUpdateTemplates::all(0));
    }
}
