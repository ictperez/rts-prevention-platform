<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Risk\OrderFacts;
use Rts\Domain\Risk\ReasonCode;
use Rts\Domain\Risk\SignalDeriver;

/**
 * The rules that turn an order's own data into signals.
 *
 * Table-driven and pure, because these decide what an operator is told about a
 * customer and must be reproducible months later.
 */
final class SignalDeriverTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const CREATED = 1_699_000_000_000;

    private SignalDeriver $deriver;

    protected function setUp(): void
    {
        $this->deriver = new SignalDeriver();
    }

    private function facts(
        LifecycleState $state = LifecycleState::ORDER_CREATED,
        bool $addressComplete = true,
        array $missing = [],
        bool $phoneWellFormed = true,
        bool $receiptFailed = false,
        bool $receiptConfirmed = false,
        int $failedAttempts = 0,
    ): OrderFacts {
        return new OrderFacts(
            lifecycleState: $state,
            addressComplete: $addressComplete,
            missingAddressParts: $missing,
            phoneWellFormed: $phoneWellFormed,
            deliveryReceiptFailed: $receiptFailed,
            deliveryReceiptConfirmed: $receiptConfirmed,
            failedDeliveryAttempts: $failedAttempts,
            createdAtMillis: self::CREATED,
            nowMillis: self::NOW,
        );
    }

    /** @return list<string> */
    private function codes(OrderFacts $facts): array
    {
        return array_map(
            static fn ($signal): string => $signal->code->value,
            $this->deriver->derive($facts),
        );
    }

    // ---- complete, healthy orders ----

    #[Test]
    public function a_confirmed_order_with_complete_data_derives_nothing(): void
    {
        $codes = $this->codes($this->facts(state: LifecycleState::ORDER_CONFIRMED));

        self::assertSame([], $codes, 'a healthy order must produce no signals at all');
    }

    #[Test]
    public function a_new_order_with_complete_data_derives_only_not_confirmed(): void
    {
        // The normal state of a fresh order. It is a Low signal precisely so
        // this does not flood the queue.
        $codes = $this->codes($this->facts(state: LifecycleState::ORDER_CREATED));

        self::assertSame([ReasonCode::NOT_CONFIRMED->value], $codes);
    }

    // ---- address ----

    #[Test]
    public function an_incomplete_address_is_derived_with_the_parts_that_are_missing(): void
    {
        $signals = $this->deriver->derive($this->facts(
            addressComplete: false,
            missing: ['barangay', 'province'],
        ));

        $address = array_values(array_filter(
            $signals,
            static fn ($s): bool => $s->code === ReasonCode::INCOMPLETE_ADDRESS,
        ));

        self::assertCount(1, $address);
        // The operator needs to know what to ask for, not just that something
        // is wrong.
        self::assertStringContainsString('barangay', $address[0]->detail);
        self::assertStringContainsString('province', $address[0]->detail);
    }

    #[Test]
    public function an_incomplete_address_stops_being_derived_once_dispatched(): void
    {
        // §10.3 scopes this signal to pre-dispatch. After handover it is no
        // longer something to fix by asking - it is a delivery about to fail,
        // and the attempt signals say so.
        $codes = $this->codes($this->facts(
            state: LifecycleState::IN_TRANSIT,
            addressComplete: false,
            missing: ['barangay'],
        ));

        self::assertNotContains(ReasonCode::INCOMPLETE_ADDRESS->value, $codes);
    }

    // ---- phone ----

    #[Test]
    public function a_malformed_number_derives_invalid_phone(): void
    {
        $codes = $this->codes($this->facts(phoneWellFormed: false));

        self::assertContains(ReasonCode::INVALID_PHONE->value, $codes);
    }

    #[Test]
    public function a_failed_delivery_receipt_derives_invalid_phone_even_for_a_valid_number(): void
    {
        // §10.3 names both routes: fails validation, OR a receipt reports
        // failure. A well-formed number that no handset answers is still
        // unreachable.
        $codes = $this->codes($this->facts(phoneWellFormed: true, receiptFailed: true));

        self::assertContains(ReasonCode::INVALID_PHONE->value, $codes);
    }

    #[Test]
    public function the_absence_of_a_delivery_receipt_is_not_a_failure(): void
    {
        // THE critical negative case. Whether the carrier returns receipts at
        // all is unverified (register V1). Reading silence as failure would
        // manufacture this signal for every reachable customer in the book.
        $codes = $this->codes($this->facts(
            phoneWellFormed: true,
            receiptFailed: false,
            receiptConfirmed: false,
        ));

        self::assertNotContains(ReasonCode::INVALID_PHONE->value, $codes);
    }

    #[Test]
    public function invalid_phone_is_derived_once_not_twice(): void
    {
        // A malformed number that also failed to deliver is one problem.
        $codes = $this->codes($this->facts(phoneWellFormed: false, receiptFailed: true));

        self::assertSame(
            1,
            count(array_filter($codes, static fn (string $c): bool => $c === ReasonCode::INVALID_PHONE->value)),
        );
    }

    #[Test]
    public function a_confirmed_receipt_derives_the_risk_reducing_signal(): void
    {
        $codes = $this->codes($this->facts(receiptConfirmed: true));

        self::assertContains(ReasonCode::SMS_DELIVERED->value, $codes);
    }

    // ---- delivery attempts ----

    #[Test]
    public function one_failed_attempt_derives_once_and_two_derive_repeat(): void
    {
        self::assertNotContains(
            ReasonCode::DELIVERY_FAILED_ONCE->value,
            $this->codes($this->facts(state: LifecycleState::IN_TRANSIT, failedAttempts: 0)),
        );
        self::assertContains(
            ReasonCode::DELIVERY_FAILED_ONCE->value,
            $this->codes($this->facts(state: LifecycleState::DELIVERY_FAILED, failedAttempts: 1)),
        );
        self::assertContains(
            ReasonCode::DELIVERY_FAILED_REPEAT->value,
            $this->codes($this->facts(state: LifecycleState::DELIVERY_FAILED, failedAttempts: 2)),
        );
    }

    #[Test]
    public function repeat_replaces_once_rather_than_stacking_with_it(): void
    {
        // Two attempts are one fact about the order, not two.
        $codes = $this->codes($this->facts(state: LifecycleState::DELIVERY_FAILED, failedAttempts: 3));

        self::assertContains(ReasonCode::DELIVERY_FAILED_REPEAT->value, $codes);
        self::assertNotContains(ReasonCode::DELIVERY_FAILED_ONCE->value, $codes);
    }

    // ---- confirmation ----

    #[Test]
    public function confirmation_states_suppress_not_confirmed(): void
    {
        foreach ([
            LifecycleState::ORDER_CONFIRMED,
            LifecycleState::ORDER_REVIEWED,
            LifecycleState::ORDER_PROCESSING,
            LifecycleState::ORDER_PACKED,
        ] as $state) {
            self::assertNotContains(
                ReasonCode::NOT_CONFIRMED->value,
                $this->codes($this->facts(state: $state)),
                $state->value,
            );
        }
    }

    #[Test]
    public function an_order_awaiting_an_answer_is_still_unconfirmed(): void
    {
        // ORDER_REVIEW_REQUIRED sits past ORDER_CONFIRMED on the path but means
        // the opposite: the platform asked and is waiting.
        self::assertContains(
            ReasonCode::NOT_CONFIRMED->value,
            $this->codes($this->facts(state: LifecycleState::ORDER_REVIEW_REQUIRED)),
        );
    }

    #[Test]
    public function not_confirmed_stops_being_derived_after_dispatch(): void
    {
        // §10.3 scopes it to pre-dispatch: once the parcel is moving the
        // question is whether it arrives, not whether they meant it.
        self::assertNotContains(
            ReasonCode::NOT_CONFIRMED->value,
            $this->codes($this->facts(state: LifecycleState::IN_TRANSIT)),
        );
    }

    #[Test]
    public function a_reviewed_order_derives_the_clearing_signal(): void
    {
        $codes = $this->codes($this->facts(state: LifecycleState::ORDER_REVIEWED));

        self::assertContains(ReasonCode::ORDER_REVIEWED->value, $codes);
    }

    // ---- boundaries ----

    #[Test]
    public function an_unknown_lifecycle_state_still_derives_something_usable(): void
    {
        // An unmapped vendor status must not silently produce an empty, clean
        // assessment - that would read as "nothing wrong here".
        $codes = $this->codes($this->facts(state: LifecycleState::UNKNOWN));

        self::assertContains(ReasonCode::NOT_CONFIRMED->value, $codes);
    }

    #[Test]
    public function derivation_is_pure(): void
    {
        $facts = $this->facts(
            state: LifecycleState::DELIVERY_FAILED,
            addressComplete: false,
            missing: ['barangay'],
            phoneWellFormed: false,
            failedAttempts: 2,
        );

        self::assertEquals($this->deriver->derive($facts), $this->deriver->derive($facts));
    }

    #[Test]
    public function every_derived_signal_carries_the_time_it_was_observed(): void
    {
        // Decay depends on it (§10.5.5), so a signal without a timestamp would
        // silently never age.
        foreach ($this->deriver->derive($this->facts(
            state: LifecycleState::DELIVERY_FAILED,
            addressComplete: false,
            missing: ['barangay'],
            phoneWellFormed: false,
            failedAttempts: 2,
        )) as $signal) {
            self::assertGreaterThan(0, $signal->observedAtMillis, $signal->code->value);
        }
    }
}
