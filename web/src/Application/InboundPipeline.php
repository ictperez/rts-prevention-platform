<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Conversation\Conversation;
use Rts\Domain\Conversation\ConversationMessage;
use Rts\Domain\Conversation\MessageDirection;
use Rts\Domain\Inbound\ActionPolicy;
use Rts\Domain\Inbound\Classification;
use Rts\Domain\Inbound\ClassificationContext;
use Rts\Domain\Inbound\Classifier;
use Rts\Domain\Inbound\Intent;
use Rts\Domain\Inbound\OrderMatchMethod;
use Rts\Domain\Inbound\PolicyAction;
use Rts\Domain\Inbound\PolicyDecision;
use Rts\Domain\Intervention\InterventionType;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\PhoneNumber;
use Rts\Domain\Repository\ConversationRepository;
use Rts\Domain\Repository\CustomerRepository;
use Rts\Domain\Repository\InboundMessageRepository;
use Rts\Domain\Repository\MessageRepository;
use Rts\Domain\Repository\OrderRepository;
use Rts\Domain\Repository\TaskRepository;
use Rts\Domain\Repository\TemplateRepository;
use Rts\Domain\Template\TemplateCategory;
use Rts\Domain\Inbound\Acknowledgement;
use Rts\Domain\Inbound\ClassificationMethod;
use Rts\Domain\Risk\Signal;
use Rts\Domain\Task\Task;
use Rts\Domain\Template\ExpectedReplyContext;

/**
 * The inbound pipeline (INBOUND_SMS.md §5).
 *
 * Ten stages, in this order, and the order is the design:
 *
 *  1. **Store first.** Every inbound message is written before anything else
 *     happens. If classification crashes, the message survives - and an inbound
 *     reply is the richest RTS signal the platform gets.
 *  2. Normalize (pure, raw preserved).
 *  3. Identify the customer. Unmatched senders are **quarantined, not
 *     discarded**: an unmatched message is still a live person trying to reach
 *     the seller.
 *  4. Identify the order, by the ranked methods. Two plausible candidates are
 *     recorded as `AMBIGUOUS` - attaching a cancellation to the wrong order is
 *     worse than asking a human.
 *  5. Assemble conversation context.
 *  6. Classify deterministically. No AI, and by §4.1.1 none is ever required.
 *  7. (AI classification - a later phase, deliberately absent.)
 *  8. Apply the action policy. **Classification is not authorization.**
 *  9. Update risk from the signal the policy authorised.
 * 10. Record everything, including what was refused and why.
 */
final class InboundPipeline
{
    public function __construct(
        private readonly InboundMessageRepository $inbound,
        private readonly CustomerRepository $customers,
        private readonly OrderRepository $orders,
        private readonly ConversationRepository $conversations,
        private readonly MessageRepository $messages,
        private readonly TaskRepository $tasks,
        private readonly RiskAssessmentService $risk,
        private readonly InterventionService $interventions,
        private readonly SuppressionService $suppression,
        private readonly Classifier $classifier = new Classifier(),
        private readonly ActionPolicy $policy = new ActionPolicy(),
        private readonly ?TemplateRepository $templates = null,
        private readonly ?\Rts\Infrastructure\Persistence\ReplyKeywords $keywords = null,
    ) {
    }

    /**
     * Processes one inbound message end to end.
     *
     * Idempotent on the device message id: a redelivered message is stored once
     * and processed once. Providers retry, and a second intervention for the
     * same sentence is a queue an operator stops trusting.
     */
    public function process(InboundMessage $message, int $nowMillis): InboundResult
    {
        // --- 1. store, before anything can go wrong ------------------------
        $alreadySeen = $this->inbound->isProcessed($message->deviceMessageId);
        $this->inbound->store($message);

        if ($alreadySeen) {
            return InboundResult::duplicate($message);
        }

        $correlationId = $message->correlationId !== ''
            ? $message->correlationId
            : 'corr_' . bin2hex(random_bytes(6));

        // --- 3. identify the customer --------------------------------------
        $e164 = PhoneNumber::normalize($message->fromE164) ?? $message->fromE164;
        $customer = $this->customers->findByPhone($e164);

        if ($customer === null) {
            $this->inbound->markQuarantined($message->deviceMessageId, $nowMillis, $correlationId);

            return InboundResult::quarantined($message);
        }

        // --- 4. identify the order -----------------------------------------
        [$order, $matchMethod, $candidateCount] = $this->identifyOrder($customer, $message, $e164);

        // --- 5. context, and 6. classification -----------------------------
        $context = $this->buildContext($order, $matchMethod, $candidateCount, $e164, $nowMillis);
        $classification = $this->classifier->classify($message->body, $context);

        // --- 8. action policy ----------------------------------------------
        $decision = $this->policy->decide(
            $classification,
            $order?->lifecycleState ?? LifecycleState::UNKNOWN,
        );

        // "Ok", "noted", "salamat po" to an automatic text that asked nothing
        // (owner, 2026-12-15): filed, nobody needs to answer it, and it does
        // not count as confirming the details. A "yes"/"tama po" to the first
        // text still confirms, and needs no answer either. Anything with a
        // question in it goes to a person as before.
        $noReplyNeeded = false;
        $answered = $this->automaticTextAnswered($context->lastOutboundTemplateId);
        $staffAck = $this->keywords?->phrases(\Rts\Domain\Inbound\KeywordMeaning::NO_REPLY_NEEDED) ?? [];
        $staffQuestions = $this->keywords?->phrases(\Rts\Domain\Inbound\KeywordMeaning::QUESTION) ?? [];
        if ($answered !== null && !Acknowledgement::asksSomething($message->body, $staffQuestions)) {
            if (Acknowledgement::isPlain($message->body, $staffAck, $staffQuestions)
                && in_array($classification->primaryIntent, [Intent::ORDER_INFORMATION_CORRECT, Intent::OTHER, Intent::UNKNOWN, Intent::NEEDS_HUMAN_REVIEW], true)
            ) {
                $classification = $this->asAcknowledgement($classification);
                $decision = new PolicyDecision(
                    actions: [],
                    refusals: ['an acknowledgement: no reply needed, and not read as confirming the order (the text it answers asked nothing)'],
                    requiresHumanApproval: false,
                    rationale: 'acknowledgement of an automatic text',
                );
                $noReplyNeeded = true;
            } elseif ($answered === TemplateCategory::ORDER_CONFIRMATION
                && $classification->primaryIntent === Intent::ORDER_INFORMATION_CORRECT
                && count($classification->intents) === 1
                && !$decision->permits(PolicyAction::CREATE_INTERVENTION)
            ) {
                $noReplyNeeded = true;
            }
        }

        $this->inbound->markProcessed(
            $message->deviceMessageId,
            $customer->customerId,
            $order?->orderId,
            $matchMethod,
            $nowMillis,
            $correlationId,
        );

        $conversation = $this->conversationFor($customer, $order, $nowMillis);
        if ($noReplyNeeded) {
            $conversation->recordAcknowledgement($nowMillis);
        } else {
            $conversation->recordInbound($nowMillis);
        }

        $performed = $noReplyNeeded ? ['NO_REPLY_NEEDED'] : [];
        $interventionId = null;

        // Suppression is immediate and needs no order (§9.4). It is also the
        // only action here that happens without a human, by design.
        if ($decision->permits(PolicyAction::SUPPRESS_MESSAGING)) {
            $this->suppression->suppress($customer, $nowMillis, 'customer sent an opt-out message');
            $performed[] = PolicyAction::SUPPRESS_MESSAGING->value;
        }

        // Risk is updated **before** the case is opened, so the case is filed
        // at the level this message caused rather than the one that preceded
        // it. A reply that pushes an order to HIGH and then queues as LOW is a
        // case an operator reaches hours late.
        $assessment = null;
        if ($order !== null && $decision->riskSignal !== null) {
            $assessment = $this->risk->assess($order, $nowMillis, [
                new Signal($decision->riskSignal, $nowMillis, sprintf(
                    'the customer replied: %s',
                    $classification->primaryIntent->value,
                )),
            ]);
        }

        if ($order !== null && $decision->permits(PolicyAction::CREATE_INTERVENTION)) {
            $intervention = $this->interventions->open(
                order: $order,
                type: $decision->interventionType ?? InterventionType::CONFIRM_INTENT,
                triggerReasons: array_values(array_filter([$decision->riskSignal?->value])),
                nowMillis: $nowMillis,
                // One case per (order, message). A redelivered message resolves
                // to the case its first delivery raised.
                idempotencyKey: sprintf('inbound:%s:%s', $order->orderId, $message->deviceMessageId),
                sourceRef: $message->deviceMessageId,
                classificationIntent: $classification->primaryIntent->value,
                correlationId: $correlationId,
                notes: $classification->reasoning,
                requiresHumanApproval: $decision->requiresHumanApproval,
            );
            $interventionId = $intervention->interventionId;
            $conversation->linkIntervention($interventionId);
            $performed[] = PolicyAction::CREATE_INTERVENTION->value;
        }

        if ($decision->permits(PolicyAction::CREATE_TASK)) {
            $this->tasks->save(new Task(
                taskId: 'task_' . bin2hex(random_bytes(8)),
                orderId: $order?->orderId ?? '',
                summary: sprintf('%s from %s', $classification->primaryIntent->describe(), $customer->maskedPhone()),
                detail: $classification->rawBody,
                priority: $order?->riskLevel->warrantsIntervention() ? 'HIGH' : 'NORMAL',
                createdAtMillis: $nowMillis,
                correlationId: $correlationId,
            ));
            $performed[] = PolicyAction::CREATE_TASK->value;
        }

        // REPLY_WITH_STATUS is permitted by the policy but not performed here:
        // no ORDER_STATUS template exists, and §13 Q3 leaves open whether
        // auto-reply should be on at launch. Sending an invented reply would be
        // exactly the kind of unapproved message §7.1 forbids.
        $refusals = $decision->refusals;
        if ($decision->permits(PolicyAction::REPLY_WITH_STATUS)) {
            $refusals[] = 'no status reply was sent: no ORDER_STATUS template exists yet (catalogue Q3)';
        }

        if ($decision->permits(PolicyAction::ROUTE_TO_STAFF)) {
            $performed[] = PolicyAction::ROUTE_TO_STAFF->value;
        }

        // --- 10. record everything, including what was refused ---------------
        //
        // The row carries the reason code the **action policy** authorised, and
        // that is what every later assessment reads. One chain from message to
        // score, not two readings that can disagree.
        $this->recordMessage(
            $conversation,
            $message,
            $classification,
            $performed,
            $refusals,
            $interventionId,
            $assessment?->level->value,
            $assessment?->score,
            $nowMillis,
        );

        $this->conversations->save($conversation);

        return new InboundResult(
            $message,
            InboundOutcome::PROCESSED,
            $customer,
            $order,
            $matchMethod,
            $classification,
            $decision,
            $performed,
            $refusals,
            $interventionId,
            $conversation->conversationId,
            $assessment?->level->value,
            $assessment?->score,
        );
    }

    /**
     * Ranked order identification (§6.4).
     *
     * @return array{0:?Order,1:OrderMatchMethod,2:int}
     */
    private function identifyOrder(Customer $customer, InboundMessage $message, string $e164): array
    {
        $orders = $this->orders->forCustomer($customer->customerId);

        // Rank 1: an explicit order reference in the message text.
        foreach ($orders as $order) {
            if (stripos($message->body, $order->orderId) !== false) {
                return [$order, OrderMatchMethod::EXPLICIT_REF, 1];
            }
        }

        // Rank 2: the order of the most recent outbound message to this number.
        $lastOutbound = $this->messagesLastOutbound($e164);
        if ($lastOutbound !== null && $lastOutbound['orderId'] !== null) {
            foreach ($orders as $order) {
                if ($order->orderId === $lastOutbound['orderId']) {
                    return [$order, OrderMatchMethod::RECENT_OUTBOUND, 1];
                }
            }
        }

        // Rank 3: the customer's single active order.
        $active = array_values(array_filter(
            $orders,
            static fn (Order $o): bool => !$o->lifecycleState->isTerminal(),
        ));

        if (count($active) === 1) {
            return [$active[0], OrderMatchMethod::SINGLE_ACTIVE, 1];
        }

        if (count($active) > 1) {
            // Recorded, never resolved by guessing.
            return [null, OrderMatchMethod::AMBIGUOUS, count($active)];
        }

        return [null, OrderMatchMethod::NONE, 0];
    }

    private function buildContext(
        ?Order $order,
        OrderMatchMethod $matchMethod,
        int $candidateCount,
        string $e164,
        int $nowMillis,
    ): ClassificationContext {
        // Only a message that left the platform can have asked the customer
        // anything. One still in the outbox - gate closed, device not yet
        // reporting - gives a "YES" no meaning, and the reply goes to a person
        // rather than being read as consent to something never sent (§9.3).
        $lastOutbound = $this->messages->lastOutboundTo($e164, transmittedOnly: true);

        return new ClassificationContext(
            expectedReplyContext: ExpectedReplyContext::parse($lastOutbound['expectedReplyContext'] ?? null),
            lastOutboundAtMillis: $lastOutbound['sentAtMillis'] ?? null,
            orderState: $order?->lifecycleState ?? LifecycleState::UNKNOWN,
            riskLevel: $order?->riskLevel ?? \Rts\Domain\Order\RiskLevel::NONE,
            orderMatch: $matchMethod,
            candidateOrderCount: $candidateCount,
            nowMillis: $nowMillis,
            lastOutboundTemplateId: $lastOutbound['templateId'] ?? null,
        );
    }

    /**
     * The category of the automatic text a reply answers, when that text asks
     * the customer nothing: the first text and the status texts. Null for a
     * staff reply, the confirmation request, the cancelled text (it invites
     * an answer) or no text at all.
     */
    private function automaticTextAnswered(?string $templateId): ?TemplateCategory
    {
        if ($templateId === null || $this->templates === null) {
            return null;
        }
        $category = $this->templates->find($templateId)?->category;

        return in_array($category, [
            TemplateCategory::ORDER_CONFIRMATION,
            TemplateCategory::ORDER_PROCESSING,
            TemplateCategory::ORDER_PACKED,
            TemplateCategory::COURIER_RECEIVED,
            TemplateCategory::IN_TRANSIT,
            TemplateCategory::DELIVERED,
        ], true) ? $category : null;
    }

    private function asAcknowledgement(Classification $c): Classification
    {
        return new Classification(
            rawBody: $c->rawBody,
            normalizedBody: $c->normalizedBody,
            intents: [Intent::OTHER],
            primaryIntent: Intent::OTHER,
            confidence: 0.9,
            method: ClassificationMethod::KEYWORD,
            matchedKeywords: $c->matchedKeywords,
            matchedPatterns: $c->matchedPatterns,
            entities: $c->entities,
            expectedReplyContext: $c->expectedReplyContext,
            orderStateAtClassification: $c->orderStateAtClassification,
            riskLevelAtClassification: $c->riskLevelAtClassification,
            classifierVersion: $c->classifierVersion,
            classifiedAtMillis: $c->classifiedAtMillis,
            escalatedToHuman: false,
            reasoning: 'acknowledgement of an automatic text: no reply needed; not a confirmation of the details',
            contextEvaluated: $c->contextEvaluated,
        );
    }

    /** @return array{orderId:?string,templateId:?string,expectedReplyContext:?string,sentAtMillis:int}|null */
    private function messagesLastOutbound(string $e164): ?array
    {
        return $this->messages->lastOutboundTo($e164);
    }

    private function conversationFor(Customer $customer, ?Order $order, int $nowMillis): Conversation
    {
        $existing = $this->conversations->findFor($customer->customerId, $order?->orderId);
        if ($existing !== null) {
            return $existing;
        }

        return new Conversation(
            conversationId: 'conv_' . bin2hex(random_bytes(8)),
            customerId: $customer->customerId,
            orderId: $order?->orderId,
            createdAtMillis: $nowMillis,
            updatedAtMillis: $nowMillis,
        );
    }

    /**
     * @param list<string> $performed
     * @param list<string> $refusals
     */
    private function recordMessage(
        Conversation $conversation,
        InboundMessage $message,
        Classification $classification,
        array $performed,
        array $refusals,
        ?string $interventionId,
        ?string $resultingRiskLevel,
        ?float $resultingRiskScore,
        int $nowMillis,
    ): void {
        $this->conversations->save($conversation);
        $this->conversations->appendMessage(new ConversationMessage(
            convMessageId: 'cmsg_' . bin2hex(random_bytes(8)),
            conversationId: $conversation->conversationId,
            direction: MessageDirection::INBOUND,
            sourceRef: $message->deviceMessageId,
            body: $message->body,
            createdAtMillis: $nowMillis,
            classification: $classification,
            actionTaken: $performed === [] ? 'NONE' : implode(',', $performed),
            refusals: $refusals,
            interventionId: $interventionId,
            resultingRiskLevel: $resultingRiskLevel,
            resultingRiskScore: $resultingRiskScore,
        ));
    }
}
