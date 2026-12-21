<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Template\ExpectedReplyContext;
use Rts\Domain\Template\MessageClass;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Domain\Template\SmsTemplate;
use Rts\Domain\Template\TemplateCategory;
use Rts\Domain\Template\TemplateRenderer;
use Rts\Domain\Template\TemplateVariable;

/**
 * Rendering, and the ways it must refuse.
 *
 * The refusals matter more than the successes: this message tells a customer
 * how much cash to have at the door.
 */
final class TemplateRendererTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private TemplateRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new TemplateRenderer();
    }

    /** @param list<TemplateVariable> $variables */
    private function template(
        string $body,
        array $variables,
        bool $enabled = true,
        int $maxLength = 480,
    ): SmsTemplate {
        return new SmsTemplate(
            templateId: 'tpl_test',
            category: TemplateCategory::ORDER_CONFIRMATION,
            name: 'test',
            description: '',
            language: 'en-PH',
            body: $body,
            variables: $variables,
            messageClass: MessageClass::TRANSACTIONAL,
            expectedReplyContext: ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION,
            enabled: $enabled,
            maxLength: $maxLength,
            version: 3,
            createdAtMillis: self::NOW,
            updatedAtMillis: self::NOW,
            updatedBy: 'tester',
        );
    }

    private function confirmationValues(array $overrides = []): array
    {
        return $overrides + [
            'store_name' => 'VELOTIX',
            'customer_name' => 'Maria Santos',
            'order_number' => 'ord_5001',
            'item_summary' => 'Wireless earbuds',
            'total_payable' => 'PHP 1250.00',
            'delivery_address' => 'Poblacion, Makati, Metro Manila',
            'support_contact' => 'reply HELP',
        ];
    }

    // ---- successful rendering ----

    #[Test]
    public function it_substitutes_every_declared_variable(): void
    {
        $result = $this->renderer->render(
            OrderConfirmationTemplate::default(self::NOW),
            $this->confirmationValues(),
        );

        self::assertTrue($result->ok, $result->failureReason);
        // The item summary left the first text on 2026-12-21 (owner).
        foreach (['VELOTIX', 'Maria Santos', 'ord_5001', 'PHP 1250.00', 'Makati', 'HELP'] as $expected) {
            self::assertStringContainsString($expected, $result->body, $expected);
        }
    }

    #[Test]
    public function rendering_is_deterministic(): void
    {
        $template = OrderConfirmationTemplate::default(self::NOW);

        $first = $this->renderer->render($template, $this->confirmationValues());
        $second = $this->renderer->render($template, $this->confirmationValues());

        self::assertSame($first->body, $second->body);
    }

    #[Test]
    public function the_result_records_which_template_and_version_produced_it(): void
    {
        // §7.1: a message sent in the past must always be explainable.
        $result = $this->renderer->render(
            $this->template('{{store_name}}: hello', [TemplateVariable::required('store_name')]),
            ['store_name' => 'VELOTIX'],
        );

        self::assertSame('tpl_test', $result->templateId);
        self::assertSame(3, $result->templateVersion);
        self::assertSame(ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION, $result->expectedReplyContext);
    }

    // ---- failing closed ----

    #[Test]
    public function every_required_variable_is_required(): void
    {
        // One at a time, so a template that quietly stopped needing one would
        // be caught rather than passing on the others.
        $template = OrderConfirmationTemplate::default(self::NOW);

        foreach ($template->requiredVariableNames() as $name) {
            $values = $this->confirmationValues();
            unset($values[$name]);

            $result = $this->renderer->render($template, $values);

            self::assertFalse($result->ok, "$name should have been required");
            self::assertContains($name, $result->missingVariables);
            self::assertSame('', $result->body, 'a failed render produces no body at all');
        }
    }

    #[Test]
    public function an_empty_string_is_missing_not_a_value(): void
    {
        // The dangerous case: "" would render "Please prepare  for payment",
        // which reads as a demand for an unknown amount.
        foreach (['', '   ', "\t"] as $blank) {
            $result = $this->renderer->render(
                OrderConfirmationTemplate::default(self::NOW),
                $this->confirmationValues(['total_payable' => $blank]),
            );

            self::assertFalse($result->ok, var_export($blank, true));
            self::assertContains('total_payable', $result->missingVariables);
        }
    }

    #[Test]
    public function a_null_value_is_missing_not_an_empty_string(): void
    {
        $result = $this->renderer->render(
            OrderConfirmationTemplate::default(self::NOW),
            $this->confirmationValues(['customer_name' => null]),
        );

        self::assertFalse($result->ok);
        self::assertContains('customer_name', $result->missingVariables);
    }

    #[Test]
    public function no_unresolved_placeholder_ever_reaches_a_body(): void
    {
        // The rule stated as an invariant: whatever goes wrong, a customer
        // never receives a literal {{...}}.
        $cases = [
            [],
            ['store_name' => 'VELOTIX'],
            $this->confirmationValues(['order_number' => '']),
            $this->confirmationValues(['support_contact' => null]),
        ];

        foreach ($cases as $i => $values) {
            $result = $this->renderer->render(OrderConfirmationTemplate::default(self::NOW), $values);

            self::assertStringNotContainsString('{{', $result->body, "case $i");
            self::assertStringNotContainsString('}}', $result->body, "case $i");
        }
    }

    #[Test]
    public function an_undeclared_placeholder_fails_the_render(): void
    {
        // The template is wrong, and sending it would emit a literal brace.
        $result = $this->renderer->render(
            $this->template(
                '{{store_name}}: your code is {{secret_token}}',
                [TemplateVariable::required('store_name')],
            ),
            ['store_name' => 'VELOTIX', 'secret_token' => 'abc123'],
        );

        self::assertFalse($result->ok);
        self::assertStringContainsString('undeclared', $result->failureReason);
        self::assertContains('secret_token', $result->missingVariables);
        // And nothing leaked: the value supplied for the undeclared name is
        // not in a body, because there is no body.
        self::assertStringNotContainsString('abc123', $result->body);
    }

    #[Test]
    public function a_disabled_template_never_renders(): void
    {
        // Disabling is how an administrator stops a message going out. There
        // must be no path around it.
        $result = $this->renderer->render(
            $this->template('{{store_name}}: hello', [TemplateVariable::required('store_name')], enabled: false),
            ['store_name' => 'VELOTIX'],
        );

        self::assertFalse($result->ok);
        self::assertStringContainsString('disabled', $result->failureReason);
    }

    #[Test]
    public function a_body_over_the_template_maximum_is_refused(): void
    {
        $result = $this->renderer->render(
            $this->template('{{store_name}}: {{note}}', [
                TemplateVariable::required('store_name'),
                TemplateVariable::required('note'),
            ], maxLength: 50),
            ['store_name' => 'VELOTIX', 'note' => str_repeat('a', 100)],
        );

        self::assertFalse($result->ok);
        self::assertStringContainsString('over the template maximum', $result->failureReason);
    }

    // ---- optional variables ----

    #[Test]
    public function an_optional_variable_may_be_absent_without_failing(): void
    {
        $result = $this->renderer->render(
            $this->template('{{store_name}}: hello {{nickname}}', [
                TemplateVariable::required('store_name'),
                TemplateVariable::optional('nickname'),
            ]),
            ['store_name' => 'VELOTIX'],
        );

        self::assertTrue($result->ok);
        self::assertSame('VELOTIX: hello', $result->body);
    }

    // ---- brand placement ----

    #[Test]
    public function the_brand_name_leads_the_rendered_body(): void
    {
        // §7.4: the MVP transport sends from an ordinary mobile number with no
        // sender ID. Without the brand first, the customer sees an unknown
        // number telling them to prepare cash - which reads as a scam.
        $result = $this->renderer->render(
            OrderConfirmationTemplate::default(self::NOW),
            $this->confirmationValues(),
        );

        self::assertTrue($result->ok);
        self::assertStringStartsWith('VELOTIX', $result->body);
    }

    // ---- sanitisation ----

    #[Test]
    public function interpolated_values_are_sanitised_because_order_data_is_external_input(): void
    {
        $result = $this->renderer->render(
            OrderConfirmationTemplate::default(self::NOW),
            $this->confirmationValues(['customer_name' => "Maria\x00\x07   Santos\n"]),
        );

        self::assertTrue($result->ok);
        self::assertStringContainsString('Maria Santos', $result->body);
        self::assertStringNotContainsString("\x00", $result->body);
    }

    #[Test]
    public function sanitising_does_not_html_escape_because_this_is_sms(): void
    {
        // Escaping here would put "&amp;" in front of a customer.
        $result = $this->renderer->render(
            OrderConfirmationTemplate::default(self::NOW),
            $this->confirmationValues(['customer_name' => 'Salt & Pepper']),
        );

        self::assertStringContainsString('Salt & Pepper', $result->body);
    }

    #[Test]
    public function a_space_before_a_full_stop_never_reaches_the_customer(): void
    {
        // Owner, 2026-12-21: an edited wording left a space before a full stop ("order 1234 .").
        $template = OrderConfirmationTemplate::default(self::NOW)
            ->withBody('{{store_name}}: order {{order_number}} . Salamat po , {{customer_name}} !', 'staff', self::NOW);
        $result = $this->renderer->render($template, $this->confirmationValues());

        self::assertTrue($result->ok, $result->failureReason);
        self::assertSame('VELOTIX: order ord_5001. Salamat po, Maria Santos!', $result->body);
    }
}
