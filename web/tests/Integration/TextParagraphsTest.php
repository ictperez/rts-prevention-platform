<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Staff\StaffUser;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Owner, 2026-12-30: "The sms preview and the sms sent have no break or space
 * in between two paragraphs. But in the template section it has."
 */
final class TextParagraphsTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        $app = $this->app();
        $app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
    }

    private function app(): App
    {
        return new App($this->db, Gates::withSmsSendingOpenForTests(), new FakeSmsTransport(self::NOW));
    }

    private static function staff(StaffRole $role): StaffUser
    {
        return new StaffUser('stf_' . $role->value, strtolower($role->value) . '@example.test', 'x', $role, true, self::NOW);
    }

    private function newOrder(): void
    {
        $this->app()->orderService->recordNewOrder(new Order(
            orderId: 'ord_1', customerId: 'cus_1', lifecycleState: LifecycleState::ORDER_CREATED, riskLevel: RiskLevel::NONE,
            codAmount: '1250.00', currency: 'PHP', addressLine: 'Unit 1', barangay: 'Poblacion', cityMunicipality: 'Makati',
            province: 'Leyte', createdAtMillis: self::NOW,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        ), self::NOW, 'intake_ord_1');
    }

    /** As a browser posts a textarea: Windows line endings, stray spaces, three empty lines. */
    private const TYPED = "{{store_name}}: Hello {{customer_name}}, we have received your order {{order_number}}.  \r\n\r\n\r\n\r\n"
        . "COD: {{total_payable}}\r\n   Delivery address: {{delivery_address}}.\r\n\r\nFor questions, {{support_contact}}.";

    private const STORED = "{{store_name}}: Hello {{customer_name}}, we have received your order {{order_number}}.\n\n"
        . "COD: {{total_payable}}\nDelivery address: {{delivery_address}}.\n\nFor questions, {{support_contact}}.";

    #[Test]
    public function a_saved_wording_keeps_its_paragraphs_with_at_most_one_empty_line(): void
    {
        $result = $this->app()->staffActions->editTemplate(
            self::staff(StaffRole::SUPERVISOR), OrderConfirmationTemplate::TEMPLATE_ID, self::TYPED, true, self::NOW + 1000,
        );

        self::assertTrue($result->ok, $result->message);
        self::assertSame(self::STORED, $this->app()->templates->find(OrderConfirmationTemplate::TEMPLATE_ID)?->body);
    }

    #[Test]
    public function the_text_handed_to_the_phone_has_the_same_paragraphs(): void
    {
        $this->app()->staffActions->editTemplate(
            self::staff(StaffRole::SUPERVISOR), OrderConfirmationTemplate::TEMPLATE_ID, self::TYPED, true, self::NOW + 1000,
        );
        $this->newOrder();

        $body = (string) $this->db->pdo->query("SELECT body FROM sms_outbox WHERE order_id = 'ord_1'")->fetchColumn();
        self::assertStringContainsString("ord_1.\n\nCOD: PHP 1250.00\nDelivery address: ", $body);
        self::assertStringNotContainsString("\r", $body);
        self::assertStringNotContainsString("\n\n\n", $body);
    }

    #[Test]
    public function the_preview_and_the_conversation_show_the_line_breaks(): void
    {
        $preview = \Rts\Application\StaffActions::previewTemplate(
            OrderConfirmationTemplate::default(self::NOW), self::TYPED,
        );
        self::assertTrue($preview['ok'], $preview['message']);
        self::assertStringContainsString("\n\nCOD: PHP", $preview['body']);

        // Every text bubble shows its body in a .sms block, which keeps line breaks on screen.
        $layout = (string) file_get_contents(__DIR__ . '/../../templates/layout.php');
        self::assertMatchesRegularExpression('/\.bubble \.sms \{ white-space: pre-line; \}/', $layout);
        foreach (['template_edit.php', 'templates.php', 'order.php', 'message_thread.php', '_actions.php'] as $file) {
            $html = (string) file_get_contents(__DIR__ . '/../../templates/' . $file);
            preg_match_all('/class="bubble[^"]*"[^>]*>\s*(?:<div class="who">.*?<\/div>\s*)?(<[a-z]+[^>]*>|<\?=)/s', $html, $m);
            foreach ($m[1] as $first) {
                self::assertSame('<div class="sms">', $first, $file . ': a text bubble without a .sms block');
            }
        }
    }

    #[Test]
    public function a_staff_reply_keeps_its_paragraphs_too(): void
    {
        $this->newOrder();
        $result = $this->app()->staffActions->replyToCustomer(
            self::staff(StaffRole::AGENT), 'cus_1', "Hello po Maria.\r\n\r\n\r\nYour parcel ships tomorrow.  ", self::NOW + 5000,
        );

        self::assertTrue($result->ok, $result->message);
        $body = (string) $this->db->pdo->query("SELECT body FROM sms_outbox WHERE message_id LIKE 'msg_STAFF_%'")->fetchColumn();
        self::assertStringEndsWith("Hello po Maria.\n\nYour parcel ships tomorrow.", $body);
    }

    #[Test]
    public function a_line_break_inside_order_data_never_splits_a_text(): void
    {
        $this->app()->customers->save(new Customer('cus_1', "Maria\nSantos", '+639000000101'));
        $this->newOrder();

        $body = (string) $this->db->pdo->query("SELECT body FROM sms_outbox WHERE order_id = 'ord_1'")->fetchColumn();
        self::assertStringContainsString('Hello Maria Santos,', $body);
        self::assertStringNotContainsString("\n", $body, 'the default wording has no paragraphs, and order data adds none');
    }
}
