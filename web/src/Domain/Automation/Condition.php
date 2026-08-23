<?php

declare(strict_types=1);

namespace Rts\Domain\Automation;

/**
 * One structured predicate (CLAUDE.md §8.5).
 *
 *     { "field": "order.total_amount", "op": "gte", "value": 3000 }
 *
 * Three inert values. Nothing here is executed, interpreted as an expression,
 * or turned into a callable.
 */
final readonly class Condition
{
    public function __construct(
        public string $field,
        public ?ConditionOperator $operator,
        public mixed $value,
        /** Preserved when the operator was unrecognised, so the log can say so. */
        public string $rawOperator = '',
    ) {
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $raw = (string) ($data['op'] ?? '');

        return new self(
            (string) ($data['field'] ?? ''),
            ConditionOperator::parse($raw),
            $data['value'] ?? null,
            $raw,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'op' => $this->operator?->value ?? $this->rawOperator,
            'value' => $this->value,
        ];
    }

    public function describe(): string
    {
        return sprintf(
            '%s %s %s',
            $this->field,
            $this->operator?->value ?? $this->rawOperator,
            self::format($this->value),
        );
    }

    /**
     * Renders a comparison value for an operator to read.
     *
     * Booleans and null get their names rather than PHP's string casts: an
     * operator auditing why a message was or was not sent must be able to tell
     * `eq false` from `eq ''`, and `(string) false` is the empty string.
     */
    public static function format(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            $value === true => 'true',
            $value === false => 'false',
            is_array($value) => '[' . implode('|', array_map(self::format(...), $value)) . ']',
            is_string($value) => '"' . $value . '"',
            default => (string) $value,
        };
    }
}
