<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Automation\Action;
use Rts\Domain\Automation\ActionType;
use Rts\Domain\Automation\AutomationTrigger;
use Rts\Domain\Automation\Condition;
use Rts\Domain\Automation\ConditionOperator;
use Rts\Domain\Order\RiskLevel;

/**
 * The rules a supervisor can add to an automation on the screen (owner,
 * 2026-12-14: "improve Automations ... a feature that we can configure
 * something inside").
 *
 * A fixed menu, not a rule language: the amount, the risk, a complete
 * address, and which stores. Each becomes an ordinary structured condition
 * (CLAUDE.md §8.5), so the engine needs nothing new and an administrator can
 * still never put code into it. The rules the platform ships with - not
 * texting someone who opted out, only orders that got the first text - are
 * kept as they are and cannot be removed here.
 *
 * Deliberately not on the menu: city, province or barangay. Sending or
 * holding texts by where someone lives is the area-based treatment §10.3
 * rules out without an owner decision and a fairness review.
 */
final class AutomationRules
{
    /** The fields this screen owns. Any other condition is kept untouched. */
    public const EDITABLE_FIELDS = ['order.total_amount', 'order.rts_risk_level', 'order.has_complete_address', 'order.store_id'];

    public const MAX_AMOUNT = 1_000_000;

    /** Plain words for the triggers. */
    public const WHEN = [
        'ORDER_CREATED' => 'A new order comes in',
        'ORDER_CONFIRMED' => 'An order is confirmed',
        'ORDER_REVIEWED' => 'The customer reviews the order',
        'ORDER_CORRECTION_REQUESTED' => 'The customer asks for a correction',
        'ORDER_PROCESSING' => 'An order is being prepared',
        'ORDER_PACKED' => 'An order is packed',
        'COURIER_HANDOVER' => 'An order is shipped (handed to J&T)',
        'IN_TRANSIT' => 'An order is on its way',
        'OUT_FOR_DELIVERY' => 'An order is out for delivery',
        'DELIVERY_FAILED' => 'A delivery attempt fails',
        'RTS_RISK' => 'An order becomes at risk',
        'RTS' => 'An order is returned',
        'DELIVERED' => 'An order is delivered',
        'ORDER_CANCELLED' => 'An order is cancelled',
    ];

    /**
     * The form's values, read from the automation's conditions.
     *
     * @param list<Condition> $conditions
     * @return array{minAmount:string,maxAmount:string,maxRisk:string,completeAddress:bool,stores:list<string>}
     */
    public static function formFrom(array $conditions): array
    {
        $form = ['minAmount' => '', 'maxAmount' => '', 'maxRisk' => '', 'completeAddress' => false, 'stores' => []];
        foreach ($conditions as $c) {
            match (true) {
                $c->field === 'order.total_amount' && $c->operator === ConditionOperator::GTE => $form['minAmount'] = self::amountText($c->value),
                $c->field === 'order.total_amount' && $c->operator === ConditionOperator::LTE => $form['maxAmount'] = self::amountText($c->value),
                $c->field === 'order.rts_risk_level' && $c->operator === ConditionOperator::IN && is_array($c->value) => $form['maxRisk'] = self::highestOf($c->value),
                $c->field === 'order.has_complete_address' && $c->value === true => $form['completeAddress'] = true,
                $c->field === 'order.store_id' && $c->operator === ConditionOperator::IN && is_array($c->value) => $form['stores'] = array_values(array_map('strval', $c->value)),
                default => null,
            };
        }

        return $form;
    }

    /**
     * The automation's conditions with this screen's rules replaced by the
     * submitted ones. Returns an error message instead when a value is not
     * acceptable; nothing is guessed.
     *
     * @param list<Condition> $current
     * @param array<string,mixed> $input the posted form
     * @param list<string> $knownStoreIds
     * @return list<Condition>|string
     */
    public static function apply(array $current, array $input, array $knownStoreIds): array|string
    {
        $kept = array_values(array_filter($current, static fn (Condition $c): bool => !in_array($c->field, self::EDITABLE_FIELDS, true)));
        $added = [];

        $min = self::readAmount($input['min_amount'] ?? '');
        $max = self::readAmount($input['max_amount'] ?? '');
        if ($min === false || $max === false) {
            return 'Amounts are whole pesos, like 500 or 2500.';
        }
        if ($min !== null && $max !== null && $min > $max) {
            return 'The lowest amount is above the highest amount, so nothing would ever be sent.';
        }
        if ($min !== null) {
            $added[] = new Condition('order.total_amount', ConditionOperator::GTE, $min);
        }
        if ($max !== null) {
            $added[] = new Condition('order.total_amount', ConditionOperator::LTE, $max);
        }

        $maxRisk = is_string($input['max_risk'] ?? null) ? $input['max_risk'] : '';
        if ($maxRisk !== '') {
            $level = RiskLevel::tryFrom($maxRisk);
            if ($level === null || $level === RiskLevel::CRITICAL) {
                return 'Pick a risk level from the list.';
            }
            $levels = array_values(array_filter(RiskLevel::cases(), static fn (RiskLevel $l): bool => $l->rank() <= $level->rank()));
            $added[] = new Condition('order.rts_risk_level', ConditionOperator::IN, array_map(static fn (RiskLevel $l): string => $l->value, $levels));
        }

        if (($input['complete_address'] ?? '') === '1') {
            $added[] = new Condition('order.has_complete_address', ConditionOperator::EQ, true);
        }

        $stores = $input['stores'] ?? [];
        $stores = is_array($stores) ? array_values(array_unique(array_filter($stores, 'is_string'))) : [];
        if ($stores !== []) {
            if (array_diff($stores, $knownStoreIds) !== []) {
                return 'One of the stores no longer exists. Reload the page.';
            }
            $added[] = new Condition('order.store_id', ConditionOperator::IN, $stores);
        }

        return [...$kept, ...$added];
    }

    /**
     * A condition in words staff read.
     *
     * @param array<string,string> $storeNames store id => name
     */
    public static function describe(Condition $c, array $storeNames = []): string
    {
        $v = $c->value;

        return match (true) {
            $c->field === 'customer.suppressed' && $v === false => 'The customer has not asked us to stop texting',
            $c->field === 'order.awareness_issued' && $v === true => 'The order came in after the Pancake link was started (the first text was made, or tried)',
            $c->field === 'order.customer_denied_order' && $v === false => 'The customer has not said they never ordered',
            $c->field === 'order.total_amount' && $c->operator === ConditionOperator::GTE => 'The amount is at least ₱' . number_format((float) $v),
            $c->field === 'order.total_amount' && $c->operator === ConditionOperator::LTE => 'The amount is at most ₱' . number_format((float) $v),
            $c->field === 'order.rts_risk_level' && $c->operator === ConditionOperator::IN && is_array($v) => 'The risk is ' . strtolower(self::highestOf($v)) . ' or lower',
            $c->field === 'order.has_complete_address' && $v === true => 'The address is complete',
            $c->field === 'order.store_id' && $c->operator === ConditionOperator::IN && is_array($v) => 'The order is from ' . implode(' or ', array_map(static fn ($id): string => $storeNames[(string) $id] ?? 'a removed store', $v)),
            default => $c->describe(),
        };
    }

    /** Whether staff may change this condition here. The shipped ones may not. */
    public static function isEditable(Condition $c): bool
    {
        return in_array($c->field, self::EDITABLE_FIELDS, true);
    }

    /**
     * What an action does, in words.
     *
     * @param array<string,string> $templateNames template category or template id => name
     */
    public static function describeAction(Action $a, array $templateNames = []): string
    {
        if ($a->type === ActionType::SEND_SMS) {
            $id = (string) $a->parameter('template_id', '');
            if ($id !== '') {
                return 'Send the “' . ($templateNames[$id] ?? 'removed') . '” text';
            }
            $category = (string) $a->parameter('template_category', '');

            return 'Send the “' . ($templateNames[$category] ?? ucfirst(strtolower(str_replace('_', ' ', $category)))) . '” text';
        }

        return $a->describe();
    }

    public static function when(AutomationTrigger $trigger): string
    {
        return self::WHEN[$trigger->value] ?? ucfirst(strtolower(str_replace('_', ' ', $trigger->value)));
    }

    /** null for empty, false for unreadable, else the amount. */
    private static function readAmount(mixed $raw): int|null|false
    {
        $raw = is_string($raw) ? str_replace([',', '₱', ' '], '', trim($raw)) : '';
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^\d{1,7}$/', $raw) !== 1 || (int) $raw > self::MAX_AMOUNT) {
            return false;
        }

        return (int) $raw;
    }

    private static function amountText(mixed $v): string
    {
        return is_numeric($v) ? number_format((float) $v, 0, '.', '') : '';
    }

    /** @param array<mixed> $levels */
    private static function highestOf(array $levels): string
    {
        $best = null;
        foreach ($levels as $raw) {
            $l = RiskLevel::tryFrom((string) $raw);
            if ($l !== null && ($best === null || $l->rank() > $best->rank())) {
                $best = $l;
            }
        }

        return $best?->value ?? '';
    }
}
