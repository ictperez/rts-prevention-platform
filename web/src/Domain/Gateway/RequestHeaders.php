<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * The headers the contract requires on every request (§1.1).
 *
 * `CloudClient.headers()` sets all five on every call, so this mirrors that
 * exactly. Nothing is inferred: a header the device does not send has no
 * default here.
 */
final readonly class RequestHeaders
{
    public function __construct(
        public ?string $idempotencyKey = null,
        public ?string $correlationId = null,
        public ?string $deviceId = null,
        public ?string $bearerToken = null,
        public ?string $appVersion = null,
    ) {
    }

    /**
     * Reads the headers out of a PHP `$_SERVER` array.
     *
     * @param array<string,mixed> $server
     */
    public static function fromServer(array $server): self
    {
        $header = static function (string $name) use ($server): ?string {
            $value = $server[$name] ?? null;

            return is_string($value) && $value !== '' ? $value : null;
        };

        // Apache and LiteSpeed running PHP as CGI/FastCGI (shared hosting, Hostinger among
        // them) do not pass the Authorization header to PHP. public/.htaccess copies it into
        // an environment variable, which arrives as REDIRECT_HTTP_AUTHORIZATION after the
        // rewrite to index.php. Without this the gateway's token never reached the app.
        $authorization = $header('HTTP_AUTHORIZATION') ?? $header('REDIRECT_HTTP_AUTHORIZATION');
        $bearer = null;
        if ($authorization !== null && str_starts_with($authorization, 'Bearer ')) {
            $candidate = trim(substr($authorization, 7));
            $bearer = $candidate !== '' ? $candidate : null;
        }

        return new self(
            idempotencyKey: $header('HTTP_IDEMPOTENCY_KEY'),
            correlationId: $header('HTTP_X_CORRELATION_ID'),
            deviceId: $header('HTTP_X_DEVICE_ID'),
            bearerToken: $bearer,
            appVersion: $header('HTTP_X_APP_VERSION'),
        );
    }
}
