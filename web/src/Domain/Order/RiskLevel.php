<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * RTS risk, as an overlay on the lifecycle (CLAUDE.md §10.4).
 *
 * Thresholds are configuration, not code: see RiskWeights. What is fixed here
 * is only the ordering, because "did risk increase" has to mean something
 * stable.
 */
enum RiskLevel: string
{
    case NONE = 'NONE';
    case LOW = 'LOW';
    case MEDIUM = 'MEDIUM';
    case HIGH = 'HIGH';
    case CRITICAL = 'CRITICAL';

    public function rank(): int
    {
        return match ($this) {
            self::NONE => 0,
            self::LOW => 1,
            self::MEDIUM => 2,
            self::HIGH => 3,
            self::CRITICAL => 4,
        };
    }

    /** MEDIUM is where the platform starts acting rather than watching. */
    public function warrantsIntervention(): bool
    {
        return $this->rank() >= self::MEDIUM->rank();
    }

    public function isHigherThan(self $other): bool
    {
        return $this->rank() > $other->rank();
    }

    public static function parse(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::NONE;
    }
}
