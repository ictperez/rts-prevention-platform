<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Controllers;
use Rts\Application\Gates;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Intervention\InterventionStatus;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Order\Transition;
use Rts\Domain\Order\TransitionSource;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Domain\Template\StatusUpdateTemplates;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The owner's feedback of 2026-12-21 ("Velotix RTS Program Feedback"):
 * the conversation on the order page, the to-do preview, a name on every
 * row, priority customers, searching message text, shipped-order steps and
 * cases that close themselves once the order ends.
 */
final class FeedbackRoundTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;
    private const PASSWORD = 'correct horse battery';
    private const PHONE = '+639000000101';
    private const ORIGIN = ['HTTP_HOST' => 'rts.example.test', 'HTTP_ORIGIN' => 'https://rts.example.test', 'REMOTE_ADDR' => '192.0.2.10'];

    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        $app = $this->app(self::NOW);
        $app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $app->templates->save(OrderConfirmationTemplate::tagalog(self::NOW));
        foreach (StatusUpdateTemplates::all(self::NOW) as $template) {
            $app->templates->save($template);
        }
        $app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $app->customers->save(new Customer('cus_1', 'Maria Santos', self::PHONE));
    }

    private function app(int $now): App
    {
        return new App($this->db, Gates::allClosed(), new FakeSmsTransport($now), null, Clock::fixedAt($now));
    }

    /** @return array<string,string> */
    private function signedIn(StaffRole $role, string $email = 'agent@example.test'): array
    {
        $app = $this->app(self::NOW);
        $app->staffAuth->setPassword($email, self::PASSWORD, $role);
        $response = $app->router()->dispatch('POST', '/login', ['email' => $email, 'password' => self::PASSWORD], self::ORIGIN);
        self::assertSame(302, $response['status']);

        return self::ORIGIN + ['HTTP_COOKIE' => explode(';', $response['headers']['Set-Cookie'])[0]];
    }

    private function csrf(array $server): string
    {
        $statement = $this->db->pdo->prepare('SELECT csrf_token FROM staff_sessions WHERE session_hash = ?');
        $statement->execute([hash('sha256', explode('=', $server['HTTP_COOKIE'], 2)[1])]);

        return (string) $statement->fetchColumn();
    }

    /** @return array{ok:?bool,message:string} */
    private function post(array $server, string $path, array $body = []): array
    {
        $response = $this->app(self::NOW)->router()->dispatch('POST', $path, $body + ['csrf' => $this->csrf($server)], $server);
        parse_str((string) parse_url($response['headers']['Location'] ?? '', PHP_URL_QUERY), $query);

        return ['ok' => isset($query['fok']) ? $query['fok'] === '1' : null, 'message' => (string) ($query['flash'] ?? '')];
    }

    private function get(array $server, string $path, string $query = '', int $now = self::NOW): string
    {
        $response = $this->app($now)->router()->dispatch('GET', $path, [], $server + ['QUERY_STRING' => $query]);
        self::assertSame(200, $response['status'], $path . '?' . $query);

        return (string) $response['body'];
    }

    private function order(string $orderId = 'ord_1', string $customerId = 'cus_1', int $at = self::NOW): void
    {
        $app = $this->app($at);
        $app->orderService->recordNewOrder(new Order(
            orderId: $orderId,
            customerId: $customerId,
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: 'Blk 5 Lot 12 Rizal Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: $at,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        ), $at, 'intake_' . $orderId);
        $app->risk->assess($app->orders->find($orderId), $at);
    }

    private function move(string $orderId, LifecycleState $to, int $at): void
    {
        $app = $this->app($at);
        $app->orderService->applyTransition($app->orders->find($orderId), new Transition($to, TransitionSource::PANCAKE, 'evt_' . $to->value . $orderId, 'pancake-sync', $at));
    }

    private function inbound(string $body, int $at, string $phone = self::PHONE): void
    {
        $this->app($at)->inbound->process(new InboundMessage('dmsg_' . bin2hex(random_bytes(6)), $phone, $body, $at), $at);
    }

    #[Test]
    public function the_order_page_shows_both_sides_of_the_conversation_in_time_order(): void
    {
        // Feedback item 1: a customer's cancellation reply was not shown.
        $this->order();
        $this->inbound('pa cancel na lang po ng order ko', self::NOW + self::HOUR);

        $page = $this->get($this->signedIn(StaffRole::VIEWER), '/orders/ord_1');

        self::assertStringContainsString('Conversation (2)', $page);
        self::assertStringNotContainsString('Texts to the customer', $page);
        self::assertStringContainsString('pa cancel na lang po ng order ko', $page);
        self::assertStringContainsString('bubble in', $page, 'the customer text looks different');
        self::assertLessThan(strpos($page, 'pa cancel na lang po'), strpos($page, 'natanggap na po namin'), 'oldest first');
        self::assertStringContainsString('Open messages', $page);
    }

    #[Test]
    public function the_to_do_quotes_what_the_customer_wrote_and_when(): void
    {
        // Feedback item 2.
        $this->order();
        $this->inbound('Kailan po darating yung order ko? Wala po kasi ako sa bahay bukas ng umaga hanggang hapon, sa trabaho po ako buong araw.', self::NOW + self::HOUR);

        $page = $this->get($this->signedIn(StaffRole::AGENT), '/', '', self::NOW + 2 * self::HOUR);

        self::assertStringContainsString('Reply to Maria Santos', $page);
        self::assertStringContainsString('task-quote', $page);
        self::assertStringContainsString('Kailan po darating yung order ko?', $page);
        self::assertStringContainsString('...', $page, 'a long text is cut off');
    }

    #[Test]
    public function every_row_has_a_customer_name_however_many_customers_there_are(): void
    {
        // Feedback item 3: the screens read the first 500 customers by name
        // only, so a customer later in the alphabet showed as a blank.
        $app = $this->app(self::NOW);
        for ($i = 0; $i < 510; ++$i) {
            $app->customers->save(new Customer(sprintf('cus_a%03d', $i), sprintf('Aaron %03d', $i), sprintf('+63900100%04d', $i)));
        }
        $app->customers->save(new Customer('cus_z', 'Zenaida Reyes', '+639000000199'));
        $app->customers->save(new Customer('cus_nameless', '', '+639000000198'));
        $this->order('ord_z', 'cus_z');
        $this->order('ord_n', 'cus_nameless');
        $this->inbound('wala akong order', self::NOW + self::HOUR, '+639000000199');
        $this->inbound('wala akong order', self::NOW + self::HOUR, '+639000000198');

        $agent = $this->signedIn(StaffRole::AGENT);
        $dashboard = $this->get($agent, '/', '', self::NOW + 2 * self::HOUR);
        $cases = $this->get($agent, '/interventions', '', self::NOW + 2 * self::HOUR);

        foreach ([$dashboard, $cases] as $page) {
            self::assertStringContainsString('Zenaida Reyes', $page);
            self::assertStringContainsString('(no name on record)', $page);
            self::assertStringNotContainsString('Reply to a customer', $page);
        }
        self::assertSame('No customer on record', Controllers::customerLabel(null));
        self::assertStringEndsWith('0198 (no name on record)', Controllers::customerLabel($app->customers->find('cus_nameless')));
    }

    #[Test]
    public function a_case_lists_each_reason_once(): void
    {
        // Feedback: "Did not order, Did not order".
        $this->order();
        $this->inbound('wala akong order', self::NOW + self::HOUR);

        $case = $this->app(self::NOW)->interventions->forOrder('ord_1')[0];
        self::assertSame(count(array_unique($case->reasonWords())), count($case->reasonWords()));
        self::assertStringNotContainsString('Did not order, Did not order', $this->get($this->signedIn(StaffRole::VIEWER), '/interventions'));
    }

    #[Test]
    public function a_customer_with_a_delivered_order_is_a_priority_customer_unless_staff_say_otherwise(): void
    {
        // Feedback item 4: automatic from a delivered order, with a switch to override.
        $app = $this->app(self::NOW);
        $app->customers->save(new Customer('cus_2', 'Ben Cruz', '+639000000102'));
        $this->order('ord_1');
        $this->order('ord_2', 'cus_2');
        self::assertFalse($app->priority->status('cus_1')['on']);

        $this->move('ord_1', LifecycleState::DELIVERED, self::NOW + self::HOUR);
        self::assertSame(['on' => true, 'chosen' => null, 'delivered' => 1], $app->priority->status('cus_1'));

        $viewer = $this->signedIn(StaffRole::VIEWER, 'viewer@example.test');
        self::assertFalse($this->post($viewer, '/customers/cus_2/priority', ['choice' => 'on'])['ok'], 'a viewer cannot change it');
        $agent = $this->signedIn(StaffRole::AGENT);
        self::assertTrue($this->post($agent, '/customers/cus_2/priority', ['choice' => 'on'])['ok']);
        self::assertTrue($this->post($agent, '/customers/cus_1/priority', ['choice' => 'off'])['ok']);
        self::assertSame(['cus_2' => true], $app->priority->forCustomers(['cus_1', 'cus_2']));
        self::assertSame(2, (int) $this->db->pdo->query("SELECT COUNT(*) FROM staff_audit WHERE action = 'CUSTOMER_PRIORITY'")->fetchColumn());

        $orders = $this->get($agent, '/orders', 'prio=1');
        self::assertStringContainsString('href="/orders/ord_2"', $orders);
        self::assertStringNotContainsString('href="/orders/ord_1"', $orders);
        self::assertStringContainsString('class="prio"', $orders);
        $customers = $this->get($agent, '/customers', 'filter=priority');
        self::assertStringContainsString('Ben Cruz', $customers);

        self::assertTrue($this->post($agent, '/customers/cus_1/priority', ['choice' => 'auto'])['ok']);
        self::assertTrue($app->priority->status('cus_1')['on'], 'automatic again: one delivered order');
    }

    #[Test]
    public function messages_search_the_words_of_both_sides_within_a_date_range(): void
    {
        // Feedback item 5.
        $app = $this->app(self::NOW);
        $app->customers->save(new Customer('cus_2', 'Ben Cruz', '+639000000102'));
        $this->order('ord_1');
        $this->order('ord_2', 'cus_2');
        $this->inbound('kailan po darating?', self::NOW + self::HOUR);
        $this->inbound('salamat po', self::NOW + self::HOUR, '+639000000102');
        $agent = $this->signedIn(StaffRole::AGENT);
        $now = self::NOW + 2 * self::HOUR;

        $found = $this->get($agent, '/messages', 'show=all&words=darating', $now);
        self::assertStringContainsString('<mark>darating</mark>', $found);
        self::assertStringContainsString('c=cus_1', $found);
        self::assertStringNotContainsString('c=cus_2', $found);

        $ours = $this->get($agent, '/messages', 'show=all&words=natanggap', $now);
        self::assertStringContainsString('c=cus_1', $ours, 'our texts are searched too');
        self::assertStringContainsString('c=cus_2', $ours);

        self::assertStringNotContainsString('c=cus_1', $this->get($agent, '/messages', 'show=all&words=darating&when=range&from=2030-01-01&to=2030-01-02', $now));

        $filter = Controllers::messageFilter(['when' => 'yesterday'], $now);
        self::assertSame(86_400_000, $filter['to'] - $filter['from']);
        self::assertSame('range', Controllers::messageFilter(['from' => '2026-12-01'], $now)['when']);
    }

    #[Test]
    public function a_shipped_order_is_not_told_to_cancel_in_pancake(): void
    {
        // Feedback: shipped orders still said "Cancel
        // the order in Pancake POS before it ships".
        self::assertSame('Cancel the order in Pancake POS before it ships.', ReasonCode::CANCELLATION_REQUESTED->nextStep());
        self::assertStringContainsString('J&T', ReasonCode::CANCELLATION_REQUESTED->nextStep(true));
        self::assertStringContainsString('J&T', ReasonCode::DID_NOT_ORDER->nextStep(true));
        self::assertSame(ReasonCode::NOT_CONFIRMED->nextStep(), ReasonCode::NOT_CONFIRMED->nextStep(true));

        $this->order();
        $this->inbound('pa cancel na lang po', self::NOW + self::HOUR);
        $this->move('ord_1', LifecycleState::IN_TRANSIT, self::NOW + 2 * self::HOUR);
        $agent = $this->signedIn(StaffRole::AGENT);

        $page = $this->get($agent, '/orders/ord_1', '', self::NOW + 3 * self::HOUR);
        self::assertStringNotContainsString('before it ships', $page);
        self::assertStringContainsString('Already shipped', $page);
        $dashboard = $this->get($agent, '/', '', self::NOW + 3 * self::HOUR);
        self::assertStringContainsString('it has already shipped', $dashboard);
        self::assertStringNotContainsString('in Pancake POS</', $dashboard);
        self::assertStringContainsString('It has already shipped', $this->get($agent, '/interventions', '', self::NOW + 3 * self::HOUR));
    }

    #[Test]
    public function a_case_closes_itself_once_the_order_is_delivered(): void
    {
        // Feedback: a delivered order kept an overdue "Coordinate a
        // workable delivery time" case.
        $this->order();
        $this->inbound('wala po ako sa bahay bukas', self::NOW + self::HOUR);
        $app = $this->app(self::NOW);
        $open = array_filter($app->interventions->forOrder('ord_1'), static fn ($c): bool => $c->isOpen());
        self::assertNotEmpty($open);

        $this->move('ord_1', LifecycleState::DELIVERED, self::NOW + 2 * self::HOUR);
        // Before this release an ended order's case stayed open; install closes it.
        self::assertGreaterThan(0, $this->app(self::NOW + 3 * self::HOUR)->interventionService->closeForEndedOrders(self::NOW + 3 * self::HOUR));

        foreach ($app->interventions->forOrder('ord_1') as $case) {
            self::assertSame(InterventionStatus::EXPIRED, $case->status);
            self::assertSame('order delivered: closed by itself', $case->outcome);
            self::assertSame(LifecycleState::DELIVERED, $case->orderTerminalState);
        }
        self::assertSame(0, $app->interventionService->closeForEndedOrders(self::NOW + 4 * self::HOUR), 'idempotent');
        self::assertStringNotContainsString('Order ord_1', $this->get($this->signedIn(StaffRole::VIEWER), '/interventions'));
    }
}
