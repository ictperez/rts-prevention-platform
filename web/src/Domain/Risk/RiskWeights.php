<?php

declare(strict_types=1);

namespace Rts\Domain\Risk;

use Rts\Domain\Order\RiskLevel;

/**
 * Weights and thresholds - **configuration, not code** (CLAUDE.md §10.2).
 *
 * > The values below are the PROPOSED PLACEHOLDERS from §10.3. They are NOT
 * > calibrated. They mean nothing until they have been tuned against real
 * > outcome data, and no report should describe a score produced by them as a
 * > measurement.
 *
 * The model version travels with every score, so a score computed today stays
 * explainable after the weights are retuned.
 */
final readonly class RiskWeights
{
    /**
     * The weight a signal carries when it is Critical.
     *
     * Above the CRITICAL threshold, not on it, for the reason spelled out
     * beside the Critical weights below: a weight equal to its threshold cannot
     * survive decay, and a signal §10.3 calls Critical would present as High
     * for all but the instant it was observed.
     */
    public const CRITICAL_WEIGHT = 100.0;

    public const MODEL_VERSION = 'placeholder-2026-08-23';

    /**
     * @param array<string,float> $weights reason code => points
     * @param array<string,float> $thresholds level => minimum score
     * @param float $halfLifeDays how fast a signal's weight decays
     */
    public function __construct(
        public array $weights,
        public array $thresholds,
        public float $halfLifeDays = 14.0,
        public string $modelVersion = self::MODEL_VERSION,
    ) {
    }

    public static function placeholder(): self
    {
        return new self(
            weights: [
                // Low - present but weak on its own. Deliberately low, because
                // most orders are never confirmed and flagging all of them
                // would flag nothing.
                ReasonCode::NOT_CONFIRMED->value => 5.0,

                // Medium
                ReasonCode::ACTIVE_REVIEW_UNANSWERED->value => 20.0,
                ReasonCode::NO_RESPONSE_TO_CRITICAL->value => 20.0,
                ReasonCode::RECIPIENT_CORRECTION_PENDING->value => 30.0,
                ReasonCode::COMMS_INDICATE_DIFFICULTY->value => 30.0,
                // Everything is there but a rider may not find the door.
                // MEDIUM with the unconfirmed-order signal: worth a
                // confirmation text, not an alarm.
                ReasonCode::ADDRESS_UNCLEAR->value => 25.0,

                // High
                ReasonCode::INVALID_PHONE->value => 45.0,
                ReasonCode::INCOMPLETE_ADDRESS->value => 45.0,
                ReasonCode::CONTACT_CORRECTION_PENDING->value => 40.0,
                ReasonCode::CUSTOMER_UNAVAILABLE->value => 45.0,
                ReasonCode::DELIVERY_FAILED_ONCE->value => 45.0,

                // Critical - near-certain RTS if nothing changes.
                //
                // These sit ABOVE the CRITICAL threshold rather than exactly on
                // it. A weight equal to its threshold cannot survive decay: two
                // hours of ageing drops it below, and a signal the
                // specification calls Critical would present as High for all
                // but the instant it was observed.
                ReasonCode::CANCELLATION_REQUESTED->value => 100.0,
                ReasonCode::DID_NOT_ORDER->value => 100.0,
                ReasonCode::DELIVERY_FAILED_REPEAT->value => 100.0,
                // Critical only once dispatched; the scorer applies that rule.
                ReasonCode::ADDRESS_CORRECTION_PENDING->value => 40.0,
            ],
            thresholds: [
                RiskLevel::LOW->value => 1.0,
                RiskLevel::MEDIUM->value => 20.0,
                RiskLevel::HIGH->value => 45.0,
                RiskLevel::CRITICAL->value => 80.0,
            ],
        );
    }

    public function weightFor(ReasonCode $code): float
    {
        return $this->weights[$code->value] ?? 0.0;
    }

    public function levelFor(float $score): RiskLevel
    {
        foreach ([RiskLevel::CRITICAL, RiskLevel::HIGH, RiskLevel::MEDIUM, RiskLevel::LOW] as $level) {
            if ($score >= ($this->thresholds[$level->value] ?? PHP_FLOAT_MAX)) {
                return $level;
            }
        }

        return RiskLevel::NONE;
    }
}
