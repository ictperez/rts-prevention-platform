<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Change\AuditResult;
use Rts\Domain\Change\OrderChangeAudit;
use Rts\Domain\Change\OrderChangeRequest;

/** What an attempt to apply a change did, and what it wrote to the audit. */
final readonly class ChangeApplicationResult
{
    public function __construct(
        public bool $applied,
        public AuditResult $result,
        public ?OrderChangeRequest $request = null,
        public ?OrderChangeAudit $audit = null,
        public string $detail = '',
    ) {
    }

    public static function refused(string $detail): self
    {
        return new self(false, AuditResult::FAILED, null, null, $detail);
    }
}
