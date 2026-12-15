<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gates;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Domain\Template\StatusUpdateTemplates;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Owner, 2026-12-15: "add feature in messages where we can send an sms
 * template just in case automation fails".
 */
final class SavedTextsTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const PASSWORD = 'correct horse battery';
    private const ORIGIN = ['HTTP_HOST' => 'rts.example.test', 'HTTP_ORIGIN' => 'https://rts.example.test', 'REMOTE_ADDR' => '192.0.2.10'];

    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        (new \Rts\Application\TestOrders($this->app(self::NOW)))->installDefaults(self::NOW);
        $app = $this->app(self::NOW);
        $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $app->customers->save(new Customer('cus_2', 'Ana Cruz', '+639000000202'));
        foreach (['ord_1' => 'cus_1', 'ord_2' => 'cus_2'] as $id => $customer) {
            $app->orders->save(new Order($id, $customer, LifecycleState::ORDER_PACKED, RiskLevel::NONE, '799.00', 'PHP',
                'Blk 5 Lot 12 Rizal Street', 'Poblacion', 'Makati', 'Metro Manila', self::NOW,
                [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '799.00']]));
        }
    }

    private function app(int $now): App
    {
        return new App($this->db, Gates::allClosed(), new FakeSmsTransport($now), null, Clock::fixedAt($now));
    }

    private function signedIn(StaffRole $role, string $email): array
    {
        $app = $this->app(self::NOW);
        $app->staffAuth->setPassword($email, self::PASSWORD, $role);
        $response = $app->router()->dispatch('POST', '/login', ['email' => $email, 'password' => self::PASSWORD], self::ORIGIN);

        return self::ORIGIN + ['HTTP_COOKIE' => explode(';', $response['headers']['Set-Cookie'])[0]];
    }

    private function post(int $now, array $server, string $path, array $body): array
    {
        $hash = hash('sha256', explode('=', $server['HTTP_COOKIE'], 2)[1]);
        $s = $this->db->pdo->prepare('SELECT csrf_token FROM staff_sessions WHERE session_hash = ?');
        $s->execute([$hash]);
        $response = $this->app($now)->router()->dispatch('POST', $path, $body + ['csrf' => (string) $s->fetchColumn()], $server);
        parse_str((string) parse_url($response['headers']['Location'] ?? '', PHP_URL_QUERY), $q);

        return ['ok' => ($q['fok'] ?? '') === '1', 'message' => (string) ($q['flash'] ?? '')];
    }

    private function page(array $server, string $query): string
    {
        return (string) $this->app(self::NOW)->router()->dispatch('GET', '/messages', [], $server + ['QUERY_STRING' => $query])['body'];
    }

    #[Test]
    public function an_agent_previews_then_sends_a_saved_text_through_the_usual_pipeline(): void
    {
        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        $page = $this->page($agent, 'c=cus_1');
        self::assertStringContainsString('Send a saved text', $page);
        self::assertStringNotContainsString('value="' . StatusUpdateTemplates::CONFIRMATION_REQUEST . '"', $page, 'it has its own button');
        self::assertStringContainsString('(off for automatic sending)', $page, 'off texts can still be picked');

        $preview = $this->page($agent, 'c=cus_1&tpl=' . OrderConfirmationTemplate::TEMPLATE_ID . '&ord=ord_1');
        self::assertStringContainsString('action="/orders/ord_1/send-text"', $preview);
        self::assertStringContainsString('natanggap na po namin', $preview, "the customer's wording (Luzon: Tagalog)");
        self::assertStringContainsString('not sent yet', $preview);
        self::assertSame(0, (int) $this->db->pdo->query('SELECT COUNT(*) FROM sms_outbox')->fetchColumn(), 'a preview sends nothing');

        $sent = $this->post(self::NOW, $agent, '/orders/ord_1/send-text', ['template_id' => OrderConfirmationTemplate::TEMPLATE_ID]);
        self::assertTrue($sent['ok'], $sent['message']);
        self::assertStringContainsString('NOT sent', $sent['message'], 'sending is closed here: it waits, as any text');
        $row = $this->db->pdo->query("SELECT * FROM sms_outbox WHERE message_id LIKE 'msg_HAND_%'")->fetch();
        self::assertSame('ord_1', $row['order_id']);
        self::assertSame(OrderConfirmationTemplate::TAGALOG_ID, $row['template_id']);
        self::assertStringContainsString('Saved text, sent by staff', $this->page($agent, 'c=cus_1'));
        self::assertSame(1, (int) $this->db->pdo->query("SELECT COUNT(*) FROM staff_audit WHERE action = 'SEND_SAVED_TEXT'")->fetchColumn());

        $again = $this->post(self::NOW + 60_000, $agent, '/orders/ord_1/send-text', ['template_id' => OrderConfirmationTemplate::TEMPLATE_ID]);
        self::assertFalse($again['ok'], 'a double press does not text twice');
        $delivered = $this->post(self::NOW + 60_000, $agent, '/orders/ord_1/send-text', ['template_id' => StatusUpdateTemplates::DELIVERED]);
        self::assertTrue($delivered['ok'], 'a text that is off for automatic sending can be sent by hand: ' . $delivered['message']);
    }

    #[Test]
    public function a_text_asking_to_cancel_puts_cancel_in_pancake_pos_on_the_to_do(): void
    {
        $at = self::NOW + 60_000;
        $this->app($at)->inbound->process(new \Rts\Domain\Messaging\InboundMessage('dmsg_1', '+639000000101', 'cancel ko na po', $at), $at);
        self::assertSame('CRITICAL', $this->app($at)->orders->find('ord_1')->riskLevel->value);

        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        $dashboard = (string) $this->app(self::NOW)->router()->dispatch('GET', '/', [], $agent)['body'];
        self::assertStringContainsString('Cancel order ord_1 in Pancake POS', $dashboard);
        $order = (string) $this->app(self::NOW)->router()->dispatch('GET', '/orders/ord_1', [], $agent)['body'];
        self::assertStringContainsString('Done: cancelled in Pancake', $order);
        self::assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM order_events WHERE type LIKE '%PANCAKE_WRITE%'")->fetchColumn(), 'nothing is written to Pancake');
    }

    #[Test]
    public function refusals(): void
    {
        $viewer = $this->signedIn(StaffRole::VIEWER, 'viewer@example.test');
        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        self::assertStringNotContainsString('Send a saved text', $this->page($viewer, 'c=cus_1'));
        self::assertFalse($this->post(self::NOW, $viewer, '/orders/ord_1/send-text', ['template_id' => OrderConfirmationTemplate::TEMPLATE_ID])['ok']);
        self::assertFalse($this->post(self::NOW, $agent, '/orders/ord_1/send-text', ['template_id' => StatusUpdateTemplates::CONFIRMATION_REQUEST])['ok']);
        self::assertFalse($this->post(self::NOW, $agent, '/orders/ord_1/send-text', ['template_id' => 'tpl_nope'])['ok']);
        // Another customer's order is not previewed on this customer's page.
        self::assertStringNotContainsString('/send-text"', $this->page($agent, 'c=cus_1&tpl=' . OrderConfirmationTemplate::TEMPLATE_ID . '&ord=ord_2'));
        $app = $this->app(self::NOW);
        $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101', suppressed: true));
        self::assertFalse($this->post(self::NOW, $agent, '/orders/ord_1/send-text', ['template_id' => OrderConfirmationTemplate::TEMPLATE_ID])['ok'], 'opted out');
        self::assertSame(0, (int) $this->db->pdo->query('SELECT COUNT(*) FROM sms_outbox')->fetchColumn());
    }

    #[Test]
    public function the_messages_bar_asks_sends_and_marks_confirmed_for_the_order_picked(): void
    {
        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        $page = $this->page($agent, 'c=cus_1');
        foreach (['Ask to confirm', 'Send a saved text', 'Mark as confirmed', 'Ask to confirm order', 'Ask to confirm address'] as $words) {
            self::assertStringContainsString($words, $page);
        }

        $preview = $this->page($agent, 'c=cus_1&do=ask&ask=order&ord=ord_1');
        self::assertStringContainsString('action="/orders/ord_1/request-confirmation"', $preview);
        self::assertStringContainsString('id="act-ask" checked', $preview, 'the panel stays open on the preview');
        self::assertSame(0, (int) $this->db->pdo->query('SELECT COUNT(*) FROM sms_outbox')->fetchColumn(), 'a preview sends nothing');

        $marked = $this->post(self::NOW, $agent, '/confirmations', ['order_id' => 'ord_1', 'how' => 'sms', 'back' => '/messages?c=cus_1']);
        self::assertTrue($marked['ok'], $marked['message']);
        self::assertFalse($this->post(self::NOW, $agent, '/confirmations', ['order_id' => 'ord_nope', 'how' => 'sms'])['ok']);
    }
}
