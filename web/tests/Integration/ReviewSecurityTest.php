<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Gates;
use Rts\Domain\Change\ChangeField;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Review\TokenMint;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;

/**
 * The public surface (CLAUDE.md §17.3, §17.5, §19).
 *
 * The review page is the only part of this platform a stranger can reach, and
 * the token that opens it travels by SMS, through a phone's browser history,
 * and sometimes through a screenshot forwarded to a group chat. These tests
 * assume all of that has happened.
 */
final class ReviewSecurityTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private App $app;
    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        // A fixed clock: the HTTP layer must judge token expiry against the
        // instant the test is about, not against whenever the suite happens to
        // run.
        $this->app = new App(
            $this->db,
            Gates::allClosed(),
            new FakeSmsTransport(self::NOW),
            null,
            \Rts\Application\Clock::fixedAt(self::NOW + self::HOUR),
        );
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', '+639000000101'));
        $this->app->customers->save(new Customer('cus_2', 'Jose Reyes', '+639000000102'));
        $this->order('ord_1', 'cus_1');
        $this->order('ord_2', 'cus_2');
    }

    private function order(string $orderId, string $customerId): void
    {
        $this->app->orders->save(new Order(
            orderId: $orderId,
            customerId: $customerId,
            lifecycleState: LifecycleState::IN_TRANSIT,
            riskLevel: RiskLevel::CRITICAL,
            codAmount: '3400.00',
            currency: 'PHP',
            addressLine: 'Unit 1, 123 Sample Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [['sku' => 'SKU-SECRET-1', 'name' => 'Air fryer', 'qty' => 1, 'unitPrice' => '3400.00']],
            waybillNo: 'WB999888',
            riskScore: 92.5,
        ));
    }

    private function mint(string $orderId = 'ord_1'): TokenMint
    {
        return $this->app->reviewTokenService->mint($orderId, self::NOW, 'corr_sec');
    }

    /** Everything the database holds, as one string. */
    private function wholeDatabase(): string
    {
        $dump = '';
        foreach ($this->db->pdo->query("SELECT name FROM sqlite_master WHERE type='table'") as $table) {
            $name = (string) $table['name'];
            if ($name === 'sqlite_sequence') {
                continue;
            }
            foreach ($this->db->pdo->query('SELECT * FROM ' . $name) as $row) {
                $dump .= json_encode($row);
            }
        }

        return $dump;
    }

    // ------------------------------------------------- the token never persists

    #[Test]
    public function the_raw_token_is_nowhere_in_the_database(): void
    {
        $mint = $this->mint();
        $this->app->review->view($mint->rawToken, self::NOW + self::HOUR);
        $this->app->review->submit($mint->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'San Antonio',
        ], self::NOW + (2 * self::HOUR));

        // Viewed, submitted, change requests created, lifecycle moved, risk
        // rescored - every table this flow touches.
        self::assertStringNotContainsString($mint->rawToken, $this->wholeDatabase());
    }

    #[Test]
    public function only_the_hash_is_stored(): void
    {
        $mint = $this->mint();
        $row = $this->db->pdo->query('SELECT * FROM order_review_tokens')->fetch();

        self::assertSame(hash('sha256', $mint->rawToken), $row['token_hash']);
        self::assertStringNotContainsString($mint->rawToken, json_encode($row));
    }

    #[Test]
    public function the_token_table_has_no_column_a_secret_could_live_in(): void
    {
        $columns = [];
        foreach ($this->db->pdo->query('PRAGMA table_info(order_review_tokens)') as $column) {
            $columns[] = (string) $column['name'];
        }

        self::assertContains('token_hash', $columns);
        self::assertNotContains('token', $columns);
        self::assertNotContains('raw_token', $columns);
        self::assertNotContains('token_value', $columns);
    }

    #[Test]
    public function the_raw_token_does_not_reach_the_automation_run_log(): void
    {
        // CREATE_REVIEW_LINK became executable in this slice. Its result is
        // written to the run log, which is read by operators and exported - so
        // the action reports the token *id*, never the secret.
        $mint = $this->mint();
        $executor = new \Rts\Application\Automation\LiveActionExecutor(
            $this->app->messaging,
            $this->app->tasks,
            $this->app->orders,
            $this->app->reviewTokenService,
        );

        $result = $executor->execute(
            new \Rts\Domain\Automation\Action(\Rts\Domain\Automation\ActionType::CREATE_REVIEW_LINK, []),
            $this->app->orders->find('ord_1'),
            self::NOW,
            'corr',
        );

        self::assertTrue($result->ok);
        self::assertStringNotContainsString($mint->rawToken, $result->detail);
        self::assertMatchesRegularExpression('/review token rtk_[0-9a-f]+ issued/', $result->detail);
    }

    #[Test]
    public function describing_a_token_record_prints_no_secret(): void
    {
        $mint = $this->mint();
        $stored = $this->app->reviewTokens->find($mint->record->tokenId);

        self::assertStringNotContainsString($mint->rawToken, $stored->describe());
        self::assertStringNotContainsString($stored->tokenHash, $stored->describe());
    }

    #[Test]
    public function a_debug_dump_of_the_mint_redacts_the_secret(): void
    {
        // The one object that ever holds a raw token. print_r and var_dump are
        // how secrets reach logs.
        $mint = $this->mint();

        self::assertStringNotContainsString($mint->rawToken, print_r($mint, true));
        self::assertStringContainsString('[redacted]', print_r($mint, true));
    }

    // --------------------------------------------- the page leaks nothing

    private function get(string $path): array
    {
        return $this->app->router()->dispatch('GET', $path);
    }

    /** @param array<string,mixed> $body */
    private function post(string $path, array $body): array
    {
        return $this->app->router()->dispatch('POST', $path, $body);
    }

    #[Test]
    public function the_public_page_shows_no_operator_data(): void
    {
        $body = $this->get('/review/' . $this->mint()->rawToken)['body'];

        foreach ([
            'CRITICAL', '92.5', 'riskScore', 'risk_level',
            'IN_TRANSIT', 'lifecycle', 'WB999888', 'SKU-SECRET-1',
            'cus_1', 'intervention', 'automation',
        ] as $internal) {
            self::assertStringNotContainsString($internal, $body, "leaked: $internal");
        }
    }

    #[Test]
    public function the_public_page_offers_no_route_into_the_operator_screens(): void
    {
        // A stranger with a leaked link must not be handed a menu of the order
        // book. The customer page uses its own layout for exactly this reason.
        $body = $this->get('/review/' . $this->mint()->rawToken)['body'];

        foreach (['/orders', '/customers', '/interventions', '/conversations', '/messages', '/changes', '/safety'] as $route) {
            self::assertStringNotContainsString('href="' . $route . '"', $body, "leaked link: $route");
        }
    }

    #[Test]
    public function the_public_page_shows_the_phone_masked(): void
    {
        $body = $this->get('/review/' . $this->mint()->rawToken)['body'];

        self::assertStringNotContainsString('639000000101', $body);
        self::assertStringContainsString('0101', $body);
    }

    #[Test]
    public function the_public_page_loads_nothing_from_a_third_party(): void
    {
        // §17.5: no third-party scripts, trackers, or fonts loaded from
        // external hosts. Also no scripts at all - the form works without.
        $body = $this->get('/review/' . $this->mint()->rawToken)['body'];

        self::assertStringNotContainsString('<script', $body);
        self::assertStringNotContainsString('http://', $body);
        self::assertStringNotContainsString('https://', $body);
    }

    #[Test]
    public function the_public_page_sends_a_no_referrer_policy(): void
    {
        // The token is in the URL, so a referrer header would hand it to any
        // host the page reaches.
        $headers = $this->get('/review/' . $this->mint()->rawToken)['headers'];

        self::assertSame('no-referrer', $headers['Referrer-Policy']);
        self::assertStringContainsString('noindex', $headers['X-Robots-Tag']);
        self::assertStringContainsString('no-store', $headers['Cache-Control']);
        self::assertStringContainsString("default-src 'none'", $headers['Content-Security-Policy']);
    }

    #[Test]
    public function customer_input_is_escaped_when_echoed_back(): void
    {
        $mint = $this->mint();
        $response = $this->post('/review/' . $mint->rawToken, [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::CONTACT_NUMBER->value => 'not a number',
            ChangeField::BARANGAY->value => '<script>alert(1)</script>',
        ]);

        self::assertSame(422, $response['status']);
        self::assertStringNotContainsString('<script>alert(1)</script>', $response['body']);
        self::assertStringContainsString('&lt;script&gt;', $response['body']);
    }

    // ---------------------------------------------------------- fail closed

    #[Test]
    public function every_bad_token_gets_the_same_404_and_the_same_sentence(): void
    {
        $expired = $this->mint();
        $revoked = $this->mint();
        $this->app->reviewTokenService->revokeForOrder('ord_1', self::NOW, 'done');

        $bodies = [];
        $statuses = [];

        foreach ([
            'garbage',
            str_repeat('A', 43),
            'not-a-real-token-but-the-right-length-xxxxxx',
            $expired->rawToken,
            $revoked->rawToken,
        ] as $token) {
            $response = $this->get('/review/' . $token);
            $statuses[] = $response['status'];
            $bodies[$response['body']] = true;
        }

        self::assertSame([404, 404, 404, 404, 404], $statuses);
        self::assertCount(1, $bodies, 'every failure must render identically');
    }

    #[Test]
    public function a_denied_page_names_no_order_and_no_reason(): void
    {
        $mint = $this->mint('ord_1');
        $this->app->reviewTokenService->revokeForOrder('ord_1', self::NOW, 'done');
        $body = $this->get('/review/' . $mint->rawToken)['body'];

        self::assertStringNotContainsString('ord_1', $body);
        self::assertStringNotContainsString('Maria', $body);
        foreach (['expired', 'revoked', 'consumed', 'used'] as $reason) {
            self::assertStringNotContainsString($reason, strtolower($body));
        }
    }

    #[Test]
    public function a_post_with_a_bad_token_changes_nothing(): void
    {
        $response = $this->post('/review/' . str_repeat('Z', 43), [
            'action' => 'CORRECTION_REQUESTED',
            ChangeField::BARANGAY->value => 'Somewhere',
        ]);

        self::assertSame(404, $response['status']);
        self::assertSame([], $this->app->changeRequests->forOrder('ord_1'));
        self::assertSame([], $this->app->reviewSubmissions->forOrder('ord_1'));
    }

    #[Test]
    public function a_token_for_one_order_cannot_read_another(): void
    {
        $body = $this->get('/review/' . $this->mint('ord_1')->rawToken)['body'];

        self::assertStringContainsString('ord_1', $body);
        self::assertStringNotContainsString('ord_2', $body);
        self::assertStringNotContainsString('Jose Reyes', $body);
    }

    #[Test]
    public function a_token_whose_order_vanished_fails_closed(): void
    {
        $mint = $this->mint('ord_1');
        $this->db->pdo->exec("DELETE FROM orders WHERE order_id = 'ord_1'");

        $outcome = $this->app->review->view($mint->rawToken, self::NOW + self::HOUR);

        self::assertFalse($outcome->accessGranted);
        self::assertSame(\Rts\Domain\Review\TokenValidity::MALFORMED, $outcome->validity);
        self::assertNull($outcome->view);
    }

    #[Test]
    public function excessive_views_stop_the_token(): void
    {
        // §17.3 wants the endpoint rate-limited per token. A customer with a
        // flaky connection reloads a handful of times; forty is farming.
        $mint = $this->mint();

        for ($i = 0; $i < 40; $i++) {
            self::assertTrue(
                $this->app->review->view($mint->rawToken, self::NOW + $i)->accessGranted,
                "view $i should be allowed",
            );
        }

        $outcome = $this->app->review->view($mint->rawToken, self::NOW + 100);
        self::assertFalse($outcome->accessGranted);
        self::assertSame(\Rts\Domain\Review\TokenValidity::RATE_LIMITED, $outcome->validity);
    }
}
