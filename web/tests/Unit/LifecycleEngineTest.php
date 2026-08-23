<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Order\LifecycleEngine;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Transition;
use Rts\Domain\Order\TransitionOutcome;
use Rts\Domain\Order\TransitionSource;

/**
 * The lifecycle rules that exist because real courier feeds misbehave.
 */
final class LifecycleEngineTest extends TestCase
{
    private LifecycleEngine $engine;

    protected function setUp(): void
    {
        $this->engine = new LifecycleEngine();
    }

    private function transition(LifecycleState $to, string $eventId = 'evt_1'): Transition
    {
        return new Transition($to, TransitionSource::JNT, $eventId, 'courier', 1_000_000);
    }

    #[Test]
    public function it_advances_through_the_normal_path(): void
    {
        $decision = $this->engine->decide(
            LifecycleState::ORDER_PACKED,
            $this->transition(LifecycleState::COURIER_HANDOVER),
            [],
        );

        self::assertSame(TransitionOutcome::APPLIED, $decision->outcome);
        self::assertSame(LifecycleState::COURIER_HANDOVER, $decision->current);
    }

    #[Test]
    public function a_redelivered_courier_event_does_not_re_fire(): void
    {
        // Webhooks are redelivered as a matter of routine. Re-firing here is
        // how a customer receives the same SMS twice.
        $decision = $this->engine->decide(
            LifecycleState::IN_TRANSIT,
            $this->transition(LifecycleState::OUT_FOR_DELIVERY, 'jnt_evt_88'),
            ['jnt_evt_88'],
        );

        self::assertSame(TransitionOutcome::SKIPPED_DUPLICATE, $decision->outcome);
        self::assertSame(LifecycleState::IN_TRANSIT, $decision->current);
    }

    #[Test]
    public function re_entering_the_same_state_changes_nothing(): void
    {
        $decision = $this->engine->decide(
            LifecycleState::IN_TRANSIT,
            $this->transition(LifecycleState::IN_TRANSIT, 'other_event'),
            [],
        );

        self::assertSame(TransitionOutcome::SKIPPED_DUPLICATE, $decision->outcome);
    }

    #[Test]
    public function an_out_of_order_event_is_recorded_not_applied(): void
    {
        // DELIVERED can arrive before OUT_FOR_DELIVERY. The late one must not
        // drag the order backwards.
        $decision = $this->engine->decide(
            LifecycleState::DELIVERY_ATTEMPT,
            $this->transition(LifecycleState::IN_TRANSIT),
            [],
        );

        self::assertSame(TransitionOutcome::REJECTED_REGRESSION, $decision->outcome);
        self::assertSame(LifecycleState::DELIVERY_ATTEMPT, $decision->current);
        self::assertStringContainsString('out-of-order', $decision->reason);
    }

    #[Test]
    public function a_terminal_state_never_regresses(): void
    {
        foreach ([LifecycleState::DELIVERED, LifecycleState::RTS, LifecycleState::RTS_PREVENTED] as $terminal) {
            $decision = $this->engine->decide(
                $terminal,
                $this->transition(LifecycleState::IN_TRANSIT, 'late_event'),
                [],
            );

            self::assertSame(TransitionOutcome::REJECTED_REGRESSION, $decision->outcome, $terminal->value);
            self::assertSame($terminal, $decision->current);
        }
    }

    #[Test]
    public function an_unmapped_vendor_status_is_never_guessed(): void
    {
        $decision = $this->engine->decide(
            LifecycleState::IN_TRANSIT,
            $this->transition(LifecycleState::UNKNOWN),
            [],
        );

        self::assertSame(TransitionOutcome::REJECTED_UNKNOWN, $decision->outcome);
        self::assertStringContainsString('mapping review', $decision->reason);
    }

    #[Test]
    public function unknown_vendor_strings_parse_to_unknown_rather_than_the_nearest_match(): void
    {
        self::assertSame(LifecycleState::UNKNOWN, LifecycleState::parse('PARCEL_ON_THE_WAY'));
        self::assertSame(LifecycleState::UNKNOWN, LifecycleState::parse(null));
        self::assertSame(LifecycleState::IN_TRANSIT, LifecycleState::parse('IN_TRANSIT'));
    }

    #[Test]
    public function dispatch_is_the_point_after_which_an_order_cannot_be_held(): void
    {
        self::assertFalse(LifecycleState::ORDER_PACKED->isDispatched());
        self::assertTrue(LifecycleState::COURIER_HANDOVER->isDispatched());
        self::assertTrue(LifecycleState::OUT_FOR_DELIVERY->isDispatched());
        self::assertFalse(LifecycleState::UNKNOWN->isDispatched());
    }
}
