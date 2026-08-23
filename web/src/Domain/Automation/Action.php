<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/**
 * One configured action: a type and its parameters, both inert data.
 */
final readonly class Action
{
    /** @param array<string,mixed> $parameters */
    public function __construct(
        public ?ActionType $type,
        public array $parameters = [],
        public string $rawType = '',
    ) {
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $raw = (string) ($data['type'] ?? '');

        return new self(
            ActionType::parse($raw),
            is_array($data['parameters'] ?? null) ? $data['parameters'] : [],
            $raw,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type?->value ?? $this->rawType,
            'parameters' => $this->parameters,
        ];
    }

    public function parameter(string $name, mixed $default = null): mixed
    {
        return $this->parameters[$name] ?? $default;
    }

    public function describe(): string
    {
        return ($this->type?->value ?? $this->rawType)
            . ($this->parameters === [] ? '' : ' ' . json_encode($this->parameters));
    }
}
