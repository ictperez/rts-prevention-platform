<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Pancake;

/**
 * A Pancake call that did not produce a usable answer.
 *
 * The message is safe to show and log: it names the HTTP status and Pancake's
 * `error_code`, never the URL (which carries the API key) and never the body.
 */
final class PancakeApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        public readonly ?int $pancakeErrorCode = null,
    ) {
        parent::__construct($message);
    }

    /** 429 and 5xx are worth trying again later; any other refusal is not. */
    public function isRetryable(): bool
    {
        return $this->httpStatus === 0 || $this->httpStatus === 429 || $this->httpStatus >= 500;
    }
}
