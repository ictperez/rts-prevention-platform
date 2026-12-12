<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Gateway\RequestHeaders;

final class RequestHeadersTest extends TestCase
{
    #[Test]
    public function reads_the_bearer_token_from_the_authorization_header(): void
    {
        $h = RequestHeaders::fromServer(['HTTP_AUTHORIZATION' => 'Bearer tok_a']);

        self::assertSame('tok_a', $h->bearerToken);
    }

    #[Test]
    public function falls_back_to_the_copy_htaccess_makes_on_cgi_hosts(): void
    {
        // Apache/LiteSpeed under CGI drop Authorization; public/.htaccess copies it into
        // the environment, and after the rewrite PHP sees it with a REDIRECT_ prefix.
        $h = RequestHeaders::fromServer(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer tok_b']);

        self::assertSame('tok_b', $h->bearerToken);
    }

    #[Test]
    public function the_real_header_wins_over_the_copy(): void
    {
        $h = RequestHeaders::fromServer([
            'HTTP_AUTHORIZATION' => 'Bearer tok_real',
            'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer tok_copy',
        ]);

        self::assertSame('tok_real', $h->bearerToken);
    }

    #[Test]
    public function no_header_means_no_token(): void
    {
        self::assertNull(RequestHeaders::fromServer([])->bearerToken);
        self::assertNull(RequestHeaders::fromServer(['REDIRECT_HTTP_AUTHORIZATION' => 'Basic abc'])->bearerToken);
    }
}
