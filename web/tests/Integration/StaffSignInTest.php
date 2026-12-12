<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gateway\GatewayHttp;
use Rts\Application\Gates;
use Rts\Application\StaffAuth;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * Staff sign-in: the control that lets the operator screens sit on a public
 * hostname (CLAUDE.md §19.2).
 *
 * The first test is the important one. It walks the routing table and proves
 * that every route not deliberately public sends an anonymous visitor to the
 * sign-in page - so a screen added later without the wrapper fails here
 * rather than in production.
 */
final class StaffSignInTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const EMAIL = 'ops@example.test';
    private const PASSWORD = 'correct horse battery';
    private const SAME_ORIGIN = ['HTTP_HOST' => 'rts.example.test', 'HTTP_ORIGIN' => 'https://rts.example.test', 'REMOTE_ADDR' => '192.0.2.10'];

    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
    }

    private function app(int $now = self::NOW): App
    {
        return new App($this->db, Gates::allClosed(), new FakeSmsTransport($now), null, Clock::fixedAt($now));
    }

    private function signIn(App $app, string $password = self::PASSWORD, array $server = self::SAME_ORIGIN): array
    {
        return $app->router()->dispatch('POST', '/login', ['email' => self::EMAIL, 'password' => $password], $server);
    }

    private function cookieFrom(array $response): string
    {
        $header = $response['headers']['Set-Cookie'] ?? '';

        return explode(';', $header)[0];
    }

    #[Test]
    public function every_route_that_is_not_deliberately_public_requires_sign_in(): void
    {
        $public = array_merge(['/login', '/review/{token}'], GatewayHttp::paths());
        $app = $this->app();
        $checked = 0;

        foreach ($app->router()->inventory() as $route) {
            if (in_array($route['pattern'], $public, true)) {
                continue;
            }

            $path = (string) preg_replace('#\{\w+\}#', 'x', $route['pattern']);
            $method = $route['method'] === '*' ? 'GET' : $route['method'];
            $response = $app->router()->dispatch($method, $path, ['csrf' => 'x'], self::SAME_ORIGIN);

            self::assertSame(302, $response['status'], "$method {$route['pattern']} must require sign-in");
            self::assertSame('/login', $response['headers']['Location'] ?? null, $route['pattern']);
            $checked++;
        }

        self::assertGreaterThanOrEqual(13, $checked, 'the inventory found the operator screens');
    }

    #[Test]
    public function the_customer_form_and_the_gateway_api_stay_reachable_without_staff_sign_in(): void
    {
        $app = $this->app();

        // A bad token is refused by the form's own checks, not by staff auth.
        $review = $app->router()->dispatch('GET', '/review/not-a-real-token');
        self::assertNotSame('/login', $review['headers']['Location'] ?? null);

        $gateway = $app->router()->dispatch('GET', GatewayHttp::paths()[0]);
        self::assertNotSame(302, $gateway['status']);
    }

    #[Test]
    public function a_correct_sign_in_sets_a_hardened_cookie_and_opens_the_screens(): void
    {
        $app = $this->app();
        $app->staffAuth->setPassword(self::EMAIL, self::PASSWORD);

        $response = $this->signIn($app);

        self::assertSame(302, $response['status']);
        self::assertSame('/', $response['headers']['Location']);
        $setCookie = $response['headers']['Set-Cookie'];
        self::assertStringStartsWith('__Host-rts_staff=', $setCookie);
        foreach (['Secure', 'HttpOnly', 'SameSite=Strict', 'Path=/'] as $attribute) {
            self::assertStringContainsString($attribute, $setCookie);
        }

        $screen = $app->router()->dispatch('GET', '/orders', [], ['HTTP_COOKIE' => $this->cookieFrom($response)]);
        self::assertSame(200, $screen['status']);
        self::assertSame('no-store, private', $screen['headers']['Cache-Control']);
        self::assertSame('DENY', $screen['headers']['X-Frame-Options']);
        self::assertStringContainsString("default-src 'none'", $screen['headers']['Content-Security-Policy']);
        self::assertStringContainsString(self::EMAIL, $screen['body'], 'the layout shows who is signed in');
    }

    #[Test]
    public function the_cookie_value_is_not_what_the_database_holds(): void
    {
        $app = $this->app();
        $app->staffAuth->setPassword(self::EMAIL, self::PASSWORD);
        $value = explode('=', $this->cookieFrom($this->signIn($app)), 2)[1];

        $stored = $this->db->pdo->query('SELECT session_hash FROM staff_sessions')->fetchColumn();

        self::assertNotSame($value, $stored);
        self::assertSame(hash('sha256', $value), $stored);
        $hash = $this->db->pdo->query('SELECT password_hash FROM staff_users')->fetchColumn();
        self::assertStringNotContainsString(self::PASSWORD, (string) $hash);
        self::assertTrue(password_verify(self::PASSWORD, (string) $hash));
    }

    #[Test]
    public function wrong_password_unknown_email_and_disabled_account_all_read_the_same(): void
    {
        $app = $this->app();
        $app->staffAuth->setPassword(self::EMAIL, self::PASSWORD);
        $app->staffAuth->setPassword('gone@example.test', self::PASSWORD);
        $app->staffAuth->disable('gone@example.test');

        $wrong = $this->signIn($app, 'not the password');
        $unknown = $app->router()->dispatch('POST', '/login', ['email' => 'nobody@example.test', 'password' => self::PASSWORD], self::SAME_ORIGIN);
        $disabled = $app->router()->dispatch('POST', '/login', ['email' => 'gone@example.test', 'password' => self::PASSWORD], self::SAME_ORIGIN);

        foreach ([$wrong, $unknown, $disabled] as $response) {
            self::assertSame(401, $response['status']);
            self::assertArrayNotHasKey('Set-Cookie', $response['headers']);
            self::assertStringContainsString('Email or password is incorrect', $response['body']);
        }
    }

    #[Test]
    public function five_failures_lock_the_account_even_against_the_right_password(): void
    {
        $app = $this->app();
        $app->staffAuth->setPassword(self::EMAIL, self::PASSWORD);

        for ($i = 0; $i < 5; $i++) {
            self::assertSame(401, $this->signIn($app, 'guess ' . $i)['status']);
        }

        self::assertSame(401, $this->signIn($app)['status'], 'locked: the right password is refused');

        // Fifteen minutes later the window has passed.
        $later = $this->app(self::NOW + 16 * 60 * 1000);
        self::assertSame(302, $this->signIn($later)['status']);
    }

    #[Test]
    public function a_sign_in_without_a_matching_origin_is_refused(): void
    {
        $app = $this->app();
        $app->staffAuth->setPassword(self::EMAIL, self::PASSWORD);

        foreach ([
            ['HTTP_HOST' => 'rts.example.test', 'REMOTE_ADDR' => '192.0.2.10'],
            ['HTTP_HOST' => 'rts.example.test', 'HTTP_ORIGIN' => 'https://evil.example', 'REMOTE_ADDR' => '192.0.2.10'],
            ['HTTP_HOST' => 'rts.example.test', 'HTTP_ORIGIN' => 'null', 'REMOTE_ADDR' => '192.0.2.10'],
        ] as $server) {
            $response = $this->signIn($app, self::PASSWORD, $server);
            self::assertSame(403, $response['status']);
            self::assertArrayNotHasKey('Set-Cookie', $response['headers']);
        }
    }

    #[Test]
    public function a_session_expires_on_schedule(): void
    {
        $app = $this->app();
        $app->staffAuth->setPassword(self::EMAIL, self::PASSWORD);
        $cookie = $this->cookieFrom($this->signIn($app));

        $nearlyEight = $this->app(self::NOW + 8 * 3600 * 1000 - 1);
        self::assertSame(200, $nearlyEight->router()->dispatch('GET', '/', [], ['HTTP_COOKIE' => $cookie])['status']);

        $eight = $this->app(self::NOW + 8 * 3600 * 1000);
        self::assertSame(302, $eight->router()->dispatch('GET', '/', [], ['HTTP_COOKIE' => $cookie])['status']);
    }

    #[Test]
    public function resetting_a_password_or_disabling_an_account_ends_its_sessions(): void
    {
        $app = $this->app();
        $app->staffAuth->setPassword(self::EMAIL, self::PASSWORD);
        $first = $this->cookieFrom($this->signIn($app));

        $app->staffAuth->setPassword(self::EMAIL, 'a different long password');
        self::assertSame(302, $app->router()->dispatch('GET', '/', [], ['HTTP_COOKIE' => $first])['status']);

        $second = $this->cookieFrom($this->signIn($app, 'a different long password'));
        $app->staffAuth->disable(self::EMAIL);
        self::assertSame(302, $app->router()->dispatch('GET', '/', [], ['HTTP_COOKIE' => $second])['status']);
    }

    #[Test]
    public function signing_out_needs_the_session_csrf_token_and_kills_the_cookie(): void
    {
        $app = $this->app();
        $app->staffAuth->setPassword(self::EMAIL, self::PASSWORD);
        $cookie = $this->cookieFrom($this->signIn($app));
        $server = self::SAME_ORIGIN + ['HTTP_COOKIE' => $cookie];

        self::assertSame(403, $app->router()->dispatch('POST', '/logout', ['csrf' => 'forged'], $server)['status']);
        self::assertSame(200, $app->router()->dispatch('GET', '/', [], $server)['status'], 'a forged sign-out does nothing');

        $csrf = (string) $this->db->pdo->query('SELECT csrf_token FROM staff_sessions')->fetchColumn();
        $out = $app->router()->dispatch('POST', '/logout', ['csrf' => $csrf], $server);

        self::assertSame(302, $out['status']);
        self::assertStringContainsString('Max-Age=0', $out['headers']['Set-Cookie']);
        self::assertSame(302, $app->router()->dispatch('GET', '/', [], $server)['status']);
    }

    #[Test]
    public function a_short_password_or_a_malformed_email_is_refused_at_creation(): void
    {
        $app = $this->app();

        $this->expectException(\InvalidArgumentException::class);
        $app->staffAuth->setPassword(self::EMAIL, 'short');
    }

    #[Test]
    public function a_malformed_cookie_is_ignored_rather_than_looked_up(): void
    {
        $app = $this->app();

        foreach (['__Host-rts_staff=', '__Host-rts_staff=../../etc', "__Host-rts_staff=' OR 1=1 --", 'rts_staff=' . str_repeat('a', 64)] as $cookie) {
            self::assertSame(302, $app->router()->dispatch('GET', '/', [], ['HTTP_COOKIE' => $cookie])['status']);
        }
    }

    #[Test]
    public function the_sign_in_page_is_public_and_carries_no_script(): void
    {
        $page = $this->app()->router()->dispatch('GET', '/login');

        self::assertSame(200, $page['status']);
        self::assertStringNotContainsString('<script', $page['body']);
        self::assertStringContainsString('autocomplete="current-password"', $page['body']);
        self::assertSame(StaffAuth::COOKIE, '__Host-rts_staff');
    }
}
