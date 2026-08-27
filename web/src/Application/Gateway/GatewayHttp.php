<?php

declare(strict_types=1);

namespace Rts\Application\Gateway;

use Rts\Application\Clock;
use Rts\Domain\Gateway\ApiErrorCode;
use Rts\Domain\Gateway\ApiResult;
use Rts\Domain\Gateway\RequestHeaders;
use Rts\Domain\Repository\GatewayRepository;

/**
 * The HTTP envelope around {@see GatewayApi} (contract §1, §3, §11.5).
 *
 * A port of `cloud/.../http/HttpApi.kt`'s `handle()`, minus the socket: the RTS
 * application already has a router and a front controller, so this is the part
 * that was actually protocol and not plumbing.
 *
 * Three things happen here and nowhere else:
 *
 *  1. **Method check.** Only POST. A GET on a command endpoint is 405, not a
 *     silent success.
 *  2. **Idempotency (§11.5).** Every non-GET carries an `Idempotency-Key`.
 *     Enforced rather than assumed, so a client that stops sending one is
 *     caught here and not by a duplicated side effect later. A replay returns
 *     the original outcome; the same key on a different endpoint is a 409.
 *  3. **Body size and parse.** Bounded, and unparseable JSON is refused rather
 *     than treated as an empty object - `{}` and "the client sent garbage" are
 *     different facts.
 *
 * ### TLS
 *
 * There is none here, deliberately. The contract requires HTTPS with a
 * publicly trusted certificate and the device pins it; termination happens in
 * front of this application, and a second TLS layer behind the first would be
 * terminating a certificate the device never sees.
 */
final class GatewayHttp
{
    /** Contract §1: max body 256 KB. */
    public const MAX_BODY_BYTES = 256 * 1024;

    public function __construct(
        private readonly GatewayApi $api,
        private readonly GatewayRepository $gateway,
        private readonly Clock $clock,
        private readonly int $maxBodyBytes = self::MAX_BODY_BYTES,
    ) {
    }

    /**
     * Handles one gateway request end to end.
     *
     * @param array<string,mixed> $server request metadata, for the headers
     * @return array{status:int,body:string,headers:array<string,string>}
     */
    public function handle(string $method, string $path, string $rawBody, array $server): array
    {
        $headers = RequestHeaders::fromServer($server);

        if ($method !== 'POST') {
            return $this->respond(
                ApiResult::error(405, ApiErrorCode::INVALID_REQUEST, 'method not allowed', $headers),
            );
        }

        // §11.5. A key that is absent, empty or absurdly long is not a key.
        $key = $headers->idempotencyKey;
        if ($key === null || strlen($key) < 1 || strlen($key) > 200) {
            return $this->respond(
                ApiResult::error(400, ApiErrorCode::INVALID_REQUEST, 'Idempotency-Key required', $headers),
            );
        }

        $previous = $this->gateway->findIdempotent($key);
        if ($previous !== null) {
            if ($previous['path'] !== $path) {
                // The same key against a different endpoint is a client bug,
                // and replaying the other endpoint's answer would be worse.
                return $this->respond(ApiResult::error(
                    409,
                    ApiErrorCode::IDEMPOTENCY_CONFLICT,
                    'key already used on another endpoint',
                    $headers,
                ));
            }

            // Replay: the original outcome, byte for byte, with no side effect
            // repeated.
            return $this->raw($previous['status'], $previous['body']);
        }

        if (strlen($rawBody) > $this->maxBodyBytes) {
            return $this->respond(
                ApiResult::error(413, ApiErrorCode::PAYLOAD_TOO_LARGE, 'body too large', $headers),
            );
        }

        $body = $this->decode($rawBody);

        $result = match ($path) {
            GatewayApi::PATH_ENROL => $this->api->enrol($body, $headers),
            GatewayApi::PATH_CHALLENGE => $this->api->challenge($body, $headers),
            GatewayApi::PATH_TOKEN => $this->api->token($body, $headers),
            GatewayApi::PATH_HEARTBEAT => $this->api->heartbeat($body, $headers),
            default => ApiResult::error(404, ApiErrorCode::NOT_FOUND, 'unknown endpoint', $headers),
        };

        $serialized = $result->encode();
        $this->gateway->saveIdempotent($key, $path, $result->status, $serialized, $this->clock->now());

        return $this->raw($result->status, $serialized);
    }

    /**
     * Decodes the body, or null.
     *
     * Null means "unparseable or not an object", and the endpoints treat that
     * as a 400. Returning `[]` instead would make a garbage body
     * indistinguishable from `{}`, and the device would get a field-missing
     * error for a request that never parsed.
     *
     * @return array<string,mixed>|null
     */
    private function decode(string $rawBody): ?array
    {
        if ($rawBody === '') {
            return null;
        }

        try {
            $decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
    }

    /** @return array{status:int,body:string,headers:array<string,string>} */
    private function respond(ApiResult $result): array
    {
        return $this->raw($result->status, $result->encode());
    }

    /** @return array{status:int,body:string,headers:array<string,string>} */
    private function raw(int $status, string $body): array
    {
        return [
            'status' => $status,
            'body' => $body,
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
        ];
    }
}
