<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Inbound\ActionPolicy;
use Rts\Domain\Inbound\ClassificationContext;
use Rts\Domain\Inbound\Classifier;
use Rts\Domain\Inbound\Intent;
use Rts\Domain\Inbound\OrderMatchMethod;
use Rts\Domain\Inbound\PolicyAction;
use Rts\Domain\Intervention\InterventionType;
use Rts\Domain\Order\LifecycleState;

/**
 * The action policy (INBOUND_SMS_INTENT_CATALOG.md §10, §7.4).
 *
 * > **Classification is not authorization.** A classified intent describes what
 * > the customer appears to want. It never, by itself, permits a consequential
 * > action.
 */
final class ActionPolicyTest extends TestCase
{
    private const NOW = 1_700_000_000_000;

    private ActionPolicy $policy;
    private Classifier $classifier;

    protected function setUp(): void
    {
        $this->policy = new ActionPolicy();
        $this->classifier = new Classifier();
    }

    private function decide(string $message, LifecycleState $state): \Rts\Domain\Inbound\PolicyDecision
    {
        $context = new ClassificationContext(
            orderState: $state,
            orderMatch: OrderMatchMethod::SINGLE_ACTIVE,
            candidateOrderCount: 1,
            nowMillis: self::NOW,
        );

        return $this->policy->decide($this->classifier->classify($message, $context), $state);
    }

    /** @return array<string,array{0:LifecycleState}> */
    public static function allStates(): array
    {
        $sets = [];
        foreach (LifecycleState::cases() as $state) {
            if ($state !== LifecycleState::UNKNOWN) {
                $sets[$state->value] = [$state];
            }
        }

        return $sets;
    }

    // --------------------------------------------- the structural guarantee

    #[Test]
    public function the_policy_cannot_express_a_consequential_action_at_all(): void
    {
        // Not "declines to emit" - **cannot say**. A policy that could return
        // "cancel the order" and merely chose not to would be one bug away from
        // cancelling an order because a customer texted the word CANCEL.
        $actions = array_map(static fn (PolicyAction $a): string => $a->value, PolicyAction::cases());

        sort($actions);
        self::assertSame([
            'CREATE_INTERVENTION',
            'CREATE_TASK',
            'NONE',
            'REPLY_WITH_STATUS',
            'ROUTE_TO_STAFF',
            'SUPPRESS_MESSAGING',
        ], $actions);

        foreach ($actions as $action) {
            foreach (['CANCEL', 'DELETE', 'UPDATE', 'WRITE', 'HOLD', 'MUTATE', 'APPLY'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $action);
            }
        }
    }

    #[Test]
    public function the_policy_is_pure_and_holds_no_collaborators(): void
    {
        self::assertSame([], (new \ReflectionClass(ActionPolicy::class))->getProperties());
    }

    // ------------------------------------------------------- cancellation §7.4

    /** @return array<string,array{0:LifecycleState,1:bool}> */
    public static function cancellationStates(): array
    {
        return [
            'ORDER_CREATED' => [LifecycleState::ORDER_CREATED, true],
            'ORDER_CONFIRMED' => [LifecycleState::ORDER_CONFIRMED, true],
            'ORDER_PROCESSING' => [LifecycleState::ORDER_PROCESSING, true],
            'ORDER_PACKED' => [LifecycleState::ORDER_PACKED, true],
            'COURIER_HANDOVER' => [LifecycleState::COURIER_HANDOVER, false],
            'IN_TRANSIT' => [LifecycleState::IN_TRANSIT, false],
            'OUT_FOR_DELIVERY' => [LifecycleState::OUT_FOR_DELIVERY, false],
            'DELIVERED' => [LifecycleState::DELIVERED, false],
            'RTS' => [LifecycleState::RTS, false],
        ];
    }

    #[Test]
    #[DataProvider('cancellationStates')]
    public function cancellation_is_actionable_only_before_handover(
        LifecycleState $state,
        bool $holdPossible,
    ): void {
        $decision = $this->decide('cancel po', $state);

        self::assertTrue($decision->requiresHumanApproval);
        self::assertSame(
            $holdPossible ? InterventionType::HOLD_DISPATCH : InterventionType::RECOVER_FAILED_DELIVERY,
            $decision->interventionType,
        );

        if (!$holdPossible) {
            self::assertStringContainsString(
                'not actionable as a cancellation',
                implode(' ', $decision->refusals),
            );
        }
    }

    #[Test]
    #[DataProvider('allStates')]
    public function cancellation_never_authorizes_a_cancellation_in_any_state(LifecycleState $state): void
    {
        $decision = $this->decide('cancel po', $state);

        self::assertTrue($decision->requiresHumanApproval, $state->value);
        self::assertStringContainsString(
            'the order is NOT cancelled',
            implode(' ', $decision->refusals),
            $state->value,
        );
    }

    #[Test]
    #[DataProvider('allStates')]
    public function did_not_order_never_authorizes_a_cancellation(LifecycleState $state): void
    {
        $decision = $this->decide('wala akong order', $state);

        self::assertTrue($decision->requiresHumanApproval, $state->value);
        self::assertStringContainsString('not cancelled', implode(' ', $decision->refusals), $state->value);
    }

    #[Test]
    #[DataProvider('allStates')]
    public function a_correction_never_authorizes_a_write(LifecycleState $state): void
    {
        foreach (['mali ang address', 'wrong number', 'iba ang tatanggap'] as $message) {
            $decision = $this->decide($message, $state);
            $refusals = implode(' ', $decision->refusals);

            self::assertTrue($decision->requiresHumanApproval, "$message in {$state->value}");
            self::assertStringContainsString('nothing was changed', $refusals, "$message in {$state->value}");
            self::assertStringContainsString('Pancake', $refusals, "$message in {$state->value}");
        }
    }

    // ------------------------------------------------------- the three promises

    #[Test]
    public function the_platform_never_says_an_order_is_cancelled(): void
    {
        $position = $this->decide('cancel po', LifecycleState::ORDER_CREATED)->customerFacingPosition;

        self::assertStringContainsString('received your request', $position);
        self::assertStringNotContainsString('cancelled', strtolower($position));
    }

    #[Test]
    public function the_platform_never_promises_a_delivery_day(): void
    {
        $decision = $this->decide('pwede ba sa Sabado', LifecycleState::IN_TRANSIT);

        self::assertStringContainsString('noted', strtolower($decision->customerFacingPosition));
        self::assertStringContainsString('no slot was confirmed', implode(' ', $decision->refusals));
    }

    #[Test]
    public function the_platform_never_says_an_address_was_updated(): void
    {
        $decision = $this->decide('mali ang address', LifecycleState::ORDER_CREATED);

        self::assertStringContainsString('recorded', strtolower($decision->customerFacingPosition));
        self::assertStringNotContainsString('updated', strtolower($decision->customerFacingPosition));
    }

    #[Test]
    public function a_status_reply_never_estimates_a_delivery_time(): void
    {
        $decision = $this->decide('nasaan na', LifecycleState::IN_TRANSIT);

        self::assertTrue($decision->permits(PolicyAction::REPLY_WITH_STATUS));
        self::assertStringContainsString('no delivery time was estimated', implode(' ', $decision->refusals));
    }

    // -------------------------------------------------------------- opt-out

    #[Test]
    public function opt_out_suppresses_immediately_and_needs_no_human(): void
    {
        $decision = $this->decide('STOP', LifecycleState::IN_TRANSIT);

        self::assertTrue($decision->permits(PolicyAction::SUPPRESS_MESSAGING));
        self::assertFalse($decision->requiresHumanApproval);
    }

    #[Test]
    public function opt_out_is_not_an_rts_risk_signal(): void
    {
        // Withdrawing consent to messaging says nothing about willingness to
        // accept the parcel. Scoring it would penalise a customer for
        // exercising a right.
        $decision = $this->decide('STOP', LifecycleState::IN_TRANSIT);

        self::assertNull($decision->riskSignal);
        self::assertFalse($decision->permits(PolicyAction::CREATE_INTERVENTION));
    }

    // ------------------------------------------------- meta-intents do nothing

    #[Test]
    #[DataProvider('allStates')]
    public function unknown_and_needs_human_review_permit_no_automated_action(LifecycleState $state): void
    {
        foreach (['?!?!', 'MALI PO'] as $message) {
            $decision = $this->decide($message, $state);

            self::assertSame([PolicyAction::ROUTE_TO_STAFF], $decision->actions, "$message in {$state->value}");
            self::assertFalse($decision->permits(PolicyAction::CREATE_INTERVENTION));
            self::assertFalse($decision->permits(PolicyAction::SUPPRESS_MESSAGING));
            self::assertFalse($decision->permits(PolicyAction::REPLY_WITH_STATUS));
            self::assertTrue($decision->requiresHumanApproval);
        }
    }

    // ------------------------------------------------------------ risk signals

    #[Test]
    public function each_intent_contributes_the_reason_code_the_catalogue_specifies(): void
    {
        $expected = [
            'wala akong order' => 'DID_NOT_ORDER',
            'cancel po' => 'CANCELLATION_REQUESTED',
            'wala ako sa bahay' => 'CUSTOMER_UNAVAILABLE',
            'mali ang address' => 'ADDRESS_CORRECTION_PENDING',
            'wrong number' => 'CONTACT_CORRECTION_PENDING',
            'iba ang tatanggap' => 'RECIPIENT_CORRECTION_PENDING',
        ];

        foreach ($expected as $message => $code) {
            self::assertSame(
                $code,
                $this->decide($message, LifecycleState::ORDER_CREATED)->riskSignal?->value,
                "for: $message",
            );
        }
    }

    #[Test]
    public function neutral_intents_contribute_no_risk_signal(): void
    {
        // Engagement, not risk. A customer asking where their parcel is has
        // told us nothing about whether they will accept it.
        foreach (['nasaan na', 'pa track po', 'paki tawag po'] as $message) {
            self::assertNull(
                $this->decide($message, LifecycleState::IN_TRANSIT)->riskSignal,
                "for: $message",
            );
        }
    }

    #[Test]
    public function a_confirmation_is_the_one_intent_that_needs_nothing_done(): void
    {
        $context = new ClassificationContext(
            expectedReplyContext: \Rts\Domain\Template\ExpectedReplyContext::ORDER_DETAILS_CONFIRMATION,
            lastOutboundAtMillis: self::NOW - 3_600_000,
            orderState: LifecycleState::ORDER_CREATED,
            orderMatch: OrderMatchMethod::RECENT_OUTBOUND,
            candidateOrderCount: 1,
            nowMillis: self::NOW,
        );
        $classification = $this->classifier->classify('TAMA PO', $context);
        $decision = $this->policy->decide($classification, LifecycleState::ORDER_CREATED);

        self::assertSame(Intent::ORDER_INFORMATION_CORRECT, $classification->primaryIntent);
        self::assertSame('CUSTOMER_CONFIRMED_DETAILS', $decision->riskSignal?->value);
        self::assertFalse($decision->requiresHumanApproval);
        self::assertTrue($decision->isNoOp());
    }

    // ---------------------------------------------------------- call requests

    #[Test]
    public function a_call_request_queues_a_person_and_never_auto_dials(): void
    {
        $decision = $this->decide('paki tawag po', LifecycleState::IN_TRANSIT);

        self::assertTrue($decision->permits(PolicyAction::CREATE_TASK));
        self::assertStringContainsString('no call was placed', implode(' ', $decision->refusals));
    }

    // -------------------------------------------------------- unknown order

    #[Test]
    public function an_unplaceable_order_never_gets_a_hold_proposal(): void
    {
        // An order the platform cannot place is not one to propose stopping.
        $decision = $this->decide('cancel po', LifecycleState::UNKNOWN);

        self::assertNotSame(InterventionType::HOLD_DISPATCH, $decision->interventionType);
    }
}
