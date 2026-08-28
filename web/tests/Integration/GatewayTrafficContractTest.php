<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Gateway\AckResult;
use Rts\Domain\Gateway\ApiErrorCode;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\Priority;
use Rts\Domain\Gateway\ReportedStatus;
use Rts\Tests\Support\AndroidPayloadGuard;
use Rts\Tests\Support\GatewayHarness;

/**
 * Contract parity with the Android gateway that already exists.
 *
 * Every assertion here was derived from device code, not from prose:
 * `CloudClient.kt` for paths and methods, `JsonCodec.kt` for what is actually
 * encoded and decoded, `Enums.kt` for the vocabulary, and `PayloadGuard.kt` for
 * what the device will refuse. Where the contract document and the device could
 * disagree the device wins, because it is the code that has to interoperate.
 *
 * The sharpest test in the file is
 * {@see a_leased_message_passes_the_devices_own_payload_guard}: it runs the
 * device's admission rules, transcribed into
 * {@see AndroidPayloadGuard}, over a real response from this application. A
 * response that looks reasonable but fails that guard would fail on a handset
 * and nowhere else.
 */
final class GatewayTrafficContractTest extends TestCase
{
    private GatewayHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new GatewayHarness();
    }

    private function lease(): array
    {
        $this->harness->enqueue();

        return $this->harness->traffic()->leaseMessages(['max' => '5'], $this->harness->headers())->body;
    }

    // ---- GET /v1/gateway/messages ----------------------------------------

    #[Test]
    public function the_lease_envelope_carries_exactly_what_decodeLease_reads(): void
    {
        $body = $this->lease();

        // JsonCodec.decodeLease reads these three keys and nothing else.
        self::assertSame(['messages', 'queue_depth_remaining', 'next_poll_after_seconds'], array_keys($body));
        self::assertIsArray($body['messages']);
        self::assertIsInt($body['queue_depth_remaining']);
        self::assertIsInt($body['next_poll_after_seconds']);
    }

    #[Test]
    public function a_leased_message_carries_every_field_toOutboundMessage_maps(): void
    {
        $message = $this->lease()['messages'][0];

        self::assertSame([
            'message_id', 'correlation_id', 'to', 'body', 'segments_expected',
            'priority', 'created_at', 'expires_at', 'lease_expires_at',
            'request_delivery_report', 'subscription_hint',
        ], array_keys($message));
    }

    #[Test]
    public function the_four_fields_the_device_dereferences_are_never_absent(): void
    {
        $message = $this->lease()['messages'][0];

        // JsonCodec.str() is `this[key]!!` - a missing key is a crash on the
        // handset, not a default. These four have no fallback path at all.
        foreach (['message_id', 'correlation_id', 'to', 'body'] as $required) {
            self::assertArrayHasKey($required, $message);
            self::assertIsString($message[$required]);
            self::assertNotSame('', $message[$required]);
        }
    }

    #[Test]
    public function the_optional_fields_have_the_types_the_device_expects(): void
    {
        $message = $this->lease()['messages'][0];

        self::assertIsInt($message['segments_expected']);
        self::assertIsString($message['priority']);
        self::assertIsBool($message['request_delivery_report']);
        // Explicitly null, not absent: "no second SIM" and "an older server
        // that never sent the key" are different facts, and the device reads
        // intOrNull either way.
        self::assertNull($message['subscription_hint']);
    }

    #[Test]
    public function every_timestamp_is_iso_8601_with_an_offset(): void
    {
        $message = $this->lease()['messages'][0];

        foreach (['created_at', 'expires_at', 'lease_expires_at'] as $field) {
            // JsonCodec.millis() parses with OffsetDateTime.parse and returns
            // null on failure, which becomes 0. For expires_at that means
            // "already expired" and the message would never be sent.
            self::assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{3})?[+-]\d{2}:\d{2}$/',
                $message[$field],
                $field . ' is not parseable by OffsetDateTime.parse',
            );
            self::assertNotNull(\Rts\Domain\Gateway\Iso8601::parse($message[$field]));
        }
    }

    #[Test]
    public function the_lease_expiry_is_after_creation_and_before_the_message_expiry(): void
    {
        $message = $this->lease()['messages'][0];

        $created = \Rts\Domain\Gateway\Iso8601::parse($message['created_at']);
        $leaseExpires = \Rts\Domain\Gateway\Iso8601::parse($message['lease_expires_at']);
        $expires = \Rts\Domain\Gateway\Iso8601::parse($message['expires_at']);

        self::assertGreaterThan($created, $leaseExpires);
        self::assertLessThanOrEqual($expires, $leaseExpires);
    }

    #[Test]
    public function a_leased_message_passes_the_devices_own_payload_guard(): void
    {
        $message = $this->lease()['messages'][0];

        self::assertTrue(
            AndroidPayloadGuard::isAcceptableOutbound($message),
            'the device would refuse this message as structurally invalid',
        );
        self::assertTrue(AndroidPayloadGuard::isCloudMessageId($message['message_id']));
    }

    #[Test]
    public function the_lease_response_carries_no_order_or_customer_data(): void
    {
        $body = $this->lease();

        // The device rejects such a payload outright rather than stripping it,
        // so a leak here is not a privacy note - it is a message that never
        // gets sent.
        self::assertSame([], AndroidPayloadGuard::findForbiddenFields($body));
    }

    #[Test]
    public function the_platform_message_id_is_never_disclosed_to_the_device(): void
    {
        // The platform mints msg_<template category>_<order id>. Handing that
        // to the device would put an order id and a template category on the
        // wire in the first field of the first message.
        $this->harness->enqueue(messageId: 'msg_ORDER_CONFIRMATION_ord_10432');

        $body = $this->harness->traffic()->leaseMessages([], $this->harness->headers())->body;
        $message = $body['messages'][0];

        // The id the device stores in its dedup ledger for a week carries
        // neither the order nor the template category.
        self::assertNotSame('msg_ORDER_CONFIRMATION_ord_10432', $message['message_id']);
        self::assertStringNotContainsString('ord_10432', $message['message_id']);
        self::assertStringNotContainsString('ORDER_CONFIRMATION', $message['message_id']);
        self::assertStringNotContainsString('ord_10432', $message['correlation_id']);

        // Identity is preserved, just not disclosed: the mapping is stored and
        // a status report still lands on the right outbox row.
        self::assertSame(
            'msg_ORDER_CONFIRMATION_ord_10432',
            $this->harness->app->gatewayQueue->findByGatewayId($message['message_id'])->outboxMessageId,
        );
    }

    // ---- POST /v1/gateway/inbound ----------------------------------------

    #[Test]
    public function the_inbound_response_has_the_three_buckets_decodeInboundAck_reads(): void
    {
        $response = $this->harness->traffic()->uploadInbound([
            'device_id' => $this->harness->deviceId,
            'messages' => [
                [
                    'device_message_id' => 'dmsg_ok',
                    'from' => '+639990000001',
                    'body' => 'ok po',
                    'received_at_device' => '2026-08-28T10:31:02+08:00',
                    'parts_count' => 1,
                    'parts_complete' => true,
                    'correlation_id' => 'cor_a',
                ],
                ['device_message_id' => 'dmsg_bad'],
            ],
        ], $this->harness->headers())->body;

        self::assertSame(['accepted', 'duplicates', 'rejected'], array_keys($response));

        // decodeInboundAck maps each bucket by `device_message_id`. An entry
        // without one is invisible to the device, which would then keep
        // re-uploading a message the platform has already answered.
        foreach (['accepted', 'duplicates', 'rejected'] as $bucket) {
            foreach ($response[$bucket] as $entry) {
                self::assertArrayHasKey('device_message_id', $entry);
                self::assertIsString($entry['device_message_id']);
            }
        }

        self::assertSame('inm_', substr($response['accepted'][0]['inbound_message_id'], 0, 4));
        self::assertSame('ACCEPTED', $response['accepted'][0]['status']);
    }

    // ---- enums ------------------------------------------------------------

    #[Test]
    public function the_ack_result_vocabulary_matches_the_device(): void
    {
        self::assertSame(
            ['ACCEPTED', 'DUPLICATE_IGNORED', 'REJECTED_EXPIRED', 'REJECTED_QUEUE_FULL', 'REJECTED_INVALID'],
            array_map(static fn (AckResult $r): string => $r->value, AckResult::cases()),
        );
    }

    #[Test]
    public function the_message_status_vocabulary_matches_the_device(): void
    {
        self::assertSame(
            [
                'SENT', 'SEND_FAILED', 'DELIVERED', 'DELIVERY_FAILED',
                'DELIVERY_UNKNOWN', 'EXPIRED', 'RETRYING', 'SEND_INDETERMINATE',
            ],
            array_map(static fn (ReportedStatus $s): string => $s->value, ReportedStatus::cases()),
        );
    }

    #[Test]
    public function the_terminal_set_matches_the_devices_isTerminal(): void
    {
        // Enums.kt: DELIVERED, DELIVERY_FAILED, DELIVERY_UNKNOWN, EXPIRED,
        // SEND_INDETERMINATE. SEND_FAILED is deliberately absent from both.
        $terminal = array_values(array_map(
            static fn (ReportedStatus $s): string => $s->value,
            array_filter(ReportedStatus::cases(), static fn (ReportedStatus $s): bool => $s->isTerminal()),
        ));

        self::assertSame(
            ['DELIVERED', 'DELIVERY_FAILED', 'DELIVERY_UNKNOWN', 'EXPIRED', 'SEND_INDETERMINATE'],
            $terminal,
        );
    }

    #[Test]
    public function the_priority_vocabulary_matches_the_device(): void
    {
        self::assertSame(
            ['HIGH', 'NORMAL', 'LOW'],
            array_map(static fn (Priority $p): string => $p->value, Priority::cases()),
        );
        // Priority.parse falls back to NORMAL for anything unrecognised.
        self::assertSame(Priority::NORMAL, Priority::parse('URGENT'));
        self::assertSame(Priority::NORMAL, Priority::parse(null));
    }

    #[Test]
    #[DataProvider('errorRetryability')]
    public function error_codes_carry_the_retryability_the_device_expects(
        ApiErrorCode $code,
        bool $retryable,
    ): void {
        // The device reads `retryable` off the wire to decide whether to back
        // off or give up, and treats an unrecognised code as non-retryable.
        self::assertSame($retryable, $code->isRetryable());
    }

    /** @return array<string,array{0:ApiErrorCode,1:bool}> */
    public static function errorRetryability(): array
    {
        return [
            'INVALID_REQUEST' => [ApiErrorCode::INVALID_REQUEST, false],
            'INVALID_TOKEN' => [ApiErrorCode::INVALID_TOKEN, true],
            'DEVICE_SUSPENDED' => [ApiErrorCode::DEVICE_SUSPENDED, false],
            'DEVICE_REVOKED' => [ApiErrorCode::DEVICE_REVOKED, false],
            'NOT_FOUND' => [ApiErrorCode::NOT_FOUND, false],
            'IDEMPOTENCY_CONFLICT' => [ApiErrorCode::IDEMPOTENCY_CONFLICT, false],
            'MESSAGE_EXPIRED' => [ApiErrorCode::MESSAGE_EXPIRED, false],
            'PAYLOAD_TOO_LARGE' => [ApiErrorCode::PAYLOAD_TOO_LARGE, false],
            'RATE_LIMITED' => [ApiErrorCode::RATE_LIMITED, true],
            'SERVER_ERROR' => [ApiErrorCode::SERVER_ERROR, true],
        ];
    }

    #[Test]
    public function a_stop_the_device_code_is_the_only_way_a_device_is_told_to_halt(): void
    {
        self::assertTrue(ApiErrorCode::DEVICE_SUSPENDED->stopsDevice());
        self::assertTrue(ApiErrorCode::DEVICE_REVOKED->stopsDevice());
        self::assertFalse(ApiErrorCode::INVALID_TOKEN->stopsDevice());
        self::assertFalse(ApiErrorCode::SERVER_ERROR->stopsDevice());
    }

    // ---- commands ---------------------------------------------------------

    #[Test]
    public function the_heartbeat_still_returns_the_empty_command_list(): void
    {
        $response = $this->harness->api()->heartbeat([
            'device_id' => $this->harness->deviceId,
            'app_version' => '0.1.0',
            'state' => ['sim_present' => true],
            'permissions' => ['sms_send' => true],
            'queue' => ['outbound_depth' => 0],
        ], $this->harness->headers());

        // The enum defines six commands, and nothing in the specification says
        // when the platform issues one. Emitting a command nobody asked for
        // would be inventing operational behaviour; the device reads the array
        // either way, so it is present and empty.
        self::assertSame([], $response->body['commands']);
        self::assertSame(DeviceStatus::ACTIVE->value, $response->body['device_status']);
    }
}
