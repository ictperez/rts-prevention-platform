<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gates;
use Rts\Application\TestOrders;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Domain\Template\SmsTemplate;
use Rts\Domain\Template\StatusUpdateTemplates;
use Rts\Domain\Template\TemplateRenderer;
use Rts\Domain\Template\TemplateVariable;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The owner's requests of 2026-12-14, second round: safety switches set from
 * the screen, the smart search, the customer screens, automation rules, and
 * {{store_name}} in place of {{brand_name}}.
 */
final class OwnerControlsTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const PASSWORD = 'correct horse battery';
    private const PHONE = '+639000000101';
    private const ORIGIN = ['HTTP_HOST' => 'rts.example.test', 'HTTP_ORIGIN' => 'https://rts.example.test', 'REMOTE_ADDR' => '192.0.2.10'];

    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        $app = $this->app();
        $app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        foreach (StatusUpdateTemplates::all(self::NOW) as $template) {
            $app->templates->save($template);
        }
        $app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        foreach (DefaultAutomations::statusUpdates(self::NOW) as $automation) {
            $app->automations->save($automation);
        }
        $app->customers->save(new Customer('cus_1', 'Maria Santos', self::PHONE));
    }

    private function app(?Gates $gates = null): App
    {
        return new App($this->db, $gates ?? Gates::allClosed(), new FakeSmsTransport(self::NOW), null, Clock::fixedAt(self::NOW));
    }

    /** @return array<string,string> */
    private function signedIn(StaffRole $role, string $email): array
    {
        $app = $this->app();
        $app->staffAuth->setPassword($email, self::PASSWORD, $role);
        $response = $app->router()->dispatch('POST', '/login', ['email' => $email, 'password' => self::PASSWORD], self::ORIGIN);

        return self::ORIGIN + ['HTTP_COOKIE' => explode(';', $response['headers']['Set-Cookie'])[0]];
    }

    /** @return array{ok:?bool,message:string,location:string,status:int} */
    private function post(array $server, string $path, array $body = []): array
    {
        $hash = hash('sha256', explode('=', $server['HTTP_COOKIE'], 2)[1]);
        $stmt = $this->db->pdo->prepare('SELECT csrf_token FROM staff_sessions WHERE session_hash = ?');
        $stmt->execute([$hash]);
        $response = $this->app()->router()->dispatch('POST', $path, $body + ['csrf' => (string) $stmt->fetchColumn()], $server);
        $location = $response['headers']['Location'] ?? '';
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return [
            'ok' => isset($query['fok']) ? $query['fok'] === '1' : null,
            'message' => (string) ($query['flash'] ?? ''),
            'location' => $location,
            'status' => $response['status'],
        ];
    }

    private function get(array $server, string $path, string $query = ''): array
    {
        return $this->app()->router()->dispatch('GET', $path, [], $server + ['QUERY_STRING' => $query, 'REQUEST_METHOD' => 'GET']);
    }

    private function order(string $id, string $amount, string $pancakeId): void
    {
        $order = new Order(
            orderId: $id,
            customerId: 'cus_1',
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: $amount,
            currency: 'PHP',
            addressLine: 'Blk 5 Lot 12 Rizal Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            pancakeOrderId: $pancakeId,
            items: [['sku' => 'S1', 'name' => 'Wireless earbuds', 'qty' => 1, 'unitPrice' => $amount]],
        );
        $this->app()->orderService->recordNewOrder($order, self::NOW, 'intake_' . $id);
    }

    // --- safety switches ---------------------------------------------------

    #[Test]
    public function an_admin_switches_sending_on_from_the_screen_and_every_new_request_sees_it(): void
    {
        $admin = $this->signedIn(StaffRole::ADMIN, 'owner@example.test');
        self::assertFalse($this->app()->gates->smsAllowSend);

        $refused = $this->post($admin, '/safety', ['switch' => 'SMS_ALLOW_SEND', 'value' => 'true']);
        self::assertFalse($refused['ok'], 'switching on needs the box ticked');
        self::assertFalse($this->app()->gates->smsAllowSend);

        $done = $this->post($admin, '/safety', ['switch' => 'SMS_ALLOW_SEND', 'value' => 'true', 'confirm' => 'yes']);
        self::assertTrue($done['ok'], $done['message']);
        self::assertTrue($this->app()->gates->smsAllowSend, 'a fresh request reads the stored switch');
        self::assertFalse($this->app()->gates->smsToAllCustomers, 'texts still go to test phones only');

        $log = $this->app()->staffAudit->recentForAction('SAFETY_SWITCH');
        self::assertSame('owner@example.test', $log[0]['email']);
        self::assertStringContainsString('off → on', $log[0]['detail']);
    }

    #[Test]
    public function a_supervisor_can_switch_off_but_not_on_and_a_viewer_neither(): void
    {
        $this->app()->gateSettings->set('SMS_ALLOW_SEND', 'true', 'test', self::NOW);
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $viewer = $this->signedIn(StaffRole::VIEWER, 'look@example.test');

        self::assertFalse($this->post($viewer, '/safety', ['switch' => 'SMS_ALLOW_SEND', 'value' => 'false'])['ok']);
        self::assertTrue($this->app()->gates->smsAllowSend);

        self::assertTrue($this->post($supervisor, '/safety', ['switch' => 'SMS_ALLOW_SEND', 'value' => 'false'])['ok']);
        self::assertFalse($this->app()->gates->smsAllowSend);

        $again = $this->post($supervisor, '/safety', ['switch' => 'SMS_ALLOW_SEND', 'value' => 'true', 'confirm' => 'yes']);
        self::assertFalse($again['ok']);
        self::assertStringContainsString('Only an admin', $again['message']);
        self::assertFalse($this->app()->gates->smsAllowSend);
    }

    #[Test]
    public function texting_customers_must_be_typed_out_and_test_mode_is_one_click_back(): void
    {
        $admin = $this->signedIn(StaffRole::ADMIN, 'owner@example.test');

        $ticked = $this->post($admin, '/safety', ['switch' => 'SMS_RECIPIENT_SCOPE', 'value' => 'ALL_CUSTOMERS', 'confirm' => 'yes']);
        self::assertFalse($ticked['ok'], 'a tick is not enough to reach customers');
        self::assertStringContainsString('CUSTOMERS', $ticked['message']);
        self::assertFalse($this->app()->gates->smsToAllCustomers);

        self::assertTrue($this->post($admin, '/safety', ['switch' => 'SMS_RECIPIENT_SCOPE', 'value' => 'ALL_CUSTOMERS', 'confirm_text' => 'customers'])['ok']);
        self::assertTrue($this->app()->gates->smsToAllCustomers);

        self::assertTrue($this->post($admin, '/safety', ['switch' => 'SMS_RECIPIENT_SCOPE', 'value' => 'ALLOWLIST'])['ok']);
        self::assertFalse($this->app()->gates->smsToAllCustomers);
    }

    #[Test]
    public function going_live_is_typed_out_by_an_admin_and_reaches_customers(): void
    {
        $admin = $this->signedIn(StaffRole::ADMIN, 'owner@example.test');
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');

        self::assertFalse($this->post($supervisor, '/safety/mode', ['mode' => 'LIVE', 'confirm_text' => 'LIVE'])['ok']);
        $untyped = $this->post($admin, '/safety/mode', ['mode' => 'LIVE', 'confirm_text' => 'yes']);
        self::assertFalse($untyped['ok']);
        self::assertStringContainsString('LIVE', $untyped['message']);
        self::assertFalse($this->app()->gates->smsAllowSend);

        self::assertTrue($this->post($admin, '/safety/mode', ['mode' => 'LIVE', 'confirm_text' => ' live '])['ok']);
        $gates = $this->app()->gates;
        self::assertTrue($gates->smsAllowSend);
        self::assertTrue($gates->smsToAllCustomers);
        self::assertStringContainsString('paused → live', $this->app()->staffAudit->recentForAction('SAFETY_SWITCH')[0]['detail']);
    }

    #[Test]
    public function a_supervisor_can_leave_live_for_test_mode_but_not_start_sending(): void
    {
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $viewer = $this->signedIn(StaffRole::VIEWER, 'look@example.test');

        // Sending off in the setup file: starting test mode sends to real phones.
        $refused = $this->post($supervisor, '/safety/mode', ['mode' => 'TEST']);
        self::assertFalse($refused['ok']);
        self::assertFalse($this->app()->gates->smsAllowSend);

        $this->app()->gateSettings->set('SMS_RECIPIENT_SCOPE', 'ALL_CUSTOMERS', 'test', self::NOW);
        $this->app()->gateSettings->set('SMS_ALLOW_SEND', 'true', 'test', self::NOW);
        self::assertFalse($this->post($viewer, '/safety/mode', ['mode' => 'TEST'])['ok']);
        self::assertTrue($this->post($supervisor, '/safety/mode', ['mode' => 'TEST'])['ok']);
        $gates = $this->app()->gates;
        self::assertTrue($gates->smsAllowSend);
        self::assertFalse($gates->smsToAllCustomers, 'test mode: test phones only');

        $page = $this->get($supervisor, '/safety')['body'];
        self::assertStringContainsString('<h2>Live</h2>', $page);
        self::assertStringContainsString('<h2>Test mode</h2>', $page);
        self::assertStringContainsString('Test phones', $page);
        self::assertStringContainsString('SIMs', $page);
        self::assertStringNotContainsString('How texts are sent', $page);
        self::assertStringNotContainsString('Go live</button>', $page, 'only an admin is offered going live');
    }

    #[Test]
    public function test_phones_are_added_masked_and_a_customer_number_is_refused(): void
    {
        $admin = $this->signedIn(StaffRole::ADMIN, 'owner@example.test');

        $added = $this->post($admin, '/safety/numbers', ['number' => '0917 555 0101']);
        self::assertTrue($added['ok'], $added['message']);
        self::assertStringNotContainsString('5550101', $added['message'], 'the number is masked');
        self::assertSame(['+639175550101'], $this->app()->gates->recipientAllowlist);

        self::assertFalse($this->post($admin, '/safety/numbers', ['number' => '0900 000 0101'])['ok'], 'a customer of this shop');
        self::assertFalse($this->post($admin, '/safety/numbers', ['number' => '12345'])['ok']);

        $page = $this->get($admin, '/safety');
        self::assertStringNotContainsString('9175550101', $page['body'], 'the page never carries the full number');
        $id = \Rts\Application\StaffActions::numberId('+639175550101');
        self::assertTrue($this->post($admin, '/safety/numbers', ['remove' => $id])['ok']);
        self::assertSame([], $this->app()->gates->recipientAllowlist);
    }

    #[Test]
    public function a_stored_value_that_is_not_allowed_is_ignored_and_the_gate_stays_closed(): void
    {
        $this->db->pdo->exec("INSERT INTO gate_settings (name, value, updated_at, updated_by) VALUES ('SMS_ALLOW_SEND', 'yes', 1, 'x')");
        $this->db->pdo->exec("INSERT INTO gate_settings (name, value, updated_at, updated_by) VALUES ('SMS_RECIPIENT_SCOPE', 'all_customers', 1, 'x')");
        $this->db->pdo->exec("INSERT INTO gate_settings (name, value, updated_at, updated_by) VALUES ('PANCAKE_ALLOW_WRITES', 'true', 1, 'x')");

        $gates = $this->app()->gates;
        self::assertFalse($gates->smsAllowSend);
        self::assertFalse($gates->smsToAllCustomers);
        self::assertFalse($gates->pancakeAllowWrites, 'switches with nothing built behind them cannot be stored');
    }

    #[Test]
    public function a_stored_switch_overrides_the_setup_file_in_both_directions(): void
    {
        $open = Gates::withSmsSendingOpenForTests();
        self::assertTrue($this->app($open)->gates->smsAllowSend);
        $this->app()->gateSettings->set('SMS_ALLOW_SEND', 'false', 'test', self::NOW);
        self::assertFalse($this->app($open)->gates->smsAllowSend, 'switched off on the screen wins over the setup file');
        self::assertNotNull($this->app($open)->gates->blocksSending('+639175550101'));
    }

    // --- search ------------------------------------------------------------

    #[Test]
    public function search_suggests_stored_data_but_never_a_phone_number(): void
    {
        $this->order('ord_1', '1250.00', '4321');
        $admin = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        $page = $this->get($admin, '/customers');
        preg_match('~<datalist id="search-suggest">(.*?)</datalist>~s', $page['body'], $m);
        $list = $m[1] ?? '';
        self::assertStringContainsString('value="4321"', $list);
        self::assertStringContainsString('value="Maria Santos"', $list);
        self::assertStringContainsString('value="Wireless earbuds"', $list);
        self::assertStringNotContainsString('0101', $list);

        // Every search box asks for suggestions, none until something is typed,
        // and the main one just says Search.
        foreach (['/orders', '/customers', '/search'] as $path) {
            $page = $this->get($this->signedIn(StaffRole::AGENT, 'agent@example.test'), $path)['body'];
            self::assertGreaterThanOrEqual(2, substr_count($page, 'data-suggest="search-suggest"'), $path);
            self::assertStringNotContainsString(' list="search-suggest"', $page, $path);
        }
        self::assertStringContainsString('placeholder="Search" aria-label="Search"', $page);
    }

    #[Test]
    public function an_exact_order_number_opens_the_order_and_anything_else_lists_matches(): void
    {
        $this->order('ord_1', '1250.00', '4321');
        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');

        $exact = $this->get($agent, '/search', 'q=4321');
        self::assertSame(302, $exact['status']);
        self::assertSame('/orders/ord_1', $exact['headers']['Location']);

        $product = $this->get($agent, '/search', 'q=earbuds');
        self::assertSame(200, $product['status']);
        self::assertStringContainsString('href="/orders/ord_1"', $product['body']);

        $person = $this->get($agent, '/search', 'q=santos');
        self::assertStringContainsString('href="/customers/cus_1"', $person['body']);
        self::assertStringContainsString('Nothing found', $this->get($agent, '/search', 'q=zzzz')['body']);
    }

    // --- customers ---------------------------------------------------------

    #[Test]
    public function the_customer_list_adds_up_each_customers_orders(): void
    {
        $this->order('ord_1', '1250.00', '4321');
        $this->order('ord_2', '800.00', '4322');
        $this->db->pdo->exec("UPDATE orders SET lifecycle_state = 'DELIVERED' WHERE order_id = 'ord_2'");

        $row = $this->app()->customerDirectory->list('', '', 1)['rows'][0];
        self::assertSame(2, $row['orders']);
        self::assertSame(1, $row['open']);
        self::assertSame(1, $row['delivered']);
        self::assertSame(800.0, $row['collected']);
        self::assertSame(1250.0, $row['toCollect']);
        self::assertSame('+63••••••0101', $row['phone']);

        $lists = $this->app()->customerDirectory->list('repeat', '', 1);
        self::assertSame(1, $lists['counts']['repeat']);
        self::assertSame(0, $lists['counts']['returned']);
        self::assertSame([], $this->app()->customerDirectory->list('returned', '', 1)['rows']);

        $agent = $this->signedIn(StaffRole::VIEWER, 'look@example.test');
        // The list says it in words: no bare number, no "on the way" for an
        // order that may not have shipped yet.
        $list = $this->get($agent, '/customers')['body'];
        self::assertStringContainsString('2 orders', $list);
        self::assertStringContainsString('1 not delivered yet · ₱1,250 to collect', $list);
        self::assertStringNotContainsString('on the way', $list);

        $page = $this->get($agent, '/customers/cus_1');
        self::assertSame(200, $page['status']);
        self::assertStringContainsString('Paid in total', $page['body']);
        self::assertStringNotContainsString('9000000101', $page['body']);
        self::assertSame(404, $this->get($agent, '/customers/nobody')['status']);

        // A customer who never texted back can still be texted (owner, 2026-12-15).
        self::assertStringNotContainsString('reply-box"', $this->get($agent, '/messages', 'c=cus_1')['body'], 'a viewer only looks');
        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');
        $thread = $this->get($agent, '/messages', 'c=cus_1')['body'];
        self::assertStringContainsString('action="/messages/customer/cus_1/reply"', $thread);
        self::assertStringContainsString('Text the customer', $thread);
        $sent = $this->post($agent, '/messages/customer/cus_1/reply', ['text' => 'Hello po', 'back' => '/messages?c=cus_1']);
        self::assertSame(303, $sent['status']);
        self::assertNotNull($this->app()->conversations->findFor('cus_1', $this->app()->orders->forCustomer('cus_1')[0]->orderId)
            ?? $this->app()->conversations->findFor('cus_1', $this->app()->orders->forCustomer('cus_1')[1]->orderId));
    }

    // --- automations -------------------------------------------------------

    #[Test]
    public function a_supervisor_adds_rules_to_an_automation_and_the_shipped_rules_stay(): void
    {
        $id = DefaultAutomations::STATUS_ON_PACKED;
        $before = $this->app()->automations->find($id);
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $agent = $this->signedIn(StaffRole::AGENT, 'agent@example.test');

        self::assertFalse($this->post($agent, '/automations/' . $id, ['rules' => '1', 'enabled' => '1', 'min_amount' => '2000'])['ok']);
        self::assertFalse($this->post($supervisor, '/automations/' . $id, ['rules' => '1', 'enabled' => '1', 'min_amount' => 'lots'])['ok']);
        self::assertFalse($this->post($supervisor, '/automations/' . $id, ['rules' => '1', 'enabled' => '1', 'min_amount' => '3000', 'max_amount' => '1000'])['ok']);

        $saved = $this->post($supervisor, '/automations/' . $id, ['rules' => '1', 'enabled' => '1', 'min_amount' => '2,000', 'max_risk' => 'MEDIUM', 'complete_address' => '1']);
        self::assertTrue($saved['ok'], $saved['message']);
        $after = $this->app()->automations->find($id);
        self::assertSame($before->version + 1, $after->version);
        $fields = array_map(static fn ($c): string => $c->field . ' ' . $c->operator?->value, $after->conditions);
        self::assertContains('customer.suppressed eq', $fields);
        self::assertContains('order.awareness_issued eq', $fields);
        self::assertContains('order.total_amount gte', $fields);
        self::assertContains('order.rts_risk_level in', $fields);
        self::assertContains('order.has_complete_address eq', $fields);

        // Clearing the form removes only the rules the screen added.
        self::assertTrue($this->post($supervisor, '/automations/' . $id, ['rules' => '1', 'enabled' => '1'])['ok']);
        self::assertCount(count($before->conditions), $this->app()->automations->find($id)->conditions);

        // The list's on/off button leaves the rules alone.
        self::assertTrue($this->post($supervisor, '/automations/' . $id, ['enabled' => '0', 'back' => '/automations'])['ok']);
        self::assertFalse($this->app()->automations->find($id)->enabled);

        // Saving rules leaves on/off alone; the list shows a switch.
        $this->post($supervisor, '/automations/' . $id, ['rules' => '1', 'min_amount' => '500']);
        self::assertFalse($this->app()->automations->find($id)->enabled);
        self::assertStringContainsString('role="switch" aria-checked="false"', $this->get($supervisor, '/automations')['body']);
        self::assertStringContainsString('Replies that need no answer', $this->get($supervisor, '/automations')['body']);
    }

    #[Test]
    public function an_automation_can_be_tried_on_an_order_without_sending_anything(): void
    {
        $this->order('ord_1', '1250.00', '4321');
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $id = DefaultAutomations::AWARENESS_ON_ORDER_CREATED;
        $this->post($supervisor, '/automations/' . $id, ['rules' => '1', 'enabled' => '1', 'min_amount' => '2000']);
        $sentBefore = count($this->app()->messages->outboxForOrder('ord_1'));

        $page = $this->get($supervisor, '/automations/' . $id, 'test=4321');
        self::assertSame(200, $page['status']);
        self::assertStringContainsString('does not match every rule', $page['body']);
        self::assertStringContainsString('The amount is at least ₱2,000', $page['body']);
        self::assertSame($sentBefore, count($this->app()->messages->outboxForOrder('ord_1')));
        $form = $this->get($supervisor, '/automations/' . $id)['body'];
        self::assertDoesNotMatchRegularExpression('/name="(city|province|barangay)/', $form, 'no rule by where people live');
    }

    // --- templates ---------------------------------------------------------

    #[Test]
    public function install_renames_brand_name_to_store_name_in_stored_templates(): void
    {
        $app = $this->app();
        $old = $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID);
        $legacy = new SmsTemplate(
            $old->templateId, $old->category, $old->name, $old->description, $old->language,
            str_replace('{{store_name}}', '{{brand_name}}', 'Edited: ' . $old->body),
            array_map(static fn (TemplateVariable $v) => $v->name === 'store_name' ? new TemplateVariable('brand_name', true, 'old') : $v, $old->variables),
            $old->messageClass, $old->expectedReplyContext, $old->enabled, $old->maxLength, 4, $old->createdAtMillis, self::NOW, 'staff:owner@example.test',
        );
        $app->templates->save($legacy);

        (new TestOrders($app))->installDefaults(self::NOW);
        $renamed = $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID);
        self::assertStringStartsWith('Edited: {{store_name}}', $renamed->body, 'the edited wording is kept, only the name changes');
        self::assertTrue($renamed->declares('store_name'));
        self::assertFalse($renamed->declares('brand_name'));
        self::assertSame(5, $renamed->version);

        $values = ['store_name' => 'HOME HAVEN', 'customer_name' => 'Ana', 'order_number' => '1', 'item_summary' => 'x', 'total_payable' => 'PHP 1', 'delivery_address' => 'Makati', 'support_contact' => 'reply here'];
        $render = (new TemplateRenderer())->render($renamed, $values);
        self::assertTrue($render->ok, (string) $render->failureReason);
        self::assertStringContainsString('HOME HAVEN:', $render->body);

        (new TestOrders($app))->installDefaults(self::NOW);
        self::assertSame(5, $app->templates->find(OrderConfirmationTemplate::TEMPLATE_ID)->version, 'running install again changes nothing');
    }

    #[Test]
    public function the_template_screens_show_no_version_numbers(): void
    {
        $supervisor = $this->signedIn(StaffRole::SUPERVISOR, 'lead@example.test');
        $list = $this->get($supervisor, '/templates')['body'];
        self::assertDoesNotMatchRegularExpression('/>v\d+ ·|Save as version/', $list);
        $edit = $this->get($supervisor, '/templates/' . OrderConfirmationTemplate::TEMPLATE_ID)['body'];
        self::assertStringNotContainsString('Save as version', $edit);
        self::assertStringContainsString('{{store_name}}', $edit);
    }
}
