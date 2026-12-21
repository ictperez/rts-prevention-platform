<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Conversation\Conversation;
use Rts\Domain\Conversation\ConversationMessage;
use Rts\Domain\Conversation\ConversationState;
use Rts\Domain\Conversation\MessageDirection;
use Rts\Domain\Inbound\Classification;
use Rts\Domain\Inbound\ClassificationMethod;
use Rts\Domain\Inbound\ExtractedEntities;
use Rts\Domain\Inbound\Intent;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Repository\ConversationRepository;
use Rts\Domain\Template\ExpectedReplyContext;

final class PdoConversationRepository implements ConversationRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function save(Conversation $c): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO conversations (
                conversation_id, customer_id, order_id, state, assignee,
                last_inbound_at, last_outbound_at, awaiting_reply_context, awaiting_since,
                intervention_id, summary, inbound_channel_id, outbound_channel_id,
                created_at, updated_at
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(conversation_id) DO UPDATE SET
                order_id = excluded.order_id,
                state = excluded.state,
                assignee = excluded.assignee,
                last_inbound_at = excluded.last_inbound_at,
                last_outbound_at = excluded.last_outbound_at,
                awaiting_reply_context = excluded.awaiting_reply_context,
                awaiting_since = excluded.awaiting_since,
                intervention_id = excluded.intervention_id,
                summary = excluded.summary,
                updated_at = excluded.updated_at',
        )->execute([
            $c->conversationId,
            $c->customerId,
            $c->orderId,
            $c->state->value,
            $c->assignee,
            $c->lastInboundAtMillis,
            $c->lastOutboundAtMillis,
            $c->awaitingReplyContext,
            $c->awaitingSinceMillis,
            $c->interventionId,
            $c->summary,
            $c->inboundChannelId,
            $c->outboundChannelId,
            $c->createdAtMillis,
            $c->updatedAtMillis,
        ]);
    }

    public function find(string $conversationId): ?Conversation
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM conversations WHERE conversation_id = ?');
        $stmt->execute([$conversationId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrateThread($row);
    }

    public function findFor(string $customerId, ?string $orderId): ?Conversation
    {
        // Scoped to the order where there is one. A customer with two live
        // orders has two conversations, because a reply about one of them
        // filed under the other is exactly the confusion §6.4 refuses to
        // create by guessing.
        $sql = $orderId === null
            ? 'SELECT * FROM conversations WHERE customer_id = ? AND order_id IS NULL
               ORDER BY updated_at DESC LIMIT 1'
            : 'SELECT * FROM conversations WHERE customer_id = ? AND order_id = ?
               ORDER BY updated_at DESC LIMIT 1';

        $stmt = $this->db->pdo->prepare($sql);
        $stmt->execute($orderId === null ? [$customerId] : [$customerId, $orderId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrateThread($row);
    }

    public function appendMessage(ConversationMessage $m): void
    {
        $c = $m->classification;

        $this->db->pdo->prepare(
            'INSERT INTO conversation_messages (
                conv_message_id, conversation_id, direction, source_ref, body, normalized_body,
                intents, primary_intent, confidence, classification_method,
                matched_keywords, matched_patterns, extracted_entities, conversation_context,
                expected_reply_context, order_state_at_classification, risk_level_at_classification,
                classifier_version, classification_reasoning, escalated_to_human, risk_reason_code,
                action_taken, action_refusals, intervention_id,
                resulting_risk_level, resulting_risk_score, template_id, created_at
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        )->execute([
            $m->convMessageId,
            $m->conversationId,
            $m->direction->value,
            $m->sourceRef,
            $m->body,
            $c?->normalizedBody,
            $c === null ? null : json_encode($c->intentValues()),
            $c?->primaryIntent->value,
            $c?->confidence,
            $c?->method->value,
            $c === null ? null : json_encode($c->matchedKeywords),
            $c === null ? null : json_encode($c->matchedPatterns),
            $c === null ? null : json_encode($c->entities->toArray()),
            $c === null ? null : json_encode($c->contextEvaluated),
            $m->expectedReplyContext ?? $c?->expectedReplyContext->value,
            $c?->orderStateAtClassification->value,
            $c?->riskLevelAtClassification->value,
            $c?->classifierVersion,
            $c?->reasoning,
            ($c?->escalatedToHuman ?? false) ? 1 : 0,
            $this->riskCodeOf($m),
            $m->actionTaken,
            json_encode($m->refusals),
            $m->interventionId,
            $m->resultingRiskLevel,
            $m->resultingRiskScore,
            $m->templateId,
            $m->createdAtMillis,
        ]);
    }

    public function messages(string $conversationId, int $limit = 200): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM conversation_messages WHERE conversation_id = ?
             ORDER BY created_at ASC, rowid ASC LIMIT ?',
        );
        $stmt->execute([$conversationId, $limit]);

        return array_map($this->hydrateMessage(...), $stmt->fetchAll());
    }

    public function recent(int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM conversations ORDER BY updated_at DESC LIMIT ?');
        $stmt->execute([$limit]);

        return array_map($this->hydrateThread(...), $stmt->fetchAll());
    }

    public function riskSignalsForOrder(string $orderId): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT m.risk_reason_code, m.created_at, m.primary_intent, m.body
             FROM conversation_messages m
             JOIN conversations c ON c.conversation_id = m.conversation_id
             WHERE c.order_id = ? AND m.risk_reason_code IS NOT NULL
             ORDER BY m.created_at ASC',
        );
        $stmt->execute([$orderId]);

        $signals = [];
        foreach ($stmt->fetchAll() as $row) {
            $signals[] = [
                'code' => (string) $row['risk_reason_code'],
                'atMillis' => (int) $row['created_at'],
                'detail' => sprintf('the customer replied: %s', (string) $row['primary_intent']),
            ];
        }

        return $signals;
    }

    public function recentInboundMessages(int $limit = 50): array
    {
        $stmt = $this->db->pdo->prepare(
            "SELECT * FROM conversation_messages WHERE direction = 'INBOUND'
             ORDER BY created_at DESC LIMIT ?",
        );
        $stmt->execute([$limit]);

        return array_map($this->hydrateMessage(...), $stmt->fetchAll());
    }

    public function latestInbound(array $conversationIds): array
    {
        $latest = [];
        foreach (array_chunk(array_values(array_unique($conversationIds)), 400) as $chunk) {
            $stmt = $this->db->pdo->prepare(
                "SELECT conversation_id, body, created_at FROM conversation_messages
                 WHERE direction = 'INBOUND' AND conversation_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')
                 ORDER BY created_at ASC',
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll() as $row) {
                $latest[(string) $row['conversation_id']] = ['body' => (string) $row['body'], 'at' => (int) $row['created_at']];
            }
        }

        return $latest;
    }

    private function riskCodeOf(ConversationMessage $m): ?string
    {
        return $m->classification?->primaryIntent->reasonCode()?->value;
    }

    /** @param array<string,mixed> $row */
    private function hydrateThread(array $row): Conversation
    {
        return new Conversation(
            conversationId: (string) $row['conversation_id'],
            customerId: (string) $row['customer_id'],
            orderId: $row['order_id'] !== null ? (string) $row['order_id'] : null,
            state: ConversationState::from((string) $row['state']),
            assignee: $row['assignee'] !== null ? (string) $row['assignee'] : null,
            lastInboundAtMillis: $row['last_inbound_at'] !== null ? (int) $row['last_inbound_at'] : null,
            lastOutboundAtMillis: $row['last_outbound_at'] !== null ? (int) $row['last_outbound_at'] : null,
            awaitingReplyContext: $row['awaiting_reply_context'] !== null
                ? (string) $row['awaiting_reply_context']
                : null,
            awaitingSinceMillis: $row['awaiting_since'] !== null ? (int) $row['awaiting_since'] : null,
            interventionId: $row['intervention_id'] !== null ? (string) $row['intervention_id'] : null,
            summary: (string) $row['summary'],
            createdAtMillis: (int) $row['created_at'],
            updatedAtMillis: (int) $row['updated_at'],
            inboundChannelId: $row['inbound_channel_id'] !== null ? (string) $row['inbound_channel_id'] : null,
            outboundChannelId: $row['outbound_channel_id'] !== null ? (string) $row['outbound_channel_id'] : null,
        );
    }

    /** @param array<string,mixed> $row */
    private function hydrateMessage(array $row): ConversationMessage
    {
        $classification = null;
        if ($row['primary_intent'] !== null) {
            $classification = new Classification(
                rawBody: (string) $row['body'],
                normalizedBody: (string) ($row['normalized_body'] ?? ''),
                intents: array_values(array_filter(array_map(
                    static fn (string $v): ?Intent => Intent::parse($v),
                    $this->decodeList($row['intents']),
                ))),
                primaryIntent: Intent::parse((string) $row['primary_intent']) ?? Intent::UNKNOWN,
                confidence: (float) $row['confidence'],
                method: ClassificationMethod::from((string) $row['classification_method']),
                matchedKeywords: $this->decodeList($row['matched_keywords']),
                matchedPatterns: $this->decodeList($row['matched_patterns']),
                entities: ExtractedEntities::fromArray($this->decodeMap($row['extracted_entities'])),
                expectedReplyContext: ExpectedReplyContext::parse((string) $row['expected_reply_context']),
                orderStateAtClassification: LifecycleState::parse((string) $row['order_state_at_classification']),
                riskLevelAtClassification: RiskLevel::parse((string) $row['risk_level_at_classification']),
                classifierVersion: (string) $row['classifier_version'],
                classifiedAtMillis: (int) $row['created_at'],
                escalatedToHuman: (int) $row['escalated_to_human'] === 1,
                reasoning: (string) ($row['classification_reasoning'] ?? ''),
                contextEvaluated: $this->decodeMap($row['conversation_context']),
            );
        }

        return new ConversationMessage(
            convMessageId: (string) $row['conv_message_id'],
            conversationId: (string) $row['conversation_id'],
            direction: MessageDirection::from((string) $row['direction']),
            sourceRef: (string) $row['source_ref'],
            body: (string) $row['body'],
            createdAtMillis: (int) $row['created_at'],
            classification: $classification,
            actionTaken: (string) $row['action_taken'],
            refusals: array_map('strval', $this->decodeList($row['action_refusals'])),
            interventionId: $row['intervention_id'] !== null ? (string) $row['intervention_id'] : null,
            resultingRiskLevel: $row['resulting_risk_level'] !== null
                ? (string) $row['resulting_risk_level']
                : null,
            resultingRiskScore: $row['resulting_risk_score'] !== null
                ? (float) $row['resulting_risk_score']
                : null,
            templateId: $row['template_id'] !== null ? (string) $row['template_id'] : null,
            expectedReplyContext: $row['expected_reply_context'] !== null
                ? (string) $row['expected_reply_context']
                : null,
        );
    }

    /** @return list<string> */
    private function decodeList(mixed $json): array
    {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }

    /** @return array<string,mixed> */
    private function decodeMap(mixed $json): array
    {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
