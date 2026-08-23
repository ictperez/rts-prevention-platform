<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/** What one action did, or would have done. */
final readonly class ActionResult
{
    public function __construct(
        public string $type,
        public bool $ok,
        public string $detail,
        /** @var array<string,mixed> */
        public array $parameters = [],
    ) {
    }

    public static function ok(Action $action, string $detail): self
    {
        return new self($action->type?->value ?? $action->rawType, true, $detail, $action->parameters);
    }

    public static function failed(Action $action, string $detail): self
    {
        return new self($action->type?->value ?? $action->rawType, false, $detail, $action->parameters);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'ok' => $this->ok,
            'detail' => $this->detail,
            'parameters' => $this->parameters,
        ];
    }
}
