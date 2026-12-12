<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Every screen renders, through the real router and the real templates.
 *
 * No browser and no server: the router returns a status and a body, which is
 * enough to catch the failures that actually happen - a template referencing a
 * variable a controller stopped passing, an unescaped value, a broken route.
 */
final class WebRoutesTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App(
            $db,
            Gates::allClosed(),
            new FakeSmsTransport(1_700_000_000_000),
            null,
            \Rts\Application\Clock::fixedAt(1_700_000_000_000),
        );

        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $this->app->orders->save(new Order(
            orderId: 'ord_1',
            customerId: 'cus_1',
            lifecycleState: LifecycleState::IN_TRANSIT,
            riskLevel: RiskLevel::HIGH,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: 'Unit 1, 123 Sample Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: 1_700_000_000_000,
            items: [['sku' => 'SKU-1', 'name' => 'Wireless earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
            riskScore: 55.0,
        ));
    }

    /** A signed-in staff GET: the operator screens are not public. */
    private function get(string $path): array
    {
        return $this->app->router()->dispatch('GET', $path, [], ['HTTP_COOKIE' => $this->staffCookie()]);
    }

    private ?string $cookie = null;

    private function staffCookie(): string
    {
        if ($this->cookie === null) {
            $this->app->staffAuth->setPassword('ops@example.test', 'correct horse battery');
            $result = $this->app->staffAuth->signIn('ops@example.test', 'correct horse battery', '192.0.2.1');
            $this->cookie = \Rts\Application\StaffAuth::COOKIE . '=' . $result['cookie'];
        }

        return $this->cookie;
    }

    #[Test]
    public function every_mvp_screen_renders(): void
    {
        foreach ([
            '/', '/orders', '/orders/ord_1', '/customers', '/messages',
            '/templates', '/automations', '/interventions', '/conversations', '/changes', '/safety',
        ] as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response['status'], "$path did not render");
            self::assertStringContainsString('<!doctype html>', $response['body'], $path);
        }
    }

    #[Test]
    public function the_dashboard_leads_with_orders_that_need_attention(): void
    {
        $body = $this->get('/')['body'];

        self::assertStringContainsString('Needs attention', $body);
        self::assertStringContainsString('ord_1', $body);
        self::assertStringContainsString('HIGH', $body);
    }

    #[Test]
    public function the_dashboard_states_that_sending_is_closed(): void
    {
        // An operator must never be in doubt about whether this system is
        // capable of messaging a customer right now.
        $body = $this->get('/')['body'];

        self::assertStringContainsString('SMS sending is CLOSED', $body);
        self::assertStringContainsString('FAKE', $body);
    }

    #[Test]
    public function the_order_page_explains_the_risk_rather_than_only_scoring_it(): void
    {
        $body = $this->get('/orders/ord_1')['body'];

        self::assertStringContainsString('Why this order is scored as it is', $body);
        self::assertStringContainsString('IN_TRANSIT', $body);
    }

    #[Test]
    public function the_order_page_names_what_is_actually_missing(): void
    {
        // "The address is missing details" tells an operator to go looking.
        // "missing: barangay, province" tells them what to ask the customer.
        $this->app->orders->save(new Order(
            orderId: 'ord_gap',
            customerId: 'cus_1',
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: '900.00',
            currency: 'PHP',
            addressLine: 'Unit 2',
            barangay: '',
            cityMunicipality: 'Makati',
            province: '',
            createdAtMillis: 1_700_000_000_000,
        ));
        $this->app->risk->assess($this->app->orders->find('ord_gap'), 1_700_000_000_000);

        $body = $this->get('/orders/ord_gap')['body'];

        self::assertStringContainsString('Derived from this order', $body);
        self::assertStringContainsString('barangay', $body);
        self::assertStringContainsString('province', $body);
    }

    #[Test]
    public function customer_numbers_are_masked_on_screen(): void
    {
        $body = $this->get('/customers')['body'];

        self::assertStringNotContainsString('+639000000101', $body, 'a full number must never be displayed');
        self::assertStringContainsString('0101', $body);
    }

    #[Test]
    public function the_templates_screen_shows_the_stored_template_and_its_variables(): void
    {
        $this->app->templates->save(OrderConfirmationTemplate::default(1_700_000_000_000));

        $body = $this->get('/templates')['body'];

        self::assertStringContainsString('Order confirmation', $body);
        self::assertStringContainsString('customer_name', $body);
        self::assertStringContainsString('ORDER_DETAILS_CONFIRMATION', $body);
        // The placeholders are shown as text, not rendered into the page.
        self::assertStringContainsString('{{brand_name}}', $body);
    }

    #[Test]
    public function an_unknown_order_is_a_404_not_a_crash(): void
    {
        $response = $this->get('/orders/ord_does_not_exist');

        self::assertSame(404, $response['status']);
        self::assertStringContainsString('Not found', $response['body']);
    }

    #[Test]
    public function an_unknown_path_is_a_404(): void
    {
        self::assertSame(404, $this->get('/nope')['status']);
    }

    #[Test]
    public function order_data_is_escaped_because_it_is_external_input(): void
    {
        $this->app->customers->save(new Customer('cus_x', '<script>alert(1)</script>', '+63000000109'));

        $body = $this->get('/customers')['body'];

        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
    }

    #[Test]
    public function the_conversation_screen_shows_the_classification_and_what_was_refused(): void
    {
        // The operator's question is "why did this customer get this, and why
        // didn't we do what they asked" - both halves have to be on the page.
        $this->app->inbound->process(
            new \Rts\Domain\Messaging\InboundMessage(
                'dmsg_1',
                '+639000000101',
                'cancel po',
                1_700_000_100_000,
            ),
            1_700_000_100_000,
        );

        $conversation = $this->app->conversations->recent()[0];
        $body = $this->get('/conversations/' . $conversation->conversationId)['body'];

        self::assertStringContainsString('CANCELLATION_REQUEST', $body);
        self::assertStringContainsString('CANCEL', $body);
        self::assertStringContainsString('Refused', $body);
        self::assertStringContainsString('NOT cancelled', $body);
    }

    #[Test]
    public function the_intervention_queue_says_what_it_cannot_do(): void
    {
        $body = $this->get('/interventions')['body'];

        // A fragment short enough to survive the template's line wrapping.
        self::assertStringContainsString('It never, by itself, permits', $body);
        self::assertStringContainsString('gated, human-approved and audited', $body);
    }

    #[Test]
    public function an_unknown_conversation_is_a_404_not_a_crash(): void
    {
        self::assertSame(404, $this->get('/conversations/conv_nope')['status']);
    }

    #[Test]
    public function a_customer_message_is_escaped_on_the_conversation_screen(): void
    {
        // Inbound SMS is external input and a customer can write anything.
        $this->app->inbound->process(
            new \Rts\Domain\Messaging\InboundMessage(
                'dmsg_x',
                '+639000000101',
                'cancel <script>alert(1)</script>',
                1_700_000_100_000,
            ),
            1_700_000_100_000,
        );

        $conversation = $this->app->conversations->recent()[0];
        $body = $this->get('/conversations/' . $conversation->conversationId)['body'];

        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
    }

    #[Test]
    public function the_change_queue_says_a_proposal_is_not_a_change(): void
    {
        $body = $this->get('/changes')['body'];

        self::assertStringContainsString('proposal', $body);
        self::assertStringContainsString('nothing on an order changes until a person approves', $body);
    }

    #[Test]
    public function the_customer_form_does_not_inherit_the_operator_navigation(): void
    {
        // A stranger holding a leaked link must not be handed a menu of the
        // order book, so the customer page uses its own layout entirely.
        $mint = $this->app->reviewTokenService->mint('ord_1', 1_700_000_000_000, 'corr');
        $body = $this->app->router()->dispatch('GET', '/review/' . $mint->rawToken)['body'];

        self::assertStringContainsString('Your order', $body);
        self::assertStringNotContainsString('href="/orders"', $body);
        self::assertStringNotContainsString('href="/safety"', $body);
    }
}
