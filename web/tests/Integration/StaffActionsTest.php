<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gates;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\OrderQuery;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Domain\Template\StatusUpdateTemplates;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The staff buttons (slice 11), driven through the real router so sign-in,
 * same-origin, CSRF and the role check are all on the path.
 *
 * The first test is the owner's request end to end: a high-risk order, a
 * staff member presses "Ask customer to confirm", the customer texts OO, and
 * the risk goes back to None.
 */
final class StaffActionsTest extends TestCase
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
            // The confirmation request ships on since 2026-12-15 (it once
            // shipped off); kept explicit here, the tests are about the button.
            $app->templates->save($template->templateId === StatusUpdateTemplates::CONFIRMATION_REQUEST
                ? $template->withEnabled(true, 'lead@example.test', self::NOW)
                : $template);
        }
        $app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $app->customers->save(new Customer('cus_1', 'Maria Santos', self::PHONE));
    }

    /** One App per moment: the clock is fixed, the database is shared. */
    private function app(int $now, ?Gates $gates = null): App
    {
        return new App($this->db, $gates ?? Gates::allClosed(), new FakeSmsTransport($now), null, Clock::fixedAt($now));
    }

    /** @return array<string,string> server values carrying a signed-in session of the given role */
    private function signedIn(StaffRole $role, string $email = 'agent@example.test', int $at = self::NOW): array
    {
        $app = $this->app($at);
        $app->staffAuth->setPassword($email, self::PASSWORD, $role);
        $response = $app->router()->dispatch('POST', '/login', ['email' => $email, 'password' => self::PASSWORD], self::ORIGIN);
        self::assertSame(302, $response['status']);

        return self::ORIGIN + ['HTTP_COOKIE' => explode(';', $response['headers']['Set-Cookie'])[0]];
    }

    private function csrf(array $server): string
    {
        $hash = hash('sha256', explode('=', $server['HTTP_COOKIE'], 2)[1]);
        $statement = $this->db->pdo->prepare('SELECT csrf_token FROM staff_sessions WHERE session_hash = ?');
        $statement->execute([$hash]);

        return (string) $statement->fetchColumn();
    }

    /** @return array{status:int,ok:?bool,message:string,location:string} */
    private function post(int $now, array $server, string $path, array $body = [], ?Gates $gates = null): array
    {
        $response = $this->app($now, $gates)->router()->dispatch('POST', $path, $body + ['csrf' => $this->csrf($server)], $server);
        $location = $response['headers']['Location'] ?? '';
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return [
            'status' => $response['status'],
            'ok' => isset($query['fok']) ? $query['fok'] === '1' : null,
            'message' => (string) ($query['flash'] ?? ''),
            'location' => $location,
        ];
    }

    private function order(string $orderId = 'ord_1', string $amount = '1250.00', int $createdAt = self::NOW, string $addressLine = 'Blk 5 Lot 12 Rizal Street', string $province = 'Metro Manila', string $customerId = 'cus_1'): Order
    {
        $order = new Order(
            orderId: $orderId,
            customerId: $customerId,
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: $amount,
            currency: 'PHP',
            addressLine: $addressLine,
            barangay: 'Poblacion',
            cityMunicipality: $province === 'Metro Manila' ? 'Makati' : 'Town',
            province: $province,
            createdAtMillis: $createdAt,
            items: [['sku' => 'S1', 'name' => 'Earbuds', 'qty' => 1, 'unitPrice' => $amount]],
        );
        $app = $this->app($createdAt);
        $app->orderService->recordNewOrder($order, $createdAt, 'intake_' . $orderId);
        // The Pancake sync assesses each order it imports; so does this helper.
        $app->risk->assess($app->orders->find($orderId), $createdAt);

        return $order;
    }

    private function inbound(string $body, int $at, ?Gates $gates = null): void
    {
        $this->app($at, $gates)->inbound->process(new InboundMessage('dmsg_' . bin2hex(random_bytes(6)), self::PHONE, $body, $at), $at);
    }

    /** @return array{status:int,body:string} */
    private function get(array $server, string $path, string $query = ''): array
    {
        $response = $this->app(self::NOW)->router()->dispatch('GET', $path, [], $server + ['QUERY_STRING' => $query]);

        return ['status' => $response['status'], 'body' => (string) $response['body']];
    }

    /** The rewording counts of a refresh, without the handover ones. */
    private static function core(array $r): array
    {
        return array_intersect_key($r, ['reworded' => 0, 'stopped' => 0, 'requeued' => 0]);
    }

    private function risk(string $orderId = 'ord_1'): RiskLevel
    {
        return $this->app(self::NOW)->orders->find($orderId)->riskLevel;
    }

    #[Test]
    public function asking_a_high_risk_customer_to_confirm_and_getting_oo_brings_the_risk_to_none(): void
    {
        // Sending open to this one test number only, so the question really
        // reaches the handset: a reply is read against what was *sent*.
        $open = Gates::withSmsSendingOpenToAllowlistForTests([self::PHONE]);
        $this->order();
        $this->inbound('wala po ako sa bahay bukas', self::NOW + self::HOUR, $open);
        self::assertContains($this->risk(), [RiskLevel::HIGH, RiskLevel::CRITICAL], 'unavailability makes the order high risk');

        $agent = $this->signedIn(StaffRole::AGENT);
        $result = $this->post(self::NOW + 2 * self::HOUR, $agent, '/orders/ord_1/request-confirmation', [], $open);

        self::assertSame(303, $result['status']);
        self::assertTrue($result['ok'], $result['message']);
        $sent = $this->db->pdo->query("SELECT body, status, expected_reply_context FROM sms_outbox WHERE message_id LIKE 'msg_CONFIRM_ord_1_%'")->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($sent);
        self::assertSame('ORDER_DETAILS_CONFIRMATION', $sent['expected_reply_context']);
        self::assertStringContainsString('mag-reply ng OO o YES', $sent['body']);
        self::assertStringNotContainsString('http', $sent['body']);

        $this->inbound('OO po', self::NOW + 3 * self::HOUR, $open);

        self::assertSame(RiskLevel::NONE, $this->risk(), 'the confirmation cleared what was observed before it');
    }

    #[Test]
    public function with_sending_closed_the_request_waits_in_the_outbox_and_an_oo_reply_proves_nothing(): void
    {
        $this->order();
        $this->inbound('wala po ako sa bahay bukas', self::NOW + self::HOUR);
        $agent = $this->signedIn(StaffRole::AGENT);

        $result = $this->post(self::NOW + 2 * self::HOUR, $agent, '/orders/ord_1/request-confirmation');
        $this->inbound('OO po', self::NOW + 3 * self::HOUR);

        self::assertTrue($result['ok']);
        self::assertStringContainsString('NOT sent', $result['message']);
        self::assertNotSame(RiskLevel::NONE, $this->risk(), 'a YES to a question the customer never received confirms nothing');
    }

    #[Test]
    public function a_failure_after_the_confirmation_still_counts(): void
    {
        $this->order();
        $agent = $this->signedIn(StaffRole::AGENT);
        $this->post(self::NOW + self::HOUR, $agent, '/orders/ord_1/record-confirmation', ['how' => 'call']);
        self::assertSame(RiskLevel::NONE, $this->risk());

        $this->inbound('wala po ako sa bahay bukas', self::NOW + 2 * self::HOUR);

        self::assertNotSame(RiskLevel::NONE, $this->risk(), 'a confirmation clears the past, never the future');
    }

    #[Test]
    public function a_viewer_can_look_but_cannot_press_a_button(): void
    {
        $this->order();
        $viewer = $this->signedIn(StaffRole::VIEWER, 'viewer@example.test');

        self::assertSame(200, $this->app(self::NOW)->router()->dispatch('GET', '/orders/ord_1', [], $viewer)['status']);
        $result = $this->post(self::NOW + self::HOUR, $viewer, '/orders/ord_1/request-confirmation');

        self::assertFalse($result['ok']);
        self::assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE message_id LIKE 'msg_CONFIRM_%'")->fetchColumn());
    }

    #[Test]
    public function a_button_without_the_session_csrf_token_or_from_another_site_is_refused(): void
    {
        $this->order();
        $agent = $this->signedIn(StaffRole::AGENT);
        $router = $this->app(self::NOW + self::HOUR)->router();

        $forged = $router->dispatch('POST', '/orders/ord_1/request-confirmation', ['csrf' => 'forged'], $agent);
        $crossSite = $router->dispatch(
            'POST',
            '/orders/ord_1/request-confirmation',
            ['csrf' => $this->csrf($agent)],
            ['HTTP_ORIGIN' => 'https://evil.example'] + $agent,
        );

        self::assertSame(403, $forged['status']);
        self::assertSame(403, $crossSite['status']);
        self::assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE message_id LIKE 'msg_CONFIRM_%'")->fetchColumn());
    }

    #[Test]
    public function confirmation_requests_are_spaced_and_capped_and_every_press_is_audited(): void
    {
        $this->order();
        $agent = $this->signedIn(StaffRole::AGENT);

        self::assertTrue($this->post(self::NOW + self::HOUR, $agent, '/orders/ord_1/request-confirmation')['ok']);
        self::assertFalse($this->post(self::NOW + 2 * self::HOUR, $agent, '/orders/ord_1/request-confirmation')['ok'], 'too soon after the last one');

        // A session lasts eight hours, so each later press signs in again.
        $gap = 13 * self::HOUR;
        foreach ([1 => true, 2 => true, 3 => false] as $n => $expected) {
            $at = self::NOW + self::HOUR + $n * $gap;
            $result = $this->post($at, $this->signedIn(StaffRole::AGENT, at: $at), '/orders/ord_1/request-confirmation');
            self::assertSame($expected, $result['ok'], $n === 3 ? 'three per order at most' : $result['message']);
        }

        $rows = $this->db->pdo->query("SELECT staff_email, resource_id FROM staff_audit WHERE action = 'REQUEST_CONFIRMATION' ORDER BY at")->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(3, $rows, 'one audit row per text actually queued');
        self::assertSame('agent@example.test', $rows[0]['staff_email']);
        self::assertSame('ord_1', $rows[0]['resource_id']);
    }

    #[Test]
    public function a_staff_reply_is_queued_behind_the_gates_and_may_not_carry_a_link(): void
    {
        $this->order();
        $this->inbound('nasaan na po', self::NOW + self::HOUR);
        $conversationId = (string) $this->db->pdo->query('SELECT conversation_id FROM conversations')->fetchColumn();
        $agent = $this->signedIn(StaffRole::AGENT);

        $link = $this->post(self::NOW + 2 * self::HOUR, $agent, "/conversations/$conversationId/reply", ['text' => 'Track here: www.example.com']);
        $plain = $this->post(self::NOW + 2 * self::HOUR, $agent, "/conversations/$conversationId/reply", ['text' => 'Papunta na po bukas.']);

        self::assertFalse($link['ok']);
        self::assertTrue($plain['ok'], $plain['message']);
        $bodies = $this->db->pdo->query("SELECT body FROM sms_outbox WHERE message_id LIKE 'msg_STAFF_%'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(1, $bodies);
        self::assertSame('VELOTIX: Papunta na po bukas.', $bodies[0]);
    }

    #[Test]
    public function only_a_supervisor_may_edit_a_template_and_a_broken_edit_is_refused(): void
    {
        $id = OrderConfirmationTemplate::default(self::NOW)->templateId;
        $agent = $this->signedIn(StaffRole::AGENT);
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $good = '{{store_name}}: Hi {{customer_name}}, natanggap na po namin ang order {{order_number}} ({{item_summary}}). PHP {{total_payable}} pagdating. Reply lang po kung may mali.';

        self::assertFalse($this->post(self::NOW + self::HOUR, $agent, "/templates/$id", ['body' => $good, 'enabled' => '1'])['ok']);
        self::assertFalse($this->post(self::NOW + self::HOUR, $supervisor, "/templates/$id", ['body' => $good . ' See www.example.com', 'enabled' => '1'])['ok'], 'no links');
        self::assertFalse($this->post(self::NOW + self::HOUR, $supervisor, "/templates/$id", ['body' => 'Hi {{nickname}}', 'enabled' => '1'])['ok'], 'unknown variable');

        $saved = $this->post(self::NOW + self::HOUR, $supervisor, "/templates/$id", ['body' => $good, 'enabled' => '1']);

        self::assertTrue($saved['ok'], $saved['message']);
        $template = $this->app(self::NOW)->templates->find($id);
        self::assertSame($good, $template->body);
        self::assertSame(2, $template->version, 'an edit is a new version');
        self::assertSame('lead@example.test', $template->updatedBy);
    }

    #[Test]
    public function linking_a_source_to_a_store_puts_the_store_name_in_the_next_text(): void
    {
        $this->app(self::NOW)->stores->setOrderSource('ord_1', 'page:Home Haven PH');
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');

        self::assertTrue($this->post(self::NOW, $supervisor, '/stores', ['name' => 'Home Haven'])['ok']);
        self::assertFalse($this->post(self::NOW, $supervisor, '/stores', ['name' => 'shop.ph'])['ok'], 'a dotted name would put a web address in every text');
        $storeId = $this->app(self::NOW)->stores->all()[0]->storeId;
        self::assertTrue($this->post(self::NOW, $supervisor, '/stores/link', ['key' => 'page:Home Haven PH', 'store_id' => $storeId])['ok']);

        $this->order();

        $body = (string) $this->db->pdo->query("SELECT body FROM sms_outbox WHERE order_id = 'ord_1' ORDER BY created_at LIMIT 1")->fetchColumn();
        self::assertStringStartsWith('Home Haven: ', $body);
    }

    #[Test]
    public function a_store_set_to_hide_product_names_has_texts_that_say_how_many_items_instead(): void
    {
        $this->app(self::NOW)->stores->setOrderSource('ord_1', 'page:Private Care PH');
        $this->app(self::NOW)->stores->setOrderSource('ord_2', 'page:Home Haven PH');
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $this->post(self::NOW, $supervisor, '/stores', ['name' => 'Private Care']);
        $this->post(self::NOW, $supervisor, '/stores', ['name' => 'Home Haven']);
        $ids = [];
        foreach ($this->app(self::NOW)->stores->all() as $s) {
            $ids[$s->name] = $s->storeId;
            self::assertFalse($s->hideItems, 'a new store names the product: it is off by default');
        }
        $this->post(self::NOW, $supervisor, '/stores/link', ['key' => 'page:Private Care PH', 'store_id' => $ids['Private Care']]);
        $this->post(self::NOW, $supervisor, '/stores/link', ['key' => 'page:Home Haven PH', 'store_id' => $ids['Home Haven']]);

        $viewer = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        self::assertFalse($this->post(self::NOW, $viewer, '/stores/' . $ids['Private Care'] . '/private', ['hide' => '1'])['ok'], 'an agent cannot change it');
        $result = $this->post(self::NOW, $supervisor, '/stores/' . $ids['Private Care'] . '/private', ['hide' => '1']);
        self::assertTrue($result['ok'], $result['message']);
        // A rename keeps the switch.
        $this->post(self::NOW, $supervisor, '/stores', ['store_id' => $ids['Private Care'], 'name' => 'Private Care Co']);
        self::assertTrue($this->app(self::NOW)->stores->find($ids['Private Care'])->hideItems);

        $this->order('ord_1');
        $this->order('ord_2');

        $body = fn (string $id): string => (string) $this->db->pdo->query("SELECT body FROM sms_outbox WHERE order_id = '$id' ORDER BY created_at LIMIT 1")->fetchColumn();
        self::assertStringStartsWith('Private Care Co: ', $body('ord_1'));
        self::assertStringContainsString('(1 item)', $body('ord_1'));
        self::assertStringNotContainsString('Earbuds', $body('ord_1'));
        self::assertStringContainsString('(Earbuds)', $body('ord_2'), 'other stores still name the product');

        // The confirmation request follows the same switch.
        $agent = $this->signedIn(StaffRole::AGENT, 'agent2@example.test');
        self::assertTrue($this->post(self::NOW + self::HOUR, $agent, '/orders/ord_1/request-confirmation')['ok']);
        $ask = (string) $this->db->pdo->query("SELECT body FROM sms_outbox WHERE message_id LIKE 'msg_CONFIRM_ord_1_%'")->fetchColumn();
        self::assertStringContainsString(': 1 item, ', $ask);
        self::assertStringNotContainsString('Earbuds', $ask);

        // Staff still see the product; the change is in the activity log.
        $screen = $this->app(self::NOW)->router()->dispatch('GET', '/orders/ord_1', [], $supervisor);
        self::assertStringContainsString('Earbuds', $screen['body']);
        $logged = (string) $this->db->pdo->query("SELECT detail FROM staff_audit WHERE action = 'STORE_PRIVATE_TEXTS'")->fetchColumn();
        self::assertSame('Private Care: product names hidden in texts', $logged);

        // Off again: the product is named.
        self::assertTrue($this->post(self::NOW, $supervisor, '/stores/' . $ids['Private Care'] . '/private', ['hide' => '0'])['ok']);
        self::assertFalse($this->app(self::NOW)->stores->hidesItemsForOrder('ord_1'));
    }

    #[Test]
    public function the_private_summary_counts_pieces_and_never_names_the_product(): void
    {
        $order = fn (array $items): Order => new Order('o', 'c', LifecycleState::ORDER_CREATED, RiskLevel::NONE, '1.00', 'PHP', 'x', 'b', 'c', 'p', 0, $items);
        self::assertSame('1 item', $order([['sku' => 'a', 'name' => 'Spray', 'qty' => 1, 'unitPrice' => '1']])->privateItemSummary());
        self::assertSame('3 items', $order([
            ['sku' => 'a', 'name' => 'Spray', 'qty' => 2, 'unitPrice' => '1'],
            ['sku' => 'b', 'name' => 'Cream', 'qty' => 1, 'unitPrice' => '1'],
        ])->privateItemSummary());
    }

    #[Test]
    public function a_text_and_an_automation_made_on_the_screens_send_when_an_order_comes_in(): void
    {
        $lead = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        $text = ['name' => 'Thank you note', 'enabled' => '1', 'do' => 'save', 'english' => ''];

        self::assertFalse($this->post(self::NOW, $agent, '/templates/new', $text + ['tagalog' => '{{store_name}}: Salamat po!'])['ok'], 'an agent cannot add texts');
        self::assertFalse($this->post(self::NOW, $lead, '/templates/new', ['tagalog' => '', 'english' => ''] + $text)['ok'], 'one wording at least');
        self::assertFalse($this->post(self::NOW, $lead, '/templates/new', $text + ['tagalog' => 'Salamat po, {{customer_name}}!'])['ok'], 'the store name must lead');
        self::assertFalse($this->post(self::NOW, $lead, '/templates/new', $text + ['tagalog' => '{{store_name}}: {{promo_code}}'])['ok'], 'only listed variables');
        self::assertFalse($this->post(self::NOW, $lead, '/templates/new', $text + ['tagalog' => '{{store_name}}: see shop.example.ph'])['ok'], 'no links');
        self::assertFalse($this->post(self::NOW, $lead, '/templates/new', ['english' => '{{store_name}}: see shop.example.ph'] + $text + ['tagalog' => '{{store_name}}: Salamat po!'])['ok'], 'no links in the English wording either');
        $made = $this->post(self::NOW, $lead, '/templates/new', ['english' => '{{store_name}}: Thank you, {{customer_name}}, for order {{order_number}}!']
            + $text + ['tagalog' => '{{store_name}}: Salamat po, {{customer_name}}, sa order {{order_number}}!']);
        self::assertTrue($made['ok'], $made['message']);
        $wordings = array_values(array_filter($this->app(self::NOW)->templates->all(), static fn ($t): bool => $t->name === 'Thank you note'));
        self::assertCount(2, $wordings, 'one text, two wordings');
        $custom = array_values(array_filter($wordings, static fn ($t): bool => $t->language === 'fil-PH'))[0];
        self::assertSame(\Rts\Domain\Template\TemplateCategory::CUSTOM, $custom->category);
        self::assertTrue($custom->enabled);
        $group = \Rts\Domain\Template\TextLanguage::groupOf($custom->templateId);

        $auto = ['name' => 'Thank on new order', 'trigger' => 'ORDER_CREATED', 'template_id' => $custom->templateId, 'enabled' => '1'];
        self::assertFalse($this->post(self::NOW, $agent, '/automations/new', $auto)['ok']);
        self::assertFalse($this->post(self::NOW, $lead, '/automations/new', ['trigger' => 'IN_TRANSIT'] + $auto)['ok'], 'only statuses Pancake reaches');
        self::assertFalse($this->post(self::NOW, $lead, '/automations/new', ['template_id' => StatusUpdateTemplates::CONFIRMATION_REQUEST] + $auto)['ok'], 'a question is sent only by a person');
        $made = $this->post(self::NOW, $lead, '/automations/new', $auto);
        self::assertTrue($made['ok'], $made['message']);
        self::assertMatchesRegularExpression('~^/automations/auto_c_[0-9a-f]{8}\?~', $made['location'], 'opens the new automation to add rules');

        $this->order(); // Metro Manila: Tagalog
        $this->app(self::NOW)->customers->save(new \Rts\Domain\Order\Customer('cus_2', 'Ana Cruz', '+639000000202'));
        $this->order('ord_2', province: 'Cebu', customerId: 'cus_2'); // the Visayas: English

        $sent = $this->db->pdo->prepare('SELECT body FROM sms_outbox WHERE message_id = ?');
        $sent->execute(['msg_' . $group . '_ord_1']);
        self::assertSame('VELOTIX: Salamat po, Maria Santos, sa order ord_1!', $sent->fetchColumn());
        $sent->execute(['msg_' . $group . '_ord_2']);
        self::assertSame('VELOTIX: Thank you, Ana Cruz, for order ord_2!', $sent->fetchColumn());
        self::assertSame(2, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE order_id = 'ord_1'")->fetchColumn(), 'the first text and the new one');

        // Removing: a text an automation sends stays until that automation goes.
        $automationId = substr(explode('?', $made['location'])[0], strlen('/automations/'));
        $refused = $this->post(self::NOW, $lead, '/templates/' . $custom->templateId . '/delete', ['confirm' => 'yes']);
        self::assertFalse($refused['ok'], 'used by an automation');
        self::assertStringContainsString('Thank on new order', $refused['message']);
        self::assertFalse($this->post(self::NOW, $agent, '/automations/' . $automationId . '/delete', ['confirm' => 'yes'])['ok'], 'an agent cannot remove');
        self::assertTrue($this->post(self::NOW, $lead, '/automations/' . $automationId . '/delete', ['confirm' => 'yes'])['ok']);
        self::assertTrue($this->post(self::NOW, $lead, '/templates/' . $custom->templateId . '/delete', ['confirm' => 'yes'])['ok']);
        self::assertSame([], array_values(array_filter($this->app(self::NOW)->templates->all(), static fn ($t): bool => $t->name === 'Thank you note')), 'both wordings removed');

        $actions = $this->db->pdo->query("SELECT action FROM staff_audit WHERE action IN ('ADD_TEMPLATE','ADD_AUTOMATION','DELETE_TEMPLATE','DELETE_AUTOMATION') ORDER BY audit_id")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['ADD_TEMPLATE', 'ADD_AUTOMATION', 'DELETE_AUTOMATION', 'DELETE_TEMPLATE'], $actions);

        // Both are in the recycle bin; restoring the automation brings its text back too.
        $bin = $this->app(self::NOW)->recycleBin;
        self::assertCount(1, $bin->all('AUTOMATION'));
        self::assertCount(1, $bin->all('TEXT'));
        $back = $this->post(self::NOW, $lead, '/recycle-bin/' . $bin->all('AUTOMATION')[0]['binId'] . '/restore', ['back' => '/automations']);
        self::assertTrue($back['ok'], $back['message']);
        self::assertStringContainsString('with its text "Thank you note"', $back['message']);
        self::assertStringStartsWith('/automations?', $back['location']);
        self::assertCount(2, array_filter($this->app(self::NOW)->templates->all(), static fn ($t): bool => $t->name === 'Thank you note'), 'both wordings, as they were');
        self::assertNotNull($this->app(self::NOW)->automations->find($automationId));
        self::assertSame([], $this->app(self::NOW)->recycleBin->all());
    }

    #[Test]
    public function a_built_in_text_and_automation_can_be_removed_and_install_keeps_them_removed_until_brought_back(): void
    {
        $lead = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $packedAuto = \Rts\Domain\Automation\DefaultAutomations::STATUS_ON_PACKED;
        foreach (\Rts\Domain\Automation\DefaultAutomations::statusUpdates(self::NOW) as $a) {
            $this->app(self::NOW)->automations->save($a);
        }

        // Switched on, its automation keeps the text in place.
        self::assertTrue($this->post(self::NOW, $lead, '/automations/' . $packedAuto, ['enabled' => '1', 'back' => '/automations'])['ok']);
        $refused = $this->post(self::NOW, $lead, '/templates/' . StatusUpdateTemplates::PACKED . '/delete', ['confirm' => 'yes']);
        self::assertFalse($refused['ok'], 'a switched-on automation still sends it');
        self::assertStringContainsString('Switch it off', $refused['message']);
        self::assertTrue($this->post(self::NOW, $lead, '/automations/' . $packedAuto, ['enabled' => '0', 'back' => '/automations'])['ok']);

        // Switched off (owner, 2026-12-15: "the turned off sms templates can't be
        // deleted"): the text goes to the recycle bin, and the automation with it.
        $moved = $this->post(self::NOW, $lead, '/templates/' . StatusUpdateTemplates::PACKED . '/delete', ['confirm' => 'yes']);
        self::assertTrue($moved['ok'], $moved['message']);
        self::assertStringContainsString('recycle bin, with the switched-off automation', $moved['message']);

        $app = $this->app(self::NOW);
        (new \Rts\Application\TestOrders($app))->installDefaults(self::NOW + 1);
        self::assertNull($app->templates->find(StatusUpdateTemplates::PACKED), 'install does not bring it back');
        self::assertNull($app->templates->find('tpl_order_packed_en_ph'), 'nor its English wording');
        self::assertNull($app->automations->find($packedAuto));
        $bin = $app->recycleBin->all(\Rts\Infrastructure\Persistence\RecycleBin::TEXT);
        self::assertCount(1, $bin);
        self::assertSame(1, $bin[0]['automations']);
        self::assertSame(0, count($app->staffActions->deletedForGood('TEXT')), 'in the bin, not deleted for good');
        $page = $this->app(self::NOW)->router()->dispatch('GET', '/templates', [], $lead)['body'];
        self::assertStringContainsString('Recycle bin · 1', $page);
        self::assertStringContainsString('with 1 switched-off automation that sent it', $page);

        // Restore puts back what was removed, edits and all, and install leaves it.
        self::assertFalse($this->post(self::NOW, $this->signedIn(StaffRole::AGENT, 'agent@example.test'), '/recycle-bin/' . $bin[0]['binId'] . '/restore')['ok'], 'a supervisor decides');
        self::assertTrue($this->post(self::NOW, $lead, '/recycle-bin/' . $bin[0]['binId'] . '/restore')['ok']);
        $app = $this->app(self::NOW);
        self::assertNotNull($app->templates->find(StatusUpdateTemplates::PACKED));
        self::assertNotNull($app->templates->find('tpl_order_packed_en_ph'));
        self::assertFalse($app->automations->find($packedAuto)->enabled, 'as it was: off');
        self::assertSame([], $app->recycleBin->all());

        // An automation alone; deleted for good, it can still come back as first shipped.
        self::assertTrue($this->post(self::NOW, $lead, '/automations/' . $packedAuto . '/delete', ['confirm' => 'yes'])['ok']);
        $binId = $this->app(self::NOW)->recycleBin->all('AUTOMATION')[0]['binId'];
        self::assertFalse($this->post(self::NOW, $lead, '/recycle-bin/' . $binId . '/delete')['ok'], 'tick the box first');
        self::assertTrue($this->post(self::NOW, $lead, '/recycle-bin/' . $binId . '/delete', ['confirm' => 'yes'])['ok']);
        (new \Rts\Application\TestOrders($this->app(self::NOW)))->installDefaults(self::NOW + 2);
        self::assertNull($this->app(self::NOW)->automations->find($packedAuto), 'deleted for good stays deleted');
        self::assertStringContainsString('Bring back as first shipped', $this->app(self::NOW)->router()->dispatch('GET', '/automations', [], $lead)['body']);
        self::assertTrue($this->post(self::NOW, $lead, '/automations/restore')['ok']);
        self::assertNotNull($this->app(self::NOW)->automations->find($packedAuto));

        // One wording can go on its own; everyone then gets the other.
        self::assertTrue($this->post(self::NOW, $lead, '/templates/tpl_courier_received_en_ph/delete-wording', ['confirm' => 'yes'])['ok']);
        self::assertFalse($this->post(self::NOW, $lead, '/templates/' . StatusUpdateTemplates::COURIER_RECEIVED . '/delete-wording', ['confirm' => 'yes'])['ok'], 'not the last one');
        self::assertTrue($this->post(self::NOW, $lead, '/templates/' . StatusUpdateTemplates::COURIER_RECEIVED . '/wording', [
            'language' => 'en-PH', 'do' => 'save',
            'body' => '{{store_name}}: Hello {{customer_name}}, order {{order_number}} is with J&T, tracking {{tracking_number}}. Please prepare {{total_payable}}.',
        ])['ok'], 'and can be written again');
        self::assertTrue($this->app(self::NOW)->templates->find('tpl_courier_received_en_ph')->enabled, 'on, as the text is');
    }

    #[Test]
    public function each_area_and_each_customer_can_be_switched_to_the_other_wording(): void
    {
        $lead = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        $this->app(self::NOW)->customers->save(new \Rts\Domain\Order\Customer('cus_2', 'Ana Cruz', '+639000000202'));
        $this->app(self::NOW)->customers->save(new \Rts\Domain\Order\Customer('cus_3', 'Ben Reyes', '+639000000203'));

        self::assertFalse($this->post(self::NOW, $agent, '/templates/areas', ['area' => 'Visayas', 'language' => 'fil-PH'])['ok'], 'a supervisor decides');
        self::assertTrue($this->post(self::NOW, $lead, '/templates/areas', ['area' => 'Visayas', 'language' => 'fil-PH'])['ok']);
        // An agent sets one Luzon customer to English.
        self::assertTrue($this->post(self::NOW, $agent, '/customers/cus_3/language', ['language' => 'en-PH'])['ok']);

        $this->order('ord_1', province: 'Cebu', customerId: 'cus_2');     // the Visayas, now Tagalog
        $this->order('ord_2', province: 'Masbate', customerId: 'cus_1');  // the owner's exception: English
        $this->order('ord_3', province: 'Cavite', customerId: 'cus_3');   // Luzon, but this customer: English

        $body = fn (string $o): string => (string) $this->db->pdo->query("SELECT body FROM sms_outbox WHERE message_id = 'msg_ORDER_CONFIRMATION_{$o}'")->fetchColumn();
        self::assertStringContainsString('natanggap na po namin', $body('ord_1'));
        self::assertStringContainsString('we have received your order', $body('ord_2'));
        self::assertStringContainsString('we have received your order', $body('ord_3'));
        self::assertSame(['AREA_TEXT_LANGUAGE', 'CUSTOMER_TEXT_LANGUAGE'], $this->db->pdo->query("SELECT action FROM staff_audit WHERE action LIKE '%TEXT_LANGUAGE' ORDER BY audit_id")->fetchAll(\PDO::FETCH_COLUMN));

        // Back to the area for that customer.
        self::assertTrue($this->post(self::NOW, $agent, '/customers/cus_3/language', ['language' => ''])['ok']);
        self::assertNull($this->app(self::NOW)->customers->find('cus_3')->textLanguage);
    }

    #[Test]
    public function texts_cancelled_by_the_old_button_are_queued_again_internally_only_where_they_still_fit(): void
    {
        $this->order();                                   // stays New: gets the first text again
        $this->app(self::NOW)->customers->save(new \Rts\Domain\Order\Customer('cus_2', 'Ana Cruz', '+639000000202'));
        $this->order('ord_2', customerId: 'cus_2');       // moves on: nothing again
        $app = $this->app(self::NOW);
        // What the removed "Cancel all queued texts" button left behind.
        self::assertSame(2, $app->messages->cancelAllQueued('cancelled by owner@example.test: clearing queued texts'));
        $o2 = $app->orders->find('ord_2');
        $app->orders->save(new Order($o2->orderId, $o2->customerId, LifecycleState::DELIVERED, $o2->riskLevel, $o2->codAmount, $o2->currency,
            $o2->addressLine, $o2->barangay, $o2->cityMunicipality, $o2->province, $o2->createdAtMillis, $o2->items));

        self::assertSame(['reworded' => 0, 'stopped' => 0, 'requeued' => 1], self::core($app->queuedTexts->refresh(self::NOW)));
        $row = $this->db->pdo->query("SELECT status, body FROM sms_outbox WHERE message_id = 'msg_ORDER_CONFIRMATION_ord_1_resent'")->fetch();
        self::assertSame('QUEUED', $row['status'], 'sending is closed in this test, so it waits');
        self::assertStringContainsString('natanggap na po namin', $row['body'], 'today\'s wording, in the customer\'s language');
        self::assertSame(['reworded' => 0, 'stopped' => 0, 'requeued' => 0], self::core($this->app(self::NOW)->queuedTexts->refresh(self::NOW)), 'once only');
        self::assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE order_id = 'ord_2' AND status <> 'CANCELLED'")->fetchColumn());
    }

    #[Test]
    public function queued_texts_take_the_current_wording_by_themselves_and_the_buttons_are_gone(): void
    {
        $lead = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $admin = $this->signedIn(StaffRole::ADMIN, 'owner@example.test');
        $this->order();                                   // Luzon: queued in Tagalog
        $this->order('ord_2');                            // will move on
        $this->order('ord_3');
        $app = $this->app(self::NOW);
        self::assertSame(['reworded' => 0, 'stopped' => 0, 'requeued' => 0], self::core($app->queuedTexts->refresh(self::NOW)), 'nothing changed: left alone');

        // Luzon switched to English: the waiting text follows.
        self::assertTrue($this->post(self::NOW, $lead, '/templates/areas', ['area' => 'Luzon', 'language' => 'en-PH'])['ok']);
        $o2 = $app->orders->find('ord_2');
        // Shipped before the phone took its first text ("we received your
        // order" stops being the news once it ships; packed still fits).
        $app->orders->save(new Order($o2->orderId, $o2->customerId, LifecycleState::COURIER_HANDOVER, $o2->riskLevel, $o2->codAmount, $o2->currency,
            $o2->addressLine, $o2->barangay, $o2->cityMunicipality, $o2->province, $o2->createdAtMillis, $o2->items));
        $r = $this->app(self::NOW)->queuedTexts->refresh(self::NOW);
        self::assertSame(['reworded' => 2, 'stopped' => 1, 'requeued' => 0], self::core($r));
        $status = fn (string $id): string => (string) $this->db->pdo->query("SELECT status || ' ' || detail FROM sms_outbox WHERE message_id = '{$id}'")->fetchColumn();
        self::assertStringStartsWith('CANCELLED replaced by the current wording', $status('msg_ORDER_CONFIRMATION_ord_1'));
        self::assertStringStartsWith('CANCELLED the order has moved on', $status('msg_ORDER_CONFIRMATION_ord_2'));
        self::assertStringStartsWith('QUEUED', $status('msg_ORDER_CONFIRMATION_ord_1_resent'));
        self::assertStringContainsString('we have received your order',
            (string) $this->db->pdo->query("SELECT body FROM sms_outbox WHERE message_id = 'msg_ORDER_CONFIRMATION_ord_1_resent'")->fetchColumn());

        // Back to Tagalog: a second new id, never a reused one.
        self::assertTrue($this->post(self::NOW, $lead, '/templates/areas', ['area' => 'Luzon', 'language' => 'fil-PH'])['ok']);
        self::assertSame(2, $this->app(self::NOW)->queuedTexts->refresh(self::NOW)['reworded']);
        self::assertStringStartsWith('QUEUED', $status('msg_ORDER_CONFIRMATION_ord_1_resent2'));

        // Switched off: the waiting texts are stopped.
        self::assertTrue($this->post(self::NOW, $lead, '/templates/' . OrderConfirmationTemplate::TEMPLATE_ID, ['enabled' => '0'])['ok']);
        self::assertSame(2, $this->app(self::NOW)->queuedTexts->refresh(self::NOW)['stopped']);
        self::assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE status = 'QUEUED'")->fetchColumn());

        // The two buttons are no longer on the page.
        $page = $this->app(self::NOW)->router()->dispatch('GET', '/messages', [], $admin);
        self::assertStringNotContainsString('cancel-queued', $page['body']);
        self::assertStringNotContainsString('resend-cancelled', $page['body']);
    }

    #[Test]
    public function held_texts_go_to_the_phone_once_the_gates_allow_and_older_ones_on_the_button(): void
    {
        $agent = $this->signedIn(StaffRole::AGENT);
        $lead = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $day = 24 * self::HOUR;
        $this->order();                                                  // held: sending is off
        $this->app(self::NOW)->customers->save(new Customer('cus_2', 'Ana Cruz', '+639000000202'));
        $this->order('ord_2', createdAt: self::NOW - 2 * $day, customerId: 'cus_2');   // held two days
        $this->app(self::NOW)->messages->recordOutbound(
            new \Rts\Domain\Messaging\OutboundMessage('msg_STAFF_old', '+639000000202', 'Salamat po.', self::NOW - 2 * $day, self::NOW - $day),
            'ord_2', 'cus_2', \Rts\Domain\Messaging\MessageStatus::QUEUED,
        );
        $status = fn (string $id): string => (string) $this->db->pdo->query("SELECT status || ' ' || detail FROM sms_outbox WHERE message_id = '{$id}'")->fetchColumn();

        // Sending off: nothing moves, and each text says why.
        $closed = $this->app(self::NOW)->queuedTexts->refresh(self::NOW);
        self::assertSame(0, $closed['handed']);
        self::assertSame(3, $closed['held'][\Rts\Application\QueuedTexts::SENDING_OFF]);
        $thread = $this->app(self::NOW)->router()->dispatch('GET', '/messages', [], $agent + ['QUERY_STRING' => 'c=cus_1']);
        self::assertStringContainsString('Held: sending is off', $thread['body']);

        // Test mode with no test phone: customers' texts stay held.
        $test = Gates::fromEnvironment(['SMS_ALLOW_SEND' => 'true']);
        self::assertSame(3, $this->app(self::NOW, $test)->queuedTexts->refresh(self::NOW)['held'][\Rts\Application\QueuedTexts::TEST_MODE]);

        // Live: the fresh one goes by itself; the two-day-old ones wait for staff.
        $live = Gates::fromEnvironment(['SMS_ALLOW_SEND' => 'true', 'SMS_RECIPIENT_SCOPE' => 'ALL_CUSTOMERS']);
        $r = $this->app(self::NOW, $live)->queuedTexts->refresh(self::NOW);
        self::assertSame(1, $r['handed']);
        self::assertSame(2, $r['held'][\Rts\Application\QueuedTexts::OLD]);
        self::assertStringStartsWith('SENT', $status('msg_ORDER_CONFIRMATION_ord_1'));
        self::assertStringStartsWith('QUEUED', $status('msg_ORDER_CONFIRMATION_ord_2'));

        // The Outbox lists each waiting text with a tick box and the two batch buttons.
        $page = $this->app(self::NOW, $live)->router()->dispatch('GET', '/messages', [], $lead + ['QUERY_STRING' => 'show=queued']);
        self::assertStringNotContainsString('Why these are waiting', $page['body']);
        self::assertStringContainsString('class="tick-all" data-tick-all', $page['body'], 'a select-all box left of Customer');
        self::assertStringNotContainsString('Tick all on this page', $page['body']);
        // The script's address changes with its content, so a week-old cached copy is not used.
        self::assertMatchesRegularExpression('~<script src="/assets/suggest\.js\?v=[0-9a-f]{10}" defer>~', $page['body']);
        self::assertStringContainsString('name="ids[]" value="msg_ORDER_CONFIRMATION_ord_2"', $page['body']);
        self::assertStringContainsString('value="send"', $page['body']);
        self::assertStringContainsString('Held over a day', $page['body']);
        $agentPage = $this->app(self::NOW, $live)->router()->dispatch('GET', '/messages', [], $agent + ['QUERY_STRING' => 'show=queued']);
        self::assertStringNotContainsString('value="send"', $agentPage['body'], 'an agent may stop texts, not send them');
        self::assertStringContainsString('value="stop"', $agentPage['body']);
        self::assertFalse($this->post(self::NOW, $agent, '/messages/outbox', ['do' => 'send', 'ids' => ['msg_STAFF_old']], $live)['ok']);
        self::assertFalse($this->post(self::NOW, $lead, '/messages/outbox', ['do' => 'send', 'ids' => []], $live)['ok'], 'nothing ticked');

        // Send now on the two old ones: the automatic text in today's wording, the old reply expired.
        $pressed = $this->post(self::NOW, $lead, '/messages/outbox', ['do' => 'send', 'ids' => ['msg_ORDER_CONFIRMATION_ord_2', 'msg_STAFF_old']], $live);
        self::assertTrue($pressed['ok']);
        self::assertStringContainsString('1 text given to the phone.', $pressed['message']);
        self::assertStringContainsString('1 old reply or question marked expired', $pressed['message']);
        self::assertStringStartsWith('CANCELLED held over a day', $status('msg_ORDER_CONFIRMATION_ord_2'));
        self::assertStringStartsWith('SENT', $status('msg_ORDER_CONFIRMATION_ord_2_resent'));
        self::assertStringStartsWith('EXPIRED not given to a phone within a day', $status('msg_STAFF_old'));
        self::assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE status = 'QUEUED'")->fetchColumn());
        self::assertSame(1, (int) $this->db->pdo->query("SELECT COUNT(*) FROM staff_audit WHERE action = 'OUTBOX_SEND_NOW'")->fetchColumn());

        // Don't send: an agent stops a waiting text; it is not brought back.
        $this->app(self::NOW)->customers->save(new Customer('cus_3', 'Ben Cruz', '+639000000303'));
        $this->order('ord_3', customerId: 'cus_3');      // sending off: waits
        self::assertStringStartsWith('QUEUED', $status('msg_ORDER_CONFIRMATION_ord_3'));
        $stopped = $this->post(self::NOW, $agent, '/messages/outbox', ['do' => 'stop', 'every' => '1'], $live);
        self::assertTrue($stopped['ok']);
        self::assertStringContainsString('1 text will not be sent.', $stopped['message']);
        self::assertStringStartsWith('CANCELLED not sent: stopped by agent@example.test', $status('msg_ORDER_CONFIRMATION_ord_3'));
        $this->app(self::NOW, $live)->queuedTexts->refresh(self::NOW);
        self::assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE order_id = 'ord_3' AND status <> 'CANCELLED'")->fetchColumn(), 'stopped stays stopped');
    }

    #[Test]
    public function the_messages_list_is_paged_newest_first_and_searchable(): void
    {
        $app = $this->app(self::NOW);
        for ($i = 1; $i <= 55; $i++) {
            $app->customers->save(new \Rts\Domain\Order\Customer(sprintf('cus_%02d', $i), sprintf('Buyer %02d', $i), sprintf('+6390000%05d', $i)));
            $this->order(sprintf('ord_%02d', $i), createdAt: self::NOW + $i * 1000, customerId: sprintf('cus_%02d', $i));
        }
        $inbox = $this->app(self::NOW)->inbox;

        $first = $inbox->list('all', '', 1);
        self::assertSame(55, $first['total']);
        self::assertSame(2, $first['pages']);
        self::assertCount(50, $first['rows']);
        self::assertSame('Buyer 55', $first['rows'][0]['customer']->name, 'newest first');
        self::assertSame('ord_55', $first['rows'][0]['order']['number']);
        self::assertCount(5, $inbox->list('all', '', 2)['rows']);
        self::assertSame(2, $inbox->list('all', '', 99)['page'], 'a page past the end shows the last');
        self::assertSame(55, $first['counts']['queued'], 'sending is closed, so every first text waits');

        self::assertSame(['Buyer 07'], array_map(static fn (array $r): string => $r['customer']->name, $inbox->list('all', 'buyer 07', 1)['rows']));
        self::assertSame(1, $inbox->list('all', 'ord_12', 1)['total'], 'by order number');
        self::assertSame(1, $inbox->list('all', '00031', 1)['total'], 'by the last digits of the phone');
        self::assertSame(0, $inbox->list('all', '%', 1)['total'], 'a wildcard is searched for literally');

        // Delivered: our latest text reached their phone.
        self::assertSame(0, $first['counts']['delivered']);
        $this->app(self::NOW)->messages->updateStatus('msg_ORDER_CONFIRMATION_ord_07', \Rts\Domain\Messaging\MessageStatus::DELIVERED);
        $delivered = $this->app(self::NOW)->inbox->list('delivered', '', 1);
        self::assertSame(1, $delivered['counts']['delivered']);
        self::assertSame(['Buyer 07'], array_map(static fn (array $r): string => $r['customer']->name, $delivered['rows']));
        self::assertStringContainsString('>Delivered<span class="n">1</span>',
            $this->app(self::NOW)->router()->dispatch('GET', '/messages', [], $this->signedIn(StaffRole::VIEWER, 'look@example.test'))['body']);
    }

    #[Test]
    public function an_automation_on_a_text_that_is_off_sends_nothing(): void
    {
        $lead = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $this->post(self::NOW, $lead, '/automations/new', ['name' => 'Packed again', 'trigger' => 'ORDER_CREATED', 'template_id' => StatusUpdateTemplates::PACKED, 'enabled' => '1']);
        $this->order();

        self::assertSame(1, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE order_id = 'ord_1'")->fetchColumn(), 'the packed text is off, so only the first text');

        // Switched on from the list: the next order gets it, under the built-in message id.
        self::assertTrue($this->post(self::NOW, $lead, '/templates/' . StatusUpdateTemplates::PACKED, ['enabled' => '1'])['ok']);
        $this->order('ord_2');
        self::assertSame(1, (int) $this->db->pdo->query("SELECT COUNT(*) FROM sms_outbox WHERE message_id = 'msg_ORDER_PACKED_ord_2'")->fetchColumn());
    }

    #[Test]
    public function the_confirmation_button_says_so_when_its_text_is_off(): void
    {
        $this->order();
        $lead = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $this->post(self::NOW, $lead, '/templates/' . StatusUpdateTemplates::CONFIRMATION_REQUEST, ['enabled' => '0']);

        $result = $this->post(self::NOW, $lead, '/orders/ord_1/request-confirmation');

        self::assertFalse($result['ok']);
        self::assertStringContainsString('is off', $result['message']);
    }

    #[Test]
    public function install_switches_the_confirmation_request_back_on_unless_a_person_switched_it_off(): void
    {
        $app = $this->app(self::NOW);
        $t = $app->templates->find(StatusUpdateTemplates::CONFIRMATION_REQUEST);
        $app->templates->save($t->withEnabled(false, 'system', self::NOW)); // as the last release left it
        (new \Rts\Application\TestOrders($app))->installDefaults(self::NOW + 1);
        self::assertTrue($app->templates->find(StatusUpdateTemplates::CONFIRMATION_REQUEST)->enabled);

        $this->order();
        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        self::assertStringContainsString('Ask customer to confirm by text', $this->get($agent, '/orders/ord_1')['body']);

        $app->templates->save($app->templates->find(StatusUpdateTemplates::CONFIRMATION_REQUEST)->withEnabled(false, 'lead@example.test', self::NOW + 2));
        $app->templates->save($app->templates->find('tpl_order_review_en_ph')->withEnabled(false, 'lead@example.test', self::NOW + 2));
        (new \Rts\Application\TestOrders($app))->installDefaults(self::NOW + 3);
        self::assertFalse($app->templates->find(StatusUpdateTemplates::CONFIRMATION_REQUEST)->enabled, 'a person switched it off: left off');
        $page = $this->get($agent, '/orders/ord_1')['body'];
        self::assertStringNotContainsString('Ask customer to confirm by text', $page, 'no button that can only fail');
        self::assertStringContainsString('The confirmation text is switched off', $page);
    }

    #[Test]
    public function install_leaves_only_the_first_text_and_the_shipped_text_on_unless_staff_chose_otherwise(): void
    {
        $app = $this->app(self::NOW);
        // As the previous release left them: every text on, as installed.
        foreach ([StatusUpdateTemplates::PACKED, StatusUpdateTemplates::CANCELLED, StatusUpdateTemplates::CONFIRMATION_REQUEST] as $id) {
            $t = $app->templates->find($id);
            $app->templates->save($t->withEnabled(true, 'system', self::NOW));
        }
        // ...except one a supervisor switched on themselves.
        $t = $app->templates->find(StatusUpdateTemplates::DELIVERED);
        $app->templates->save($t->withEnabled(true, 'lead@example.test', self::NOW));

        (new \Rts\Application\TestOrders($app))->installDefaults(self::NOW + 1);

        $on = array_map(static fn ($t): string => $t->templateId, array_values(array_filter($app->templates->all(), static fn ($t): bool => $t->enabled)));
        sort($on);
        $expected = [OrderConfirmationTemplate::TEMPLATE_ID, OrderConfirmationTemplate::TAGALOG_ID, StatusUpdateTemplates::COURIER_RECEIVED,
            'tpl_courier_received_en_ph', StatusUpdateTemplates::DELIVERED,
            StatusUpdateTemplates::CONFIRMATION_REQUEST, 'tpl_order_review_en_ph',
            StatusUpdateTemplates::ADDRESS_CHECK, 'tpl_address_check_en_ph'];
        sort($expected);
        self::assertSame($expected, $on, 'the two texts, the two staff-sent questions, plus the one a person switched on');
        $autoOn = array_map(static fn ($a): string => $a->automationId, array_values(array_filter($app->automations->all(), static fn ($a): bool => $a->enabled)));
        sort($autoOn);
        self::assertSame([\Rts\Domain\Automation\DefaultAutomations::AWARENESS_ON_ORDER_CREATED, \Rts\Domain\Automation\DefaultAutomations::STATUS_ON_COURIER_HANDOVER], $autoOn);
    }

    #[Test]
    public function orders_can_be_filtered_by_store_and_status_and_sorted_like_pancake(): void
    {
        $this->app(self::NOW)->stores->setOrderSource('ord_b', 'page:Home Haven PH');
        $this->order('ord_a', '500.00', self::NOW);
        $this->order('ord_b', '3000.00', self::NOW + self::HOUR);
        $this->order('ord_c', '1200.00', self::NOW + 2 * self::HOUR, addressLine: 'n/a');
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $this->post(self::NOW, $supervisor, '/stores', ['name' => 'Home Haven']);
        $storeId = $this->app(self::NOW)->stores->all()[0]->storeId;
        $this->post(self::NOW, $supervisor, '/stores/link', ['key' => 'page:Home Haven PH', 'store_id' => $storeId]);
        $orders = $this->app(self::NOW)->orders;
        $ids = static fn (array $result): array => array_map(static fn (Order $o): string => $o->orderId, $result['orders']);

        self::assertSame(['ord_c', 'ord_b', 'ord_a'], $ids($orders->search(new OrderQuery())));
        self::assertSame(['ord_a', 'ord_b', 'ord_c'], $ids($orders->search(new OrderQuery(sort: 'oldest'))));
        self::assertSame(['ord_b', 'ord_c', 'ord_a'], $ids($orders->search(new OrderQuery(sort: 'amount_desc'))));
        self::assertSame('ord_c', $ids($orders->search(new OrderQuery(sort: 'risk')))[0], 'riskiest first');
        self::assertSame('ord_c', $ids($orders->search(new OrderQuery(sort: 'risk_asc')))[2], 'riskiest last');
        self::assertSame(['ord_c', 'ord_b', 'ord_a'], $ids($orders->search(new OrderQuery(sort: 'order_desc'))));
        self::assertSame(['ord_a', 'ord_b', 'ord_c'], $ids($orders->search(new OrderQuery(sort: 'order_asc'))));

        // Clicking a heading sorts by it; clicking it again turns the order round.
        self::assertStringContainsString('sort=risk', (new OrderQuery())->columnSort('risk')['href']);
        self::assertSame('', (new OrderQuery())->columnSort('risk')['state']);
        self::assertStringContainsString('sort=risk_asc', (new OrderQuery(sort: 'risk'))->columnSort('risk')['href']);
        self::assertSame('first', (new OrderQuery(sort: 'risk'))->columnSort('risk')['state']);
        self::assertStringContainsString('sort=order_asc', (new OrderQuery(sort: 'order_desc'))->columnSort('order')['href']);
        self::assertSame('first', (new OrderQuery())->columnSort('placed')['state'], 'newest is the usual order');
        self::assertStringContainsString('sort=oldest', (new OrderQuery())->columnSort('placed')['href']);
        self::assertStringNotContainsString('sort=', (new OrderQuery(sort: 'oldest'))->columnSort('placed')['href']);
        self::assertStringContainsString('store=s1', (new OrderQuery(store: 's1'))->columnSort('risk')['href'], 'filters are kept');
        self::assertSame(['ord_b'], $ids($orders->search(new OrderQuery(store: $storeId))));
        self::assertSame(['ord_c', 'ord_a'], $ids($orders->search(new OrderQuery(store: 'none'))));
        self::assertSame('ord_b', $ids($orders->search(new OrderQuery(sort: 'store')))[0], 'named stores first');
        self::assertSame(['ord_b'], $ids($orders->search(new OrderQuery(search: 'ord_b'))));
        self::assertSame([], $ids($orders->search(new OrderQuery(search: '%'))), 'a wildcard is searched for literally');
        self::assertSame(3, $orders->search(new OrderQuery(tab: 'new'))['total']);
        self::assertSame(['ord_c'], $ids($orders->search(new OrderQuery(needsAction: true))), 'placeholder address text is flagged');

        $screen = $this->app(self::NOW)->router()->dispatch('GET', '/orders', [], $supervisor + ['QUERY_STRING' => 'store=' . $storeId]);
        self::assertSame(200, $screen['status']);
        self::assertStringContainsString('href="/orders/ord_b"', $screen['body']);
        self::assertStringContainsString('class="th-sort"', $screen['body'], 'the Risk, Order and date headings can be clicked');
        self::assertStringContainsString('sort=risk', $screen['body']);
        // ord_a may be offered as a search suggestion, but it is not listed.
        self::assertStringNotContainsString('href="/orders/ord_a"', $screen['body']);
    }

    #[Test]
    public function staff_cannot_lock_themselves_out_and_only_an_admin_manages_accounts(): void
    {
        $admin = $this->signedIn(StaffRole::ADMIN, 'owner@example.test');
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $adminId = $this->app(self::NOW)->staff->findByEmail('owner@example.test')->staffId;

        self::assertFalse($this->post(self::NOW, $supervisor, '/staff', ['email' => 'new@example.test', 'role' => 'AGENT', 'password' => 'long enough password'])['ok']);
        self::assertTrue($this->post(self::NOW, $admin, '/staff', ['email' => 'new@example.test', 'role' => 'AGENT', 'password' => 'long enough password'])['ok']);
        self::assertFalse($this->post(self::NOW, $admin, '/staff', ['email' => 'short@example.test', 'role' => 'AGENT', 'password' => 'short'])['ok']);
        self::assertFalse($this->post(self::NOW, $admin, "/staff/$adminId", ['role' => 'VIEWER', 'active' => '1'])['ok'], 'no demoting yourself');
        self::assertFalse($this->post(self::NOW, $admin, "/staff/$adminId", ['role' => 'ADMIN'])['ok'], 'no disabling yourself');
    }
}
