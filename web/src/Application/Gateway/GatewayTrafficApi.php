<?php

declare(strict_types=1);

namespace Rts\Application\Gateway;

use Rts\Application\Clock;
use Rts\Application\InboundPipeline;
use Rts\Domain\Gateway\AckResult;
use Rts\Domain\Gateway\ApiErrorCode;
use Rts\Domain\Gateway\ApiResult;
use Rts\Domain\Gateway\DeviceCrypto;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\GatewayConfig;
use Rts\Domain\Gateway\Iso8601;
use Rts\Domain\Gateway\JsonFields;
use Rts\Domain\Gateway\QueuedMessage;
use Rts\Domain\Gateway\QueueState;
use Rts\Domain\Gateway\ReportedStatus;
use Rts\Domain\Gateway\RequestHeaders;
use Rts\Domain\Messaging\InboundMessage;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Repository\GatewayQueueRepository;
use Rts\Domain\Repository\MessageRepository;
use Rts\Domain\Repository\TaskRepository;
use Rts\Domain\Task\Task;

/**
 * The four traffic endpoints (contract §6, §8, §9).
 *
 * `GET /v1/gateway/messages`, `POST /v1/gateway/messages/ack`,
 * `POST /v1/gateway/messages/status`, `POST /v1/gateway/inbound`.
 *
 * Every field name, type and enum here was read out of the Android client -
 * `CloudClient.kt` for the paths and methods, `JsonCodec.kt` for what is
 * actually encoded and decoded - and only then checked against the contract
 * document. Where the two could differ the device wins: it is the code that has
 * to interoperate.
 *
 * ### The rule that shapes all of it
 *
 * **The gateway transports an already-authorized job.** By the time a message
 * is leasable, {@see \Rts\Application\SmsDispatcher} has recorded it, checked
 * suppression and passed the `SMS_ALLOW_SEND` gate. Nothing here decides
 * whether an RTS message should be sent, and there is no code path by which a
 * device could cause a message to exist: the queue is written by the send
 * pipeline and read by these endpoints, never the other way round.
 *
 * Symmetrically, nothing here classifies a customer's reply. An inbound upload
 * is handed straight to {@see InboundPipeline}, which owns normalization,
 * classification, intent, intervention and risk. The device is transport.
 *
 * ### Batch responses
 *
 * Contract §8 defines `accepted` / `duplicates` / `rejected` for inbound. §6.2
 * and §9 define no response body at all, and `CloudClient` reads none for
 * either - `acknowledge` and `reportStatus` both parse to `Unit`. Rather than
 * invent a third idiom, ack and status answer in §8's shape. The device ignores
 * it; it exists so an operator, a test and a curl session can tell the
 * per-item outcomes apart, which a bare 200 cannot.
 */
final class GatewayTrafficApi
{
    public const PATH_MESSAGES = '/v1/gateway/messages';
    public const PATH_ACK = '/v1/gateway/messages/ack';
    public const PATH_STATUS = '/v1/gateway/messages/status';
    public const PATH_INBOUND = '/v1/gateway/inbound';

    public function __construct(
        private readonly GatewayQueueRepository $queue,
        private readonly MessageRepository $messages,
        private readonly InboundPipeline $inbound,
        private readonly DeviceAuthenticator $auth,
        private readonly TaskRepository $tasks,
        private readonly Clock $clock,
        private readonly GatewayConfig $config = new GatewayConfig(),
        private readonly ?\Rts\Application\Gates $gates = null,
    ) {
    }

    // ---- GET /v1/gateway/messages ----------------------------------------

    /**
     * Leases up to `max` messages for the authenticated device.
     *
     * @param array<string,string> $query the parsed query string
     */
    public function leaseMessages(array $query, RequestHeaders $headers): ApiResult
    {
        $now = $this->clock->now();

        // No body, so no device_id to cross-check: the token is the only claim
        // of identity here, which is why the X-Device-Id header check inside
        // the authenticator matters on this endpoint in particular.
        $authenticated = $this->auth->authenticate($headers, null, refuseSuspended: true);
        if ($authenticated->failed()) {
            return $authenticated->failure();
        }
        $device = $authenticated->device();

        // Anything past its expiry is settled before the queue is read, so an
        // expired message is never handed out and the outbox learns about it
        // at the same moment the queue does.
        $this->settleExpired($now);

        // Only an ACTIVE device may send, so only an ACTIVE device is given
        // work. A REGISTERED device - enrolled but not yet activated by an
        // operator - gets an empty queue rather than a 403: it is waiting for
        // activation, not being told to stop forever.
        // Sending switched off on the Safety screen holds what is already
        // queued as well: the phone is given nothing until it is switched on
        // again, and anything past its expiry is settled as expired above.
        $held = $this->gates !== null && !$this->gates->smsAllowSend;
        if ($held || $device->deviceStatus !== DeviceStatus::ACTIVE) {
            return ApiResult::ok([
                'messages' => [],
                'queue_depth_remaining' => 0,
                'next_poll_after_seconds' => $this->config->pollIdleIntervalSeconds,
            ]);
        }

        $max = $this->clampMax($query['max'] ?? null);

        // `wait` is read and deliberately not honoured: long-polling would hold
        // a PHP worker open for the duration, and the device already paces
        // itself with next_poll_after_seconds. Returning immediately is always
        // contract-legal - it is what wait=0 asks for.
        // Test mode holds anything queued for a customer while it was live:
        // only texts to the test phones are handed out.
        $onlyTo = $this->gates !== null && !$this->gates->smsToAllCustomers
            ? array_values($this->gates->recipientAllowlist)
            : null;
        $leased = $this->queue->lease($device->deviceId, $max, $now, $this->config->leaseSeconds, $onlyTo);

        return ApiResult::ok([
            'messages' => array_map(static fn (QueuedMessage $m): array => $m->toWire(), $leased),
            'queue_depth_remaining' => $this->queue->availableCount($device->deviceId, $now, $onlyTo),
            // Come back promptly while there is work, slowly when there is not.
            // These are the two config values that already mean exactly this.
            'next_poll_after_seconds' => $leased === []
                ? $this->config->pollIdleIntervalSeconds
                : $this->config->pollIntervalSeconds,
        ]);
    }

    // ---- POST /v1/gateway/messages/ack -----------------------------------

    /** @param array<string,mixed>|null $body */
    public function acknowledge(?array $body, RequestHeaders $headers): ApiResult
    {
        $now = $this->clock->now();

        $prepared = $this->prepareBatch($body, 'acks', $headers);
        if ($prepared instanceof ApiResult) {
            return $prepared;
        }
        [$device, $items] = $prepared;

        $accepted = [];
        $duplicates = [];
        $rejected = [];

        foreach ($items as $item) {
            $messageId = JsonFields::bounded($item, 'message_id', 1, 128);
            $result = AckResult::parse(JsonFields::text($item, 'result'));

            if ($messageId === null) {
                $rejected[] = ['message_id' => '', 'reason' => 'MALFORMED'];
                continue;
            }
            if ($result === null) {
                // An unrecognised enum is never coerced to the nearest match
                // (contract rule 8). It is refused and surfaced.
                $rejected[] = ['message_id' => $messageId, 'reason' => 'UNKNOWN_ACK_RESULT'];
                continue;
            }

            $queued = $this->queue->findByGatewayId($messageId);
            if ($queued === null) {
                $rejected[] = ['message_id' => $messageId, 'reason' => 'UNKNOWN_MESSAGE'];
                continue;
            }
            if ($queued->deviceId !== $device->deviceId) {
                // Another device's message. Not a duplicate - answering as if
                // it were would tell this device it had been handled.
                $rejected[] = ['message_id' => $messageId, 'reason' => 'NOT_LEASED_TO_DEVICE'];
                continue;
            }

            if ($queued->ackResult !== null) {
                // Already acknowledged. Replayed acknowledgements are routine
                // after a dropped connection and must produce no second effect.
                $duplicates[] = ['message_id' => $messageId];
                continue;
            }

            if ($queued->state === QueueState::LEASED
                && $queued->leaseExpiresAtMillis !== null
                && $queued->leaseExpiresAtMillis <= $now
            ) {
                // The lease lapsed before the acknowledgement arrived. The row
                // returns to the queue and will be offered again; the device's
                // own ledger makes the redelivery safe (it will answer
                // DUPLICATE_IGNORED), so nothing is lost and nothing is sent
                // twice.
                $this->queue->releaseLease($messageId, $now);
                $rejected[] = ['message_id' => $messageId, 'reason' => 'LEASE_EXPIRED'];
                continue;
            }

            if ($queued->state !== QueueState::LEASED) {
                $rejected[] = ['message_id' => $messageId, 'reason' => 'NOT_LEASED'];
                continue;
            }

            $this->queue->acknowledge($messageId, $result, $now);
            $this->applyAckToOutbox($queued, $result);
            $accepted[] = ['message_id' => $messageId, 'result' => $result->value];
        }

        return ApiResult::ok([
            'accepted' => $accepted,
            'duplicates' => $duplicates,
            'rejected' => $rejected,
        ]);
    }

    // ---- POST /v1/gateway/messages/status --------------------------------

    /** @param array<string,mixed>|null $body */
    public function reportStatus(?array $body, RequestHeaders $headers): ApiResult
    {
        $now = $this->clock->now();

        $prepared = $this->prepareBatch($body, 'statuses', $headers);
        if ($prepared instanceof ApiResult) {
            return $prepared;
        }
        [$device, $items] = $prepared;

        $accepted = [];
        $duplicates = [];
        $rejected = [];

        foreach ($items as $item) {
            $messageId = JsonFields::bounded($item, 'message_id', 1, 128);
            $status = ReportedStatus::parse(JsonFields::text($item, 'status'));

            if ($messageId === null) {
                $rejected[] = ['message_id' => '', 'reason' => 'MALFORMED'];
                continue;
            }
            if ($status === null) {
                $rejected[] = ['message_id' => $messageId, 'reason' => 'UNKNOWN_STATUS'];
                continue;
            }

            $queued = $this->queue->findByGatewayId($messageId);
            if ($queued === null) {
                $rejected[] = ['message_id' => $messageId, 'reason' => 'UNKNOWN_MESSAGE'];
                continue;
            }
            if ($queued->deviceId !== $device->deviceId) {
                $rejected[] = ['message_id' => $messageId, 'reason' => 'NOT_LEASED_TO_DEVICE'];
                continue;
            }

            // `occurred_at` is what the device observed and is recorded as
            // reported; server receipt time is what orders events (§1, §11.7).
            $occurredAt = Iso8601::parse(JsonFields::text($item, 'occurred_at')) ?? $now;

            $isNew = $this->queue->recordStatus($messageId, $status, $device->deviceId, [
                'occurredAt' => $occurredAt,
                'reportedAt' => $now,
                'segmentsSent' => JsonFields::int($item, 'segments_sent'),
                'segmentsDelivered' => JsonFields::int($item, 'segments_delivered'),
                'platformResultCode' => JsonFields::int($item, 'platform_result_code'),
                'reason' => JsonFields::bounded($item, 'reason', 1, 500),
                'attempt' => JsonFields::int($item, 'attempt') ?? 1,
                'correlationId' => JsonFields::bounded($item, 'correlation_id', 1, 128) ?? '',
            ]);

            if (!$isNew) {
                // Contract §9: cumulative and idempotent. The same status for
                // the same message may arrive repeatedly and is applied once.
                $duplicates[] = ['message_id' => $messageId];
                continue;
            }

            $this->applyStatusToOutbox($queued, $status, $now);
            $accepted[] = ['message_id' => $messageId, 'status' => $status->value];
        }

        return ApiResult::ok([
            'accepted' => $accepted,
            'duplicates' => $duplicates,
            'rejected' => $rejected,
        ]);
    }

    // ---- POST /v1/gateway/inbound ----------------------------------------

    /** @param array<string,mixed>|null $body */
    public function uploadInbound(?array $body, RequestHeaders $headers): ApiResult
    {
        $now = $this->clock->now();

        $prepared = $this->prepareBatch($body, 'messages', $headers);
        if ($prepared instanceof ApiResult) {
            return $prepared;
        }
        [$device, $items] = $prepared;

        $accepted = [];
        $duplicates = [];
        $rejected = [];

        foreach ($items as $item) {
            $deviceMessageId = JsonFields::bounded($item, 'device_message_id', 1, 128);
            $from = JsonFields::bounded($item, 'from', 1, 32);
            // Bounded at ten concatenated segments, matching the device's own
            // PayloadGuard::MAX_BODY_CHARS. A body is not truncated to fit -
            // a truncated customer reply is a different message.
            $bodyText = JsonFields::text($item, 'body');

            if ($deviceMessageId === null || $from === null || $bodyText === null
                || $bodyText === '' || mb_strlen($bodyText) > 1600
            ) {
                // §8: `rejected` is for malformed payloads only. **Never** for
                // content the platform does not recognise - an unmatchable
                // sender and an unreadable message are both stored.
                $rejected[] = [
                    'device_message_id' => $deviceMessageId ?? '',
                    'status' => 'REJECTED',
                    'reason' => 'MALFORMED',
                ];
                continue;
            }

            $correlationId = JsonFields::bounded($item, 'correlation_id', 1, 128) ?? '';
            $claim = $this->queue->claimInbound(
                $deviceMessageId,
                $device->deviceId,
                'inm_' . DeviceCrypto::randomToken(9),
                [
                    'fromE164' => $from,
                    'receivedAtDevice' => Iso8601::parse(JsonFields::text($item, 'received_at_device')),
                    'receivedAtServer' => $now,
                    'partsCount' => JsonFields::int($item, 'parts_count') ?? 1,
                    'partsComplete' => JsonFields::bool($item, 'parts_complete') ?? true,
                    'simSubscription' => JsonFields::int($item, 'sim_subscription'),
                    'correlationId' => $correlationId,
                ],
            );

            if ($claim['outcome'] === 'WRONG_DEVICE') {
                $rejected[] = [
                    'device_message_id' => $deviceMessageId,
                    'status' => 'REJECTED',
                    'reason' => 'DEVICE_MESSAGE_ID_CLAIMED_BY_ANOTHER_DEVICE',
                ];
                continue;
            }

            if ($claim['outcome'] === 'DUPLICATE') {
                // The device is re-uploading because it never saw the last
                // acknowledgement. Answering `duplicates` lets it delete its
                // local copy, which is the whole point of the bucket.
                $duplicates[] = [
                    'device_message_id' => $deviceMessageId,
                    'inbound_message_id' => $claim['inboundMessageId'],
                    'status' => 'DUPLICATE',
                ];
                continue;
            }

            // Straight into the existing pipeline: it stores the raw body
            // before anything else can go wrong (§9.2 step 1), deduplicates on
            // this same id, and owns everything after. Nothing about intent is
            // decided here.
            $result = $this->inbound->process(
                new InboundMessage(
                    deviceMessageId: $deviceMessageId,
                    fromE164: $from,
                    // The body is passed through byte for byte. It is not
                    // normalized, trimmed or translated on the way in.
                    body: $bodyText,
                    // Server receipt time: authoritative for ordering (§11.7).
                    // What the device observed is kept on the receipt row.
                    receivedAtMillis: $now,
                    correlationId: $correlationId,
                ),
                $now,
            );

            $accepted[] = [
                'device_message_id' => $deviceMessageId,
                'inbound_message_id' => $claim['inboundMessageId'],
                'status' => 'ACCEPTED',
            ];

            // §8: a message whose multipart reassembly timed out is recorded as
            // partial and routed to a human, because half a customer's sentence
            // can invert its meaning. Whether Android reports this reliably is
            // unverified (V11), so the flag is recorded either way.
            if ((JsonFields::bool($item, 'parts_complete') ?? true) === false) {
                $this->flagPartialMessage($result, $deviceMessageId, $correlationId, $now);
            }
        }

        return ApiResult::ok([
            'accepted' => $accepted,
            'duplicates' => $duplicates,
            'rejected' => $rejected,
        ]);
    }

    // ---- helpers ---------------------------------------------------------

    /**
     * Authenticates and validates the envelope every batch endpoint shares.
     *
     * @param array<string,mixed>|null $body
     * @return ApiResult|array{0:\Rts\Domain\Gateway\GatewayDevice,1:list<array<string,mixed>>}
     */
    private function prepareBatch(?array $body, string $key, RequestHeaders $headers): ApiResult|array
    {
        if ($body === null) {
            return ApiResult::error(400, ApiErrorCode::INVALID_REQUEST, 'malformed JSON body', $headers);
        }

        $deviceId = JsonFields::bounded($body, 'device_id', 1, 64);
        if ($deviceId === null) {
            return ApiResult::error(
                400,
                ApiErrorCode::INVALID_REQUEST,
                'device_id missing or malformed',
                $headers,
            );
        }

        $authenticated = $this->auth->authenticate($headers, $deviceId, refuseSuspended: true);
        if ($authenticated->failed()) {
            return $authenticated->failure();
        }

        $items = JsonFields::objectList($body, $key);
        if ($items === null) {
            return ApiResult::error(
                400,
                ApiErrorCode::INVALID_REQUEST,
                $key . ' missing or malformed',
                $headers,
            );
        }

        if (count($items) > $this->config->maxBatchItems) {
            return ApiResult::error(
                400,
                ApiErrorCode::INVALID_REQUEST,
                $key . ' exceeds ' . $this->config->maxBatchItems . ' items',
                $headers,
            );
        }

        return [$authenticated->device(), $items];
    }

    /** `max`, clamped into 1..max_lease_batch. Unparseable falls back, never throws. */
    private function clampMax(?string $raw): int
    {
        $ceiling = $this->config->maxLeaseBatch;
        if ($raw === null || !ctype_digit($raw)) {
            return $ceiling;
        }

        return max(1, min($ceiling, (int) $raw));
    }

    /**
     * Settles anything past `expires_at`, in the queue and in the outbox.
     *
     * A stale operational message is worse than none - "your parcel arrives
     * today" delivered tomorrow costs trust - so expiry is enforced here rather
     * than left to the device to notice.
     */
    private function settleExpired(int $nowMillis): void
    {
        foreach ($this->queue->expireStale($nowMillis) as $expired) {
            $this->messages->updateStatus(
                $expired->outboxMessageId,
                MessageStatus::EXPIRED,
                'expired in the gateway queue before a device could send it',
            );
        }
    }

    private function applyAckToOutbox(QueuedMessage $queued, AckResult $result): void
    {
        // ACCEPTED and DUPLICATE_IGNORED both mean the device holds it and will
        // send it. Neither means it has been sent, so the outbox stays QUEUED
        // until a status report says otherwise.
        $status = match ($result) {
            AckResult::ACCEPTED, AckResult::DUPLICATE_IGNORED, AckResult::REJECTED_QUEUE_FULL => null,
            AckResult::REJECTED_EXPIRED => MessageStatus::EXPIRED,
            AckResult::REJECTED_INVALID => MessageStatus::SEND_FAILED,
        };

        $this->messages->appendLog(
            $queued->outboxMessageId,
            'GATEWAY_ACK',
            $result->value . ' from ' . $queued->deviceId,
        );

        if ($status !== null) {
            $this->messages->updateStatus(
                $queued->outboxMessageId,
                $status,
                'device answered ' . $result->value,
            );
        }
    }

    private function applyStatusToOutbox(QueuedMessage $queued, ReportedStatus $status, int $nowMillis): void
    {
        $this->messages->appendLog(
            $queued->outboxMessageId,
            'GATEWAY_STATUS',
            $status->value . ' from ' . $queued->deviceId,
        );

        // Contract §9: a terminal state is not overwritten by an earlier one
        // arriving late. The comparison is against the last status *this queue
        // row* applied, which is the wire vocabulary - the platform's own enum
        // draws the terminal line in a different place.
        if ($queued->lastStatus !== null && $queued->lastStatus->isTerminal()) {
            return;
        }

        $this->queue->applyStatus($queued->gatewayMessageId, $status, $nowMillis);

        $platformStatus = $status->toPlatformStatus();
        if ($platformStatus === null) {
            // RETRYING. Recorded above; nothing about the message has changed.
            return;
        }

        $this->messages->updateStatus(
            $queued->outboxMessageId,
            $platformStatus,
            $status === ReportedStatus::DELIVERY_UNKNOWN
                // Phrased so nobody reads it as a failure later.
                ? 'no delivery report inside the window - a normal outcome, not a failure'
                : 'reported by ' . $queued->deviceId,
        );
    }

    /**
     * Routes a partially reassembled inbound message to a person (§8).
     *
     * Half a customer's sentence can invert its meaning - "wala akong order"
     * truncated to "wala ako" reads as unavailability rather than a denial that
     * the order exists - so a message the device could not fully reassemble is
     * never left to a classifier alone. The flag itself is recorded on the
     * receipt row whether or not a task is raised, because whether Android
     * reports incomplete reassembly reliably is unverified (V11) and the
     * evidence has to survive that being answered either way.
     */
    private function flagPartialMessage(
        \Rts\Application\InboundResult $result,
        string $deviceMessageId,
        string $correlationId,
        int $nowMillis,
    ): void {
        $this->tasks->save(new Task(
            taskId: 'tsk_' . DeviceCrypto::randomToken(9),
            orderId: $result->order?->orderId ?? '',
            summary: 'Inbound SMS arrived incomplete - read it before acting',
            detail: 'Multipart reassembly did not complete on the device for '
                . $deviceMessageId . '. The stored body may be part of a longer '
                . 'message, so any classification of it is provisional.',
            priority: 'HIGH',
            createdAtMillis: $nowMillis,
            correlationId: $correlationId,
        ));
    }
}
