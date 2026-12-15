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
        [$route, $query] = array_pad(explode('?', $path, 2), 2, '');

        return $this->app->router()->dispatch('GET', $route, [], ['HTTP_COOKIE' => $this->staffCookie(), 'QUERY_STRING' => $query]);
    }

    /** Follows one redirect, as a browser would. */
    private function follow(string $path): array
    {
        $first = $this->get($path);
        self::assertContains($first['status'], [302, 303], "$path redirects");

        return $this->get($first['headers']['Location']);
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
            '/templates', '/automations', '/interventions', '/changes', '/safety',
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

        self::assertStringContainsString('To do', $body);
        self::assertStringContainsString('Check order ord_1', $body);
        self::assertStringContainsString('High risk', $body);
    }

    #[Test]
    public function the_dashboard_states_that_sending_is_closed(): void
    {
        // An operator must never be in doubt about whether this system is
        // capable of messaging a customer right now.
        $body = $this->get('/')['body'];

        self::assertStringContainsString('Test mode', $body);
        // How texts are sent is on Safety switches, not the dashboard (owner, 2026-12-15).
        self::assertStringNotContainsString('Sent through', $body);
    }

    #[Test]
    public function the_dashboard_cards_lead_to_the_lists_they_count(): void
    {
        $body = $this->get('/')['body'];

        self::assertStringContainsString('<a class="plain" href="/messages">Messages</a>', $body);
        self::assertStringContainsString(' Total</span>', $body);
        self::assertStringNotContainsString(' in all', $body);
        self::assertStringContainsString('href="/orders?risk%5B0%5D=HIGH"', $body);
        $filtered = $this->get('/orders?risk%5B0%5D=HIGH')['body'];
        self::assertStringContainsString('value="HIGH" checked', $filtered, 'Orders opens with the risk already filtered');
    }

    #[Test]
    public function staff_screens_load_fonts_and_images_from_this_site_only(): void
    {
        // The Velotix font and logo are served from public/assets. The CSP
        // lets the staff screens load fonts and images from this site and
        // nowhere else. The only script is this site's own file for search
        // suggestions: no inline script, no 'unsafe-inline' for scripts.
        $response = $this->get('/');
        $csp = $response['headers']['Content-Security-Policy'];

        self::assertStringContainsString("default-src 'none'", $csp);
        self::assertStringContainsString("font-src 'self'", $csp);
        self::assertStringContainsString("img-src 'self'", $csp);
        self::assertStringContainsString("script-src 'self';", $csp);
        self::assertStringNotContainsString("'unsafe-eval'", $csp);
        self::assertSame(1, preg_match_all('/<script\b/', $response['body']));
        self::assertMatchesRegularExpression('~<script src="/assets/suggest\.js\?v=[0-9a-f]{10}" defer></script>~', $response['body']);
        self::assertFileExists(__DIR__ . '/../../public/assets/suggest.js');
        self::assertStringNotContainsString('https://', $response['body']);
        self::assertStringContainsString('/assets/outfit-latin.woff2', $response['body']);
        foreach (['outfit-latin.woff2', 'velotix-logo-white.png', 'OFL-Outfit.txt'] as $asset) {
            self::assertFileExists(__DIR__ . '/../../public/assets/' . $asset);
        }
    }

    #[Test]
    public function every_staff_screen_renders_for_a_signed_in_person(): void
    {
        foreach (['/', '/orders', '/orders/ord_1', '/interventions',
            '/changes', '/customers', '/messages', '/templates', '/stores', '/automations', '/safety'] as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response['status'], $path);
            self::assertStringContainsString('aria-current="page"', $response['body'], "$path marks where you are");
        }
    }

    #[Test]
    public function headings_carry_no_caption_and_the_logo_no_tagline(): void
    {
        foreach (['/', '/orders', '/orders/ord_1', '/interventions', '/changes', '/customers',
            '/messages', '/templates', '/stores', '/automations', '/safety', '/staff', '/activity', '/account'] as $path) {
            $body = $this->get($path)['body'];
            self::assertStringNotContainsString('eyebrow', $body, $path);
            self::assertStringNotContainsString('Order care', $body, $path);
        }
    }

    #[Test]
    public function the_dashboard_to_do_names_the_order_and_what_to_do(): void
    {
        $body = $this->get('/')['body']; // ord_1 is stored at High risk

        self::assertStringContainsString('Check order ord_1', $body);
        self::assertStringContainsString('href="/orders/ord_1"', $body);
        self::assertStringNotContainsString('border-left: 4px', $body, 'no coloured edge on cards');
    }

    #[Test]
    public function an_admin_sees_what_clearing_a_page_would_do_before_anything_is_cleared(): void
    {
        $this->app->stores->setOrderSource('ord_1', 'page:Old Checkout');
        $cookie = ['HTTP_COOKIE' => $this->staffCookie()];

        $stores = $this->get('/stores')['body'];
        self::assertStringContainsString('/stores/clear?key=page%3AOld%20Checkout', $stores);

        $page = $this->app->router()->dispatch('GET', '/stores/clear', [], $cookie + ['QUERY_STRING' => 'key=page%3AOld%20Checkout']);
        self::assertSame(200, $page['status']);
        self::assertStringContainsString('Clear orders from', $page['body']);
        self::assertStringContainsString('Old Checkout', $page['body']);
        self::assertStringContainsString('Pancake keeps every order', $page['body']);
        self::assertNotNull($this->app->orders->find('ord_1'), 'looking clears nothing');

        $unknown = $this->app->router()->dispatch('GET', '/stores/clear', [], $cookie + ['QUERY_STRING' => 'key=page%3ANo%20Such']);
        self::assertSame(404, $unknown['status']);
    }

    #[Test]
    public function the_order_page_explains_the_risk_rather_than_only_scoring_it(): void
    {
        $body = $this->get('/orders/ord_1')['body'];

        self::assertStringContainsString('What to do', $body);
        self::assertStringContainsString('Order details', $body);
        self::assertStringContainsString('IN_TRANSIT', $body);
    }

    #[Test]
    public function the_order_page_opens_with_no_action_selected(): void
    {
        $body = $this->get('/orders/ord_1')['body'];

        self::assertMatchesRegularExpression('/id="act-none" checked/', $body);
        self::assertDoesNotMatchRegularExpression('/id="act-(ask|text|mark)" checked/', $body, 'no panel open by default (owner, 2026-12-15)');
        self::assertStringNotContainsString('class="btn primary" for="act-', $body, 'no button looks picked before it is pressed');
    }

    #[Test]
    public function reply_keywords_are_added_on_the_automations_screen(): void
    {
        $body = $this->get('/automations')['body'];

        self::assertStringContainsString('id="keywords"', $body);
        self::assertStringContainsString('action="/keywords"', $body);
        self::assertStringContainsString('name="phrase"', $body);
        self::assertStringNotContainsString('href="/keywords"', $body, 'no separate screen in the menu');

        $old = $this->get('/keywords');
        self::assertSame(303, $old['status']);
        self::assertSame('/automations#keywords', $old['headers']['Location']);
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

        self::assertStringContainsString('class="flag', $body, 'why it is flagged, beside the detail it is about');
        self::assertStringContainsString('Ask the customer for the missing part of the address', $body, 'the next step says what to do');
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
        self::assertStringContainsString('On · 1', $body, 'the list is split into On and Off');
        self::assertStringContainsString('Off · 0', $body);
        // The placeholders are shown as text, not rendered into the page.
        self::assertStringContainsString('{{store_name}}', $body);

        // The wording and its variables are on the text's own page.
        $edit = $this->get('/templates/' . OrderConfirmationTemplate::TEMPLATE_ID)['body'];
        self::assertStringContainsString('customer_name', $edit);
        self::assertStringContainsString('ORDER_DETAILS_CONFIRMATION', $edit);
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
        $body = $this->follow('/conversations/' . $conversation->conversationId)['body'];

        self::assertStringContainsString('CANCELLATION_REQUEST', $body);
        self::assertStringContainsString('CANCEL', $body);
        self::assertStringContainsString('Not done automatically, because', $body);
        self::assertStringContainsString('NOT cancelled', $body);
    }

    #[Test]
    public function conversations_and_texts_sent_are_one_messages_screen(): void
    {
        $this->app->inbound->process(
            new \Rts\Domain\Messaging\InboundMessage('dmsg_2', '+639000000101', 'saan na po order ko', 1_700_000_100_000),
            1_700_000_100_000,
        );
        $conversation = $this->app->conversations->recent()[0];

        $list = $this->get('/messages');
        self::assertSame(200, $list['status']);
        self::assertStringContainsString('saan na po order ko', $list['body'], 'the latest text is previewed in the list');
        self::assertStringContainsString('Needs reply', $list['body']);
        self::assertStringContainsString('href="/messages"', $list['body'], 'one Messages item in the menu');
        self::assertStringNotContainsString('>Conversations<', $list['body']);
        self::assertStringNotContainsString('Texts sent', $list['body']);

        $thread = $this->get('/messages?c=' . rawurlencode($conversation->customerId));
        self::assertStringContainsString('class="bubble in"', $thread['body']);
        self::assertStringContainsString('/conversations/' . $conversation->conversationId . '/reply', $thread['body'], 'replies still go to the conversation');
        self::assertStringNotContainsString('class="bubble', $list['body'], 'the list does not open a thread by itself');
        self::assertStringContainsString('href="/messages?c=' . rawurlencode($conversation->customerId) . '"', $list['body'], 'a row opens the customer');
        self::assertStringContainsString('All messages', $thread['body'], 'the thread has its own page, with the way back');
        self::assertSame(1, preg_match_all('/<a class="row" href="\/messages\?/', $this->get('/messages?show=attention')['body']));
        self::assertSame(0, preg_match_all('/<a class="row" href="\/messages\?/', $this->get('/messages?show=queued')['body']));
        self::assertStringContainsString('No match', $this->get('/messages?q=nobody-by-this-name')['body']);
        self::assertSame('/messages?show=attention', $this->get('/conversations?show=attention')['headers']['Location'], 'old links still land');
    }

    #[Test]
    public function the_dashboard_says_only_live_or_test_mode(): void
    {
        $body = $this->get('/')['body'];

        self::assertMatchesRegularExpression('~class="hero-pill off"[^>]*>\s*<svg.*?</svg>\s*Test mode\s*</a>~s', $body);
        self::assertStringNotContainsString('ALL_CUSTOMERS', $body);
        self::assertStringNotContainsString('SMS_ALLOW_SEND', $body);
        self::assertStringNotContainsString('Texts on', $body);
    }

    #[Test]
    public function the_intervention_queue_says_what_it_cannot_do(): void
    {
        $body = $this->get('/interventions')['body'];

        // A fragment short enough to survive the template's line wrapping.
        self::assertStringContainsString('It never, by itself, allows an action', $body);
        self::assertStringContainsString('needs a person\'s approval and is recorded', $body);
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
        $body = $this->follow('/conversations/' . $conversation->conversationId)['body'];

        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
    }

    #[Test]
    public function the_change_queue_says_a_proposal_is_not_a_change(): void
    {
        $body = $this->get('/changes')['body'];

        $this->app->changeRequests->save(new \Rts\Domain\Change\OrderChangeRequest(
            'req_1', 'ord_1', 'cus_1', \Rts\Domain\Change\ChangeField::BARANGAY, 'Poblacion', 'San Antonio',
            \Rts\Domain\Change\ChangeSource::INBOUND_SMS, 'ref', \Rts\Domain\Change\ReviewRoute::HUMAN, 'HIGH', 1_700_000_000_000,
        ));

        $body = $this->get('/changes')['body'];

        self::assertStringContainsString('Nothing changes on an order until a person makes the change in Pancake', $body);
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
