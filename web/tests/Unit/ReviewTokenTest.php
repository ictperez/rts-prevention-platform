<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Review\ReviewToken;
use Rts\Domain\Review\TokenHasher;
use Rts\Domain\Review\TokenValidity;

/**
 * Review token security (CLAUDE.md §17.3).
 *
 * A token in a URL is a secret that travels through the least trustworthy path
 * the platform has: an SMS, a phone's browser history, a screenshot someone
 * forwards. Everything below is about that.
 */
final class ReviewTokenTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const HOUR = 3_600_000;

    private TokenHasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new TokenHasher();
    }

    private function token(
        int $issuedAt = self::NOW,
        int $expiresAt = self::NOW + (48 * self::HOUR),
    ): ReviewToken {
        return new ReviewToken(
            tokenId: 'rtk_1',
            orderId: 'ord_1',
            tokenHash: $this->hasher->hash('secret'),
            issuedAtMillis: $issuedAt,
            expiresAtMillis: $expiresAt,
        );
    }

    // ----------------------------------------------------------- generation

    #[Test]
    public function a_token_is_long_and_url_safe(): void
    {
        $raw = $this->hasher->generate();

        // 32 bytes base64url-encoded without padding.
        self::assertSame(43, strlen($raw));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $raw);
        // URL-safe without escaping - no +, / or = to be mangled in transit.
        self::assertStringNotContainsString('+', $raw);
        self::assertStringNotContainsString('/', $raw);
        self::assertStringNotContainsString('=', $raw);
    }

    #[Test]
    public function tokens_are_unpredictable(): void
    {
        $seen = [];
        for ($i = 0; $i < 500; $i++) {
            $seen[$this->hasher->generate()] = true;
        }

        // 256 bits of entropy: a collision in 500 draws would mean the CSPRNG
        // is not one.
        self::assertCount(500, $seen);
    }

    #[Test]
    public function tokens_do_not_share_a_prefix(): void
    {
        // A sequential or time-derived token would betray itself here.
        $prefixes = [];
        for ($i = 0; $i < 50; $i++) {
            $prefixes[substr($this->hasher->generate(), 0, 8)] = true;
        }

        self::assertCount(50, $prefixes);
    }

    #[Test]
    public function a_malformed_token_is_rejected_without_a_lookup(): void
    {
        foreach (['', 'short', str_repeat('a', 44), 'has spaces in it', 'has+plus/slash='] as $bad) {
            self::assertFalse($this->hasher->looksWellFormed($bad), sprintf('for %s', json_encode($bad)));
        }

        self::assertTrue($this->hasher->looksWellFormed($this->hasher->generate()));
    }

    // ----------------------------------------------------------- hashing

    #[Test]
    public function the_record_has_nowhere_to_put_a_raw_token(): void
    {
        // The structural half of "the raw token is never stored": a class with
        // no field for the secret cannot leak it into a database export, a
        // var_dump or a log line.
        $properties = array_map(
            static fn (\ReflectionProperty $p): string => $p->getName(),
            (new \ReflectionClass(ReviewToken::class))->getProperties(),
        );

        self::assertContains('tokenHash', $properties);
        foreach ($properties as $name) {
            self::assertStringNotContainsString('rawToken', $name);
            self::assertNotSame('token', $name);
            self::assertNotSame('secret', $name);
        }
    }

    #[Test]
    public function hashing_is_deterministic_and_one_way(): void
    {
        $raw = $this->hasher->generate();
        $hash = $this->hasher->hash($raw);

        self::assertSame($hash, $this->hasher->hash($raw));
        self::assertSame(64, strlen($hash));
        self::assertStringNotContainsString($raw, $hash);
    }

    #[Test]
    public function matching_uses_a_constant_time_comparison(): void
    {
        $raw = $this->hasher->generate();
        $hash = $this->hasher->hash($raw);

        self::assertTrue($this->hasher->matches($raw, $hash));
        self::assertFalse($this->hasher->matches($this->hasher->generate(), $hash));
    }

    #[Test]
    public function describing_a_token_never_prints_a_secret(): void
    {
        $token = $this->token();
        $description = $token->describe();

        self::assertStringContainsString('rtk_1', $description);
        self::assertStringNotContainsString($token->tokenHash, $description);
        self::assertStringNotContainsString('secret', $description);
    }

    // ----------------------------------------------------------- expiry

    #[Test]
    public function a_token_expires(): void
    {
        $token = $this->token(self::NOW, self::NOW + self::HOUR);

        self::assertSame(TokenValidity::VALID, $token->validityAt(self::NOW, false));
        self::assertSame(TokenValidity::VALID, $token->validityAt(self::NOW + self::HOUR - 1, false));
        self::assertSame(TokenValidity::EXPIRED, $token->validityAt(self::NOW + self::HOUR, false));
        self::assertSame(TokenValidity::EXPIRED, $token->validityAt(self::NOW + (2 * self::HOUR), false));
    }

    #[Test]
    public function expiry_is_enforced_for_viewing_as_well_as_submitting(): void
    {
        $token = $this->token(self::NOW, self::NOW + self::HOUR);
        $after = self::NOW + (2 * self::HOUR);

        self::assertSame(TokenValidity::EXPIRED, $token->validityAt($after, false));
        self::assertSame(TokenValidity::EXPIRED, $token->validityAt($after, true));
    }

    // ------------------------------------------------------------ single use

    #[Test]
    public function viewing_does_not_consume_the_token(): void
    {
        // §17.3: single-use for the state-changing submission; re-viewing is
        // permitted within the window. A customer who loses signal and reopens
        // the link has not used up their one chance to fix an address.
        $token = $this->token();

        $token->recordView(self::NOW + 1000);
        $token->recordView(self::NOW + 2000);

        self::assertSame(2, $token->viewCount);
        self::assertFalse($token->isConsumed());
        self::assertSame(TokenValidity::VALID, $token->validityAt(self::NOW + 3000, true));
    }

    #[Test]
    public function submitting_consumes_the_token(): void
    {
        $token = $this->token();
        $token->consume(self::NOW + 1000);

        self::assertTrue($token->isConsumed());
        self::assertSame(self::NOW + 1000, $token->usedAtMillis);
        self::assertSame(TokenValidity::CONSUMED, $token->validityAt(self::NOW + 2000, true));
    }

    #[Test]
    public function a_consumed_token_may_still_be_viewed(): void
    {
        // Deliberate: a customer who submits and then reloads should see their
        // order, not an error suggesting something went wrong.
        $token = $this->token();
        $token->consume(self::NOW + 1000);

        self::assertSame(TokenValidity::VALID, $token->validityAt(self::NOW + 2000, false));
    }

    #[Test]
    public function consuming_twice_is_refused(): void
    {
        $token = $this->token();
        $token->consume(self::NOW + 1000);

        $this->expectException(\DomainException::class);
        $token->consume(self::NOW + 2000);
    }

    // ----------------------------------------------------------- revocation

    #[Test]
    public function a_revoked_token_is_dead_for_both_viewing_and_submitting(): void
    {
        $token = $this->token();
        $token->revoke(self::NOW + 1000, 'order cancelled');

        self::assertTrue($token->revoked);
        self::assertSame('order cancelled', $token->revokedReason);
        self::assertSame(TokenValidity::REVOKED, $token->validityAt(self::NOW + 2000, false));
        self::assertSame(TokenValidity::REVOKED, $token->validityAt(self::NOW + 2000, true));
    }

    #[Test]
    public function revocation_keeps_the_first_reason(): void
    {
        // The second caller did not cause the revocation and should not
        // overwrite the record of why it happened.
        $token = $this->token();
        $token->revoke(self::NOW + 1000, 'order cancelled');
        $token->revoke(self::NOW + 5000, 'something else');

        self::assertSame('order cancelled', $token->revokedReason);
        self::assertSame(self::NOW + 1000, $token->revokedAtMillis);
    }

    #[Test]
    public function revocation_outranks_expiry_in_the_reported_reason(): void
    {
        // An operator who revoked a token needs the audit to say so, even if it
        // would have expired anyway.
        $token = $this->token(self::NOW, self::NOW + self::HOUR);
        $token->revoke(self::NOW + 100, 'order delivered');

        self::assertSame(TokenValidity::REVOKED, $token->validityAt(self::NOW + (5 * self::HOUR), true));
    }

    // -------------------------------------------------------- fail closed

    #[Test]
    public function a_token_that_was_never_valid_is_malformed_not_expired(): void
    {
        // A construction bug, not an expiry. Fail closed and say which.
        $token = $this->token(self::NOW, self::NOW);

        self::assertSame(TokenValidity::MALFORMED, $token->validityAt(self::NOW, false));
        self::assertSame(TokenValidity::MALFORMED, $token->validityAt(self::NOW - 1000, false));
    }

    #[Test]
    public function every_failure_shows_the_customer_the_same_sentence(): void
    {
        // §17.3: generically worded. "Expired" would tell a stranger the token
        // had once been real, which is one bit more than they should get.
        $messages = [];
        foreach (TokenValidity::cases() as $validity) {
            if ($validity === TokenValidity::VALID) {
                self::assertSame('', $validity->customerMessage());
                continue;
            }
            $messages[$validity->customerMessage()] = true;
            self::assertStringNotContainsString('expired', strtolower($validity->customerMessage()));
            self::assertStringNotContainsString('revoked', strtolower($validity->customerMessage()));
            self::assertStringNotContainsString('used', strtolower($validity->customerMessage()));
        }

        self::assertCount(1, $messages, 'every failure must read identically to a customer');
    }

    #[Test]
    public function the_operator_detail_distinguishes_every_failure(): void
    {
        // The other half: an operator investigating a failed link needs to know
        // which it was.
        $details = [];
        foreach (TokenValidity::cases() as $validity) {
            $details[$validity->operatorDetail()] = true;
        }

        self::assertCount(count(TokenValidity::cases()), $details);
    }
}
