<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gates;
use Rts\Application\TodoList;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Staff\StaffUser;
use Rts\Domain\Template\StatusUpdateTemplates;
use Rts\Domain\Template\TemplateCategory;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Owner, 2026-12-15: "Add sms template of address confirmation. This is
 * different to order confirmation. For the to-do list with orders that has
 * suspicious address."
 */
final class AddressCheckTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;
    private const PASSWORD = 'correct horse battery';
    private const ORIGIN = ['HTTP_HOST' => 'rts.example.test', 'HTTP_ORIGIN' => 'https://rts.example.test', 'REMOTE_ADDR' => '192.0.2.10'];

    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        $app = $this->app(self::NOW);
        (new \Rts\Application\TestOrders($app))->installDefaults(self::NOW);
        $app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        // The street line only repeats the barangay: complete, but a rider
        // has nothing to find the door with.
        $app->orders->save(new Order('ord_1', 'cus_1', LifecycleState::ORDER_PACKED, RiskLevel::NONE, '799.00', 'PHP',
            'Poblacion', 'Poblacion', 'Makati', 'Metro Manila', self::NOW,
            [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '799.00']]));
        $app->risk->assess($app->orders->find('ord_1'), self::NOW);
    }

    private function app(int $now): App
    {
        return new App($this->db, Gates::withSmsSendingOpenForTests(), new FakeSmsTransport($now), null, Clock::fixedAt($now));
    }

    private static function staff(StaffRole $role): StaffUser
    {
        return new StaffUser('stf_' . $role->value, strtolower($role->value) . '@example.test', 'x', $role, true, self::NOW);
    }

    #[Test]
    public function an_unclear_address_raises_the_risk_and_its_next_step_names_the_address_check(): void
    {
        $assessment = $this->app(self::NOW)->orders->latestRiskAssessment('ord_1');

        self::assertSame(RiskLevel::MEDIUM, $assessment->level);
        self::assertTrue($assessment->hasReason(ReasonCode::ADDRESS_UNCLEAR));
        self::assertStringContainsString('confirm the address', ReasonCode::ADDRESS_UNCLEAR->nextStep());
    }

    #[Test]
    public function the_button_texts_the_address_alone_with_its_own_limits(): void
    {
        $app = $this->app(self::NOW);
        $result = $app->staffActions->requestAddressCheck(self::staff(StaffRole::AGENT), 'ord_1', self::NOW);

        self::assertTrue($result->ok, $result->message);
        $sent = $app->staffActions->sentByButton('ord_1', TemplateCategory::ADDRESS_CHECK);
        self::assertCount(1, $sent);
        self::assertSame('msg_ADDRCHECK_ord_1_1', $sent[0]['message_id']);
        self::assertStringContainsString('address', (string) $sent[0]['body']);
        self::assertStringContainsString('Poblacion, Makati', (string) $sent[0]['body']);
        self::assertStringNotContainsString('799', (string) $sent[0]['body'], 'no amount, no items: the address only');
        self::assertSame([], $app->staffActions->sentByButton('ord_1', TemplateCategory::ORDER_REVIEW), 'not a confirmation request');

        $again = $this->app(self::NOW + self::HOUR)->staffActions->requestAddressCheck(self::staff(StaffRole::AGENT), 'ord_1', self::NOW + self::HOUR);
        self::assertFalse($again->ok);
        self::assertStringContainsString('12 hours', $again->message);

        // The confirmation request is counted on its own.
        $confirm = $this->app(self::NOW + self::HOUR)->staffActions->requestConfirmation(self::staff(StaffRole::AGENT), 'ord_1', self::NOW + self::HOUR);
        self::assertTrue($confirm->ok, $confirm->message);

        $viewer = $app->staffActions->requestAddressCheck(self::staff(StaffRole::VIEWER), 'ord_1', self::NOW + 13 * self::HOUR);
        self::assertFalse($viewer->ok);

        $actions = $this->db->pdo->query("SELECT action FROM staff_audit WHERE action = 'REQUEST_ADDRESS_CHECK'")->fetchAll();
        self::assertCount(1, $actions);
    }

    #[Test]
    public function a_yes_to_the_address_check_clears_the_unclear_address(): void
    {
        $app = $this->app(self::NOW);
        self::assertTrue($app->staffActions->requestAddressCheck(self::staff(StaffRole::AGENT), 'ord_1', self::NOW)->ok);

        $later = $this->app(self::NOW + self::HOUR);
        $later->inbound->process(new InboundMessage('dmsg_yes', '+639000000101', 'Yes po', self::NOW + self::HOUR), self::NOW + self::HOUR);
        $after = $later->risk->assess($later->orders->find('ord_1'), self::NOW + 2 * self::HOUR);

        self::assertFalse($after->hasReason(ReasonCode::ADDRESS_UNCLEAR), 'a YES answers the address check');
        self::assertSame(RiskLevel::NONE, $after->level);
    }

    #[Test]
    public function it_is_kept_out_of_saved_texts_and_automations(): void
    {
        $app = $this->app(self::NOW);

        $hand = $app->staffActions->sendSavedText(self::staff(StaffRole::AGENT), 'ord_1', StatusUpdateTemplates::ADDRESS_CHECK, self::NOW);
        self::assertFalse($hand->ok);
        self::assertStringContainsString('Ask customer to confirm the address', $hand->message);

        $auto = $app->staffActions->createAutomation(self::staff(StaffRole::SUPERVISOR), 'Address', 'ORDER_CREATED', StatusUpdateTemplates::ADDRESS_CHECK, true, self::NOW);
        self::assertFalse($auto->ok, 'a text that asks a question is sent only by a person');
    }

    #[Test]
    public function the_to_do_asks_then_waits_then_calls(): void
    {
        $order = $this->app(self::NOW)->orders->find('ord_1');
        $build = static fn (array $address, int $now): array => TodoList::build(
            [], [], [], [$order], ['ord_1' => '131607'], ['cus_1' => 'Maria Santos'], ['ord_1' => 'the address may be hard to find'],
            [], $now, true, false, $address,
        );
        $task = static fn (array $tasks): array => $tasks[0];

        $ask = $task($build(['ord_1' => ['kind' => 'unclear', 'sentAt' => null, 'repliedAt' => null]], self::NOW));
        self::assertSame('Confirm the address of order 131607', $ask['title']);
        self::assertSame('/orders/ord_1?do=ask&ask=address#actions', $ask['href'], 'straight to the text, previewed');
        self::assertSame('Ask', $ask['button']);
        self::assertSame(TodoList::TODAY, $ask['urgency']);

        $wait = $task($build(['ord_1' => ['kind' => 'unclear', 'sentAt' => self::NOW, 'repliedAt' => null]], self::NOW + 3 * self::HOUR));
        self::assertSame('Waiting for the address reply on order 131607', $wait['title']);
        self::assertSame(TodoList::LATER, $wait['urgency']);
        self::assertStringContainsString('3 h ago', $wait['meta']);

        $call = $task($build(['ord_1' => ['kind' => 'missing', 'sentAt' => self::NOW, 'repliedAt' => null]], self::NOW + 25 * self::HOUR));
        self::assertSame('Call about the address of order 131607', $call['title']);
        self::assertSame(TodoList::TODAY, $call['urgency']);

        $reply = $task($build(['ord_1' => ['kind' => 'missing', 'sentAt' => self::NOW, 'repliedAt' => self::NOW + self::HOUR]], self::NOW + 2 * self::HOUR));
        self::assertSame('Check the address reply for order 131607', $reply['title']);

        $plain = $task($build([], self::NOW));
        self::assertSame('Check order 131607', $plain['title'], 'other flagged orders are unchanged');
    }

    #[Test]
    public function the_dashboard_and_order_page_offer_the_address_check(): void
    {
        $app = $this->app(self::NOW);
        $app->staffAuth->setPassword('agent@example.test', self::PASSWORD, StaffRole::AGENT);
        $login = $app->router()->dispatch('POST', '/login', ['email' => 'agent@example.test', 'password' => self::PASSWORD], self::ORIGIN);
        $server = self::ORIGIN + ['HTTP_COOKIE' => explode(';', $login['headers']['Set-Cookie'])[0]];

        $dashboard = (string) $this->app(self::NOW)->router()->dispatch('GET', '/', [], $server)['body'];
        self::assertStringContainsString('Confirm the address of order ord_1', $dashboard);

        $page = (string) $this->app(self::NOW)->router()->dispatch('GET', '/orders/ord_1', [], $server)['body'];
        self::assertStringContainsString('Ask to confirm address', $page);
        self::assertStringContainsString('Mark as confirmed', $page);
        self::assertStringNotContainsString('/orders/ord_1/address-check', $page, 'nothing to send before the preview');
        $page = (string) $this->app(self::NOW)->router()->dispatch('GET', '/orders/ord_1', [], $server + ['QUERY_STRING' => 'do=ask&ask=address'])['body'];
        self::assertStringContainsString('/orders/ord_1/address-check', $page);
        self::assertStringContainsString('pakikumpirma po ang address', $page, 'the text the customer gets, before it is sent');
        self::assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE message_id LIKE 'msg_ADDRCHECK_%'")->fetchColumn(), 'a preview sends nothing');

        $hash = hash('sha256', explode('=', $server['HTTP_COOKIE'], 2)[1]);
        $s = $this->db->pdo->prepare('SELECT csrf_token FROM staff_sessions WHERE session_hash = ?');
        $s->execute([$hash]);
        $response = $this->app(self::NOW)->router()->dispatch('POST', '/orders/ord_1/address-check', ['csrf' => (string) $s->fetchColumn(), 'back' => '/orders/ord_1'], $server);
        parse_str((string) parse_url($response['headers']['Location'] ?? '', PHP_URL_QUERY), $q);
        self::assertSame('1', $q['fok'] ?? '', (string) ($q['flash'] ?? ''));

        $dashboard = (string) $this->app(self::NOW + self::HOUR)->router()->dispatch('GET', '/', [], $server)['body'];
        self::assertStringContainsString('Waiting for the address reply on order ord_1', $dashboard);
    }
}
