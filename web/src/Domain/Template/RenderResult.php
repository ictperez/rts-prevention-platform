<?php

declare(strict_types=1);

namespace Rts\Domain\Template;

/**
 * What a render produced, or why it refused.
 *
 * A refusal is a value, not an exception, because the caller has to record it
 * either way: a message that could not be rendered is an operational fact
 * worth seeing, not a crash to swallow.
 */
final readonly class RenderResult
{
    private function __construct(
        public bool $ok,
        public string $body,
        public ?SegmentCount $segments,
        public string $templateId,
        public int $templateVersion,
        public ExpectedReplyContext $expectedReplyContext,
        public string $failureReason,
        /** @var list<string> */
        public array $missingVariables,
    ) {
    }

    public static function rendered(
        string $body,
        SegmentCount $segments,
        SmsTemplate $template,
    ): self {
        return new self(
            true,
            $body,
            $segments,
            $template->templateId,
            $template->version,
            $template->expectedReplyContext,
            '',
            [],
        );
    }

    /** @param list<string> $missing */
    public static function failed(SmsTemplate $template, string $reason, array $missing = []): self
    {
        return new self(
            false,
            '',
            null,
            $template->templateId,
            $template->version,
            $template->expectedReplyContext,
            $reason,
            $missing,
        );
    }
}
