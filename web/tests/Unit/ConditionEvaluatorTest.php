<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Automation\Condition;
use Rts\Domain\Automation\ConditionEvaluator;
use Rts\Domain\Automation\ConditionOperator;
use Rts\Domain\Automation\EvaluationContext;

/**
 * Conditions are data, and evaluating them fails closed.
 */
final class ConditionEvaluatorTest extends TestCase
{
    private ConditionEvaluator $evaluator;
    private EvaluationContext $context;

    protected function setUp(): void
    {
        $this->evaluator = new ConditionEvaluator();
        $this->context = EvaluationContext::of([
            'order.total_amount' => 3400.0,
            'order.rts_risk_level' => 'HIGH',
            'order.item_count' => 2,
            'order.is_dispatched' => false,
            'customer.suppressed' => false,
            'customer.name' => 'Maria Santos',
            'order.waybill' => '',
        ]);
    }

    private function evaluate(string $field, string $op, mixed $value): bool
    {
        return $this->evaluator->evaluate(
            new Condition($field, ConditionOperator::parse($op), $value, $op),
            $this->context,
        )->passed;
    }

    #[Test]
    public function comparison_operators_work_on_numbers(): void
    {
        self::assertTrue($this->evaluate('order.total_amount', 'gte', 3000));
        self::assertTrue($this->evaluate('order.total_amount', 'gt', 3399));
        self::assertFalse($this->evaluate('order.total_amount', 'gt', 3400));
        self::assertTrue($this->evaluate('order.total_amount', 'lte', 3400));
        self::assertFalse($this->evaluate('order.total_amount', 'lt', 3400));
    }

    #[Test]
    public function equality_treats_stored_and_native_booleans_alike(): void
    {
        self::assertTrue($this->evaluate('customer.suppressed', 'eq', false));
        self::assertTrue($this->evaluate('customer.suppressed', 'eq', 'false'));
        self::assertFalse($this->evaluate('customer.suppressed', 'eq', true));
        self::assertTrue($this->evaluate('customer.suppressed', 'neq', true));
    }

    #[Test]
    public function set_membership_works(): void
    {
        self::assertTrue($this->evaluate('order.rts_risk_level', 'in', ['HIGH', 'CRITICAL']));
        self::assertFalse($this->evaluate('order.rts_risk_level', 'in', ['LOW', 'NONE']));
        self::assertTrue($this->evaluate('order.rts_risk_level', 'not_in', ['LOW', 'NONE']));
    }

    #[Test]
    public function presence_operators_treat_empty_as_absent(): void
    {
        self::assertTrue($this->evaluate('customer.name', 'exists', null));
        self::assertFalse($this->evaluate('order.waybill', 'exists', null), 'empty string is not presence');
        self::assertTrue($this->evaluate('order.waybill', 'not_exists', null));
        self::assertTrue($this->evaluate('order.nothing_here', 'not_exists', null));
    }

    #[Test]
    public function an_unknown_field_evaluates_to_false_and_says_so(): void
    {
        // §8.5: never silently true. A condition that passes wrong sends a
        // message that should not exist to a real customer.
        $result = $this->evaluator->evaluate(
            new Condition('customer.is_new', ConditionOperator::EQ, true, 'eq'),
            $this->context,
        );

        self::assertFalse($result->passed);
        self::assertStringContainsString('unknown field', $result->note);
    }

    #[Test]
    public function an_unknown_operator_evaluates_to_false_and_says_so(): void
    {
        $result = $this->evaluator->evaluate(
            new Condition('order.total_amount', null, 3000, 'approximately'),
            $this->context,
        );

        self::assertFalse($result->passed);
        self::assertStringContainsString('unknown operator', $result->note);
        self::assertSame('approximately', $result->operator);
    }

    #[Test]
    public function matches_is_anchored_so_a_partial_match_does_not_pass(): void
    {
        self::assertTrue($this->evaluate('customer.name', 'matches', 'Maria .*'));
        self::assertFalse($this->evaluate('customer.name', 'matches', 'Maria'), 'anchored at both ends');
    }

    #[Test]
    public function an_uncompilable_or_oversized_pattern_fails_closed(): void
    {
        self::assertFalse($this->evaluate('customer.name', 'matches', '('));
        self::assertFalse($this->evaluate('customer.name', 'matches', str_repeat('a', 300)));
        self::assertFalse($this->evaluate('customer.name', 'matches', ''));
    }

    #[Test]
    public function all_conditions_must_pass(): void
    {
        $conditions = [
            new Condition('order.total_amount', ConditionOperator::GTE, 3000, 'gte'),
            new Condition('order.rts_risk_level', ConditionOperator::IN, ['HIGH', 'CRITICAL'], 'in'),
        ];

        $result = $this->evaluator->evaluateAll($conditions, $this->context);

        self::assertTrue($result['passed']);
        self::assertCount(2, $result['results']);
    }

    #[Test]
    public function one_failing_condition_fails_the_group(): void
    {
        $conditions = [
            new Condition('order.total_amount', ConditionOperator::GTE, 3000, 'gte'),
            new Condition('order.item_count', ConditionOperator::GT, 10, 'gt'),
        ];

        $result = $this->evaluator->evaluateAll($conditions, $this->context);

        self::assertFalse($result['passed']);
    }

    #[Test]
    public function every_condition_is_evaluated_even_after_one_fails(): void
    {
        // An operator asking why an automation did not fire wants all of it,
        // not just the first thing that went wrong.
        $conditions = [
            new Condition('order.item_count', ConditionOperator::GT, 10, 'gt'),
            new Condition('order.total_amount', ConditionOperator::GTE, 3000, 'gte'),
            new Condition('order.rts_risk_level', ConditionOperator::EQ, 'LOW', 'eq'),
        ];

        $result = $this->evaluator->evaluateAll($conditions, $this->context);

        self::assertCount(3, $result['results']);
        self::assertFalse($result['results'][0]->passed);
        self::assertTrue($result['results'][1]->passed);
        self::assertFalse($result['results'][2]->passed);
    }

    #[Test]
    public function an_empty_condition_list_passes(): void
    {
        // An automation with no conditions is one that always applies. That is
        // a legitimate configuration, not an error.
        self::assertTrue($this->evaluator->evaluateAll([], $this->context)['passed']);
    }

    #[Test]
    public function each_result_records_what_was_compared_against_what(): void
    {
        $result = $this->evaluator->evaluate(
            new Condition('order.total_amount', ConditionOperator::GTE, 3000, 'gte'),
            $this->context,
        );

        self::assertSame('order.total_amount', $result->field);
        self::assertSame('gte', $result->operator);
        self::assertSame(3000, $result->expected);
        self::assertSame(3400.0, $result->actual);
        self::assertTrue($result->passed);
    }

    #[Test]
    public function evaluation_is_pure(): void
    {
        $condition = new Condition('order.total_amount', ConditionOperator::GTE, 3000, 'gte');

        self::assertEquals(
            $this->evaluator->evaluate($condition, $this->context),
            $this->evaluator->evaluate($condition, $this->context),
        );
    }

    #[Test]
    public function the_context_exposes_no_field_describing_where_a_customer_lives(): void
    {
        // §10.3's fairness constraint, applied to automations: an automation
        // that messaged only certain areas would reach the same place by
        // another route.
        $context = EvaluationContext::forOrder(
            new \Rts\Domain\Order\Order(
                orderId: 'ord_1',
                customerId: 'cus_1',
                lifecycleState: \Rts\Domain\Order\LifecycleState::ORDER_CREATED,
                riskLevel: \Rts\Domain\Order\RiskLevel::NONE,
                codAmount: '1250.00',
                currency: 'PHP',
                addressLine: 'Unit 1',
                barangay: 'Poblacion',
                cityMunicipality: 'Makati',
                province: 'Metro Manila',
                createdAtMillis: 0,
            ),
            null,
        );

        foreach ($context->knownFields() as $field) {
            foreach (['barangay', 'city', 'province', 'postcode', 'zip', 'address_line'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $field, "$field looks like an area proxy");
            }
        }
    }

    #[Test]
    public function a_described_condition_distinguishes_false_from_an_empty_string(): void
    {
        // The operator's screen and the run log both render conditions through
        // describe(). PHP casts false to '', so an unguarded description shows
        // `customer.suppressed eq ` for the condition that decides whether a
        // customer is messaged at all - which is exactly the row someone reads
        // when they are working out why a message did or did not go out.
        self::assertSame(
            'customer.suppressed eq false',
            (new Condition('customer.suppressed', ConditionOperator::EQ, false))->describe(),
        );
        self::assertSame(
            'customer.suppressed eq ""',
            (new Condition('customer.suppressed', ConditionOperator::EQ, ''))->describe(),
        );
        self::assertSame(
            'order.rts_risk_level in ["HIGH"|"CRITICAL"]',
            (new Condition('order.rts_risk_level', ConditionOperator::IN, ['HIGH', 'CRITICAL']))->describe(),
        );
    }

    #[Test]
    public function a_condition_result_shows_the_value_it_actually_compared(): void
    {
        // A result that showed only the expected value would answer half the
        // question: the reason a condition failed is what was there instead.
        $result = $this->evaluator->evaluate(
            new Condition('order.total_amount', ConditionOperator::GTE, 9000),
            $this->context,
        );

        self::assertStringContainsString('actual 3400', $result->describe());
        self::assertStringContainsString('FAIL', $result->describe());
    }
}
