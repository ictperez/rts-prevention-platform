<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * What the transport should send back.
 *
 * A status and a JSON-encodable body, and nothing about HTTP. That is what
 * makes the same logic testable directly and over a socket - and what let the
 * Kotlin bootstrap's tests be reproduced here without a web server.
 */
final readonly class ApiResult
{
    /** @param array<string,mixed> $body */
    public function __construct(
        public int $status,
        public array $body,
    ) {
    }

    public static function ok(array $body): self
    {
        return new self(200, $body);
    }

    /**
     * The uniform error envelope (contract §3).
     *
     * Generic to unauthenticated callers, never leaking internal state. The
     * correlation id is echoed **only when the caller sent one**, matching the
     * Kotlin: inventing one would put a value in the device's audit trail that
     * the device never issued.
     */
    public static function error(
        int $status,
        ApiErrorCode $code,
        string $message,
        ?RequestHeaders $headers = null,
    ): self {
        $error = [
            'code' => $code->value,
            'message' => $message,
            'retryable' => $code->isRetryable(),
        ];

        if ($headers?->correlationId !== null) {
            $error['correlation_id'] = $headers->correlationId;
        }

        return new self($status, ['error' => $error]);
    }

    public function encode(): string
    {
        return json_encode($this->body, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    public function errorCode(): ?string
    {
        $code = $this->body['error']['code'] ?? null;

        return is_string($code) ? $code : null;
    }
}
