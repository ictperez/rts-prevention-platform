<?php

declare(strict_types=1);

namespace Rts\Domain\Risk;

use Rts\Domain\Order\LifecycleState;

/**
 * The transparent additive model (CLAUDE.md §10.2).
 *
 *     score = sum( weight x decay(age) )
 *
 * Pure by contract: the same order, signals and config always produce the same
 * assessment. No I/O, no ambient clock, no randomness - `now` is a parameter
 * precisely so that a score can be recomputed identically a month later while
 * investigating why an order was flagged.
 *
 * **AI may contribute a signal. It may never produce the score.** An intent
 * classified from an inbound message enters here as a ReasonCode like any other
 * observation, weighted by the same configuration and shown to the operator
 * with the same explanation.
 */
final class RiskScorer
{
    public function __construct(private readonly RiskWeights $config)
    {
    }

    /**
     * @param list<Signal> $signals
     */
    public function score(array $signals, LifecycleState $state, int $nowMillis): RiskAssessment
    {
        // A resolving signal removes the thing it resolves outright, rather
        // than offsetting it with negative points (§10.5.6). Offsetting would
        // leave the operator reading "address correction pending" on an order
        // whose correction was applied an hour ago.
        $cleared = [];
        foreach ($signals as $signal) {
            foreach ($signal->code->clears() as $code) {
                $cleared[$code->value] = true;
            }
        }

        // A confirmation clears what came before it, not what came after
        // (ReasonCode::clearsIfObservedBefore). Dropped observation by
        // observation, before one-per-code is picked, so a delivery failure
        // after the confirmation still counts.
        $confirmedAt = [];
        foreach ($signals as $signal) {
            foreach ($signal->code->clearsIfObservedBefore() as $code) {
                $confirmedAt[$code->value] = max($confirmedAt[$code->value] ?? PHP_INT_MIN, $signal->observedAtMillis);
            }
        }
        if ($confirmedAt !== []) {
            $kept = [];
            foreach ($signals as $signal) {
                $at = $confirmedAt[$signal->code->value] ?? null;
                if ($at !== null && $signal->observedAtMillis <= $at) {
                    $cleared[$signal->code->value] = true;
                    continue;
                }
                $kept[] = $signal;
            }
            $signals = $kept;
            // A later observation of a cleared code survives: it is news.
            foreach ($signals as $signal) {
                unset($cleared[$signal->code->value]);
            }
            foreach ($signals as $signal) {
                foreach ($signal->code->clears() as $code) {
                    $cleared[$code->value] = true;
                }
            }
        }

        // One reason code, one line. The same condition can be observed twice -
        // a customer who texts "mali ang address" and then corrects it on the
        // form has said one thing in two places - and counting it twice would
        // both inflate the score and show an operator the same reason on two
        // rows. The strongest surviving observation wins.
        $signals = $this->strongestPerCode($signals, $nowMillis);

        $reasons = [];
        $score = 0.0;

        foreach ($signals as $signal) {
            if ($signal->code->isRiskReducing()) {
                continue;
            }
            if (isset($cleared[$signal->code->value])) {
                continue;
            }

            $weight = $this->config->weightFor($signal->code);

            // One signal changes severity with context rather than with time:
            // a pending address correction is survivable before dispatch and
            // near-certain RTS once the parcel is moving to the old address.
            if ($signal->code === ReasonCode::ADDRESS_CORRECTION_PENDING && $state->isDispatched()) {
                // The Critical weight, not the Critical *threshold*. A weight
                // equal to its threshold is demoted by the first hour of decay,
                // which would leave a parcel visibly heading to a known-wrong
                // address reading as merely High.
                $weight = max($weight, RiskWeights::CRITICAL_WEIGHT);
            }

            $points = round($weight * $this->decay($signal->observedAtMillis, $nowMillis), 2);
            if ($points <= 0.0) {
                continue;
            }

            $score += $points;
            $reasons[] = [
                'code' => $signal->code->value,
                'points' => $points,
                'explain' => $signal->code->explain(),
                // The specifics, when the signal knows them: "missing:
                // barangay, province" is actionable where "the address is
                // missing details" only tells an operator to go looking.
                'detail' => $signal->detail,
            ];
        }

        usort($reasons, static fn (array $a, array $b): int => $b['points'] <=> $a['points']);

        return new RiskAssessment(
            score: round($score, 2),
            level: $this->config->levelFor($score),
            reasons: $reasons,
            clearedCodes: array_keys($cleared),
            modelVersion: $this->config->modelVersion,
            computedAtMillis: $nowMillis,
        );
    }

    /**
     * Keeps one signal per reason code - the one that has decayed least.
     *
     * @param list<Signal> $signals
     * @return list<Signal>
     */
    private function strongestPerCode(array $signals, int $nowMillis): array
    {
        $best = [];
        foreach ($signals as $signal) {
            $key = $signal->code->value;
            if (!isset($best[$key])
                || $this->decay($signal->observedAtMillis, $nowMillis)
                    > $this->decay($best[$key]->observedAtMillis, $nowMillis)
            ) {
                $best[$key] = $signal;
            }
        }

        return array_values($best);
    }

    /**
     * Exponential decay by half-life.
     *
     * A signal observed now counts fully; one observed a half-life ago counts
     * half. Future timestamps - clock skew on a device, a mis-parsed courier
     * event - are clamped to full weight rather than amplified.
     */
    private function decay(int $observedAtMillis, int $nowMillis): float
    {
        $ageMillis = max(0, $nowMillis - $observedAtMillis);
        $halfLifeMillis = $this->config->halfLifeDays * 86_400_000;

        if ($halfLifeMillis <= 0) {
            return 1.0;
        }

        return 2 ** (-$ageMillis / $halfLifeMillis);
    }
}
