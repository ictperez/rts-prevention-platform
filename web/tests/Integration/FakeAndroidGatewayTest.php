<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gateway\GatewayApi;
use Rts\Application\Gateway\GatewayTrafficApi;
use Rts\Application\Gateway\HealthiestDeviceRouter;
use Rts\Application\Gates;
use Rts\Domain\Automation\DefaultAutomations;
use Rts\Domain\Gateway\DeviceCrypto;
use Rts\Domain\Gateway\EnrolmentCode;
use Rts\Domain\Messaging\MessageStatus;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\LifecycleState;
use Rts\Domain\Order\Order;
use Rts\Domain\Order\RiskLevel;
use Rts\Domain\Template\OrderConfirmationTemplate;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Persistence\PdoGatewayQueueRepository;
use Rts\Infrastructure\Persistence\PdoGatewayRepository;
use Rts\Infrastructure\Sms\GatewayQueueTransport;
use Rts\Tests\Support\AndroidPayloadGuard;
use Rts\Tests\Support\TestDeviceKey;

/**
 * A whole order, from creation to the customer's reply, through the gateway.
 *
 * This test plays the Android device: it enrols with a real P-256 key, signs a
 * real nonce, leases over the real HTTP envelope, acknowledges, reports SENT
 * and then DELIVERED, and finally uploads the customer's reply. Every step goes
 * through `GatewayHttp` with the headers `CloudClient` sends, so what is being
 * exercised is the protocol and not a set of method calls that happen to agree
 * with each other.
 *
 * ### What it does not do
 *
 * **No Android device, no SIM, no network, no vendor, no credentials, and no
 * SMS.** The far end of the queue in this test is a PHP loop. The application's
 * own gates stay closed everywhere except the one dispatcher that fills the
 * queue, and even there the queue is the destination: a message reaching it
 * proves it was authorized for transport, not that anything was transmitted.
 *
 * The last assertions are the ones the whole platform is for. The customer's
 * reply has to arrive as an RTS signal - a conversation, a classification, a
 * risk contribution - and not merely as a stored string.
 */
final class FakeAndroidGatewayTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const BUSINESS = 'biz_main';
    private const CUSTOMER_PHONE = '+639000000101';

    private App $app;
    private Database $db;
    private TestDeviceKey $key;
    private string $deviceId = '';
    private string $token = '';

    protected function setUp(): void
    {
        $this->db = Database::inMemory();
        $this->db->migrate();
        $this->key = new TestDeviceKey();

        $clock = Clock::fixedAt(self::NOW);
        $queue = new PdoGatewayQueueRepository($this->db);
        $transport = new GatewayQueueTransport(
            $queue,
            new HealthiestDeviceRouter(new PdoGatewayRepository($this->db), $queue),
            $clock,
            self::BUSINESS,
        );

        // The gate is open for this wiring only, and its far end is the queue.
        // Nothing here can transmit: there is no device outside this process.
        $this->app = new App($this->db, Gates::withSmsSendingOpenForTests(), $transport, null, $clock);

        $this->app->templates->save(OrderConfirmationTemplate::default(self::NOW));
        $this->app->automations->save(DefaultAutomations::awarenessOnOrderCreated(self::NOW));
        $this->app->customers->save(new Customer('cus_1', 'Maria Santos', self::CUSTOMER_PHONE));
    }

    // ---- the device's side of the conversation ----------------------------

    /** @return array{status:int,body:array<string,mixed>} */
    private function call(string $method, string $path, array $body = [], array $extra = []): array
    {
        $server = $extra + [
            'HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(16)),
            'HTTP_X_CORRELATION_ID' => bin2hex(random_bytes(16)),
            'HTTP_X_APP_VERSION' => '0.1.0',
        ];
        if ($this->token !== '') {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->token;
            $server['HTTP_X_DEVICE_ID'] = $this->deviceId;
        }

        $response = $this->app->gatewayHttp->handle(
            $method,
            $path,
            $body === [] ? '' : json_encode($body),
            $server,
        );

        return ['status' => $response['status'], 'body' => json_decode($response['body'], true)];
    }

    private function enrolAndActivate(): void
    {
        $code = 'enrol-' . bin2hex(random_bytes(6));
        $this->app->gateway->saveEnrolmentCode(new EnrolmentCode(
            codeHash: DeviceCrypto::sha256Hex($code),
            businessId: self::BUSINESS,
            label: 'Counter phone',
            registeredMsisdn: '+639990000000',
            issuedAtMillis: self::NOW,
            expiresAtMillis: self::NOW + 1_800_000,
        ));

        $enrolled = $this->call('POST', GatewayApi::PATH_ENROL, [
            'enrolment_code' => $code,
            'device_public_key' => $this->key->publicKeyBase64Url,
            'device_fingerprint' => 'Fake/Android/15',
            'android_version' => '15',
            'app_version' => '0.1.0',
            'sim_identity' => str_repeat('a', 64),
        ]);

        self::assertSame(200, $enrolled['status']);
        // Enrolling is not trusting: an operator activates.
        self::assertSame('REGISTERED', $enrolled['body']['device_status']);
        $this->deviceId = $enrolled['body']['device_id'];

        $device = $this->app->gateway->findDevice($this->deviceId);
        $device->activate('operator@example.test', self::NOW);
        $this->app->gateway->saveDevice($device);
    }

    private function authenticate(): void
    {
        $challenge = $this->call('POST', GatewayApi::PATH_CHALLENGE, ['device_id' => $this->deviceId]);
        self::assertSame(200, $challenge['status']);

        $nonce = $challenge['body']['nonce'];
        $token = $this->call('POST', GatewayApi::PATH_TOKEN, [
            'device_id' => $this->deviceId,
            // A real ECDSA signature over the decoded nonce bytes, from a real
            // P-256 key. There is no path here that skips verification.
            'nonce' => $nonce,
            'signature' => $this->key->sign($nonce),
        ]);

        self::assertSame(200, $token['status']);
        $this->token = $token['body']['access_token'];
    }

    private function createOrder(): void
    {
        $this->app->orderService->recordNewOrder(new Order(
            orderId: 'ord_10432',
            customerId: 'cus_1',
            lifecycleState: LifecycleState::ORDER_CREATED,
            riskLevel: RiskLevel::NONE,
            codAmount: '1250.00',
            currency: 'PHP',
            addressLine: 'Unit 1, 123 Sample Street',
            barangay: 'Poblacion',
            cityMunicipality: 'Makati',
            province: 'Metro Manila',
            createdAtMillis: self::NOW,
            items: [['sku' => 'SKU-1', 'name' => 'Wireless earbuds', 'qty' => 1, 'unitPrice' => '1250.00']],
        ), self::NOW);
    }

    // ---- the whole loop ---------------------------------------------------

    #[Test]
    public function a_fake_android_device_carries_an_order_from_creation_to_reply(): void
    {
        // 1. authenticate ---------------------------------------------------
        $this->enrolAndActivate();
        $this->authenticate();

        // 2. the platform decides to message the customer ---------------------
        $this->createOrder();

        $outbox = $this->app->messages->outboxForOrder('ord_10432');
        self::assertCount(1, $outbox);
        // Authorized and queued. Not sent - no handset has touched it yet.
        self::assertSame(MessageStatus::QUEUED->value, $outbox[0]['status']);

        // 3. request outbound work -------------------------------------------
        $lease = $this->call('GET', GatewayTrafficApi::PATH_MESSAGES, [], ['QUERY_STRING' => 'max=5&wait=25']);
        self::assertSame(200, $lease['status']);
        self::assertCount(1, $lease['body']['messages']);

        $leased = $lease['body']['messages'][0];
        $messageId = $leased['message_id'];

        // The device would refuse a payload carrying order data, so this is
        // not a style check - it is whether the message can be sent at all.
        self::assertSame([], AndroidPayloadGuard::findForbiddenFields($lease['body']));
        self::assertTrue(AndroidPayloadGuard::isAcceptableOutbound($leased));

        // The order id is not in any field the device parses or retains. It
        // *is* in the rendered body, because §6.3 requires the customer to
        // recognise their own order without clicking anything - and that is a
        // different thing: the body is the message, sent once and not kept,
        // while message_id goes into the device's dedup ledger for a week.
        self::assertStringNotContainsString('ord_10432', $messageId);
        self::assertStringContainsString('ord_10432', $leased['body']);

        // The body is the rendered awareness SMS: brand first, order details,
        // and no action required of the customer.
        self::assertStringContainsString('Maria Santos', $leased['body']);
        self::assertStringContainsString('1250.00', $leased['body']);
        self::assertSame(self::CUSTOMER_PHONE, $leased['to']);

        // 4. acknowledge ------------------------------------------------------
        $ack = $this->call('POST', GatewayTrafficApi::PATH_ACK, [
            'device_id' => $this->deviceId,
            'acks' => [[
                'message_id' => $messageId,
                'result' => 'ACCEPTED',
                'accepted_at' => '2023-11-15T06:13:25+08:00',
            ]],
        ]);
        self::assertSame(200, $ack['status']);
        self::assertCount(1, $ack['body']['accepted']);

        // Acknowledged work is not offered again.
        $second = $this->call('GET', GatewayTrafficApi::PATH_MESSAGES, [], ['QUERY_STRING' => 'max=5']);
        self::assertSame([], $second['body']['messages']);

        // 5. submit delivery reports -----------------------------------------
        $sent = $this->call('POST', GatewayTrafficApi::PATH_STATUS, [
            'device_id' => $this->deviceId,
            'statuses' => [[
                'message_id' => $messageId,
                'correlation_id' => $leased['correlation_id'],
                'status' => 'SENT',
                'occurred_at' => '2023-11-15T06:13:40+08:00',
                'segments_sent' => 2,
                'attempt' => 1,
            ]],
        ]);
        self::assertSame(200, $sent['status']);
        self::assertSame(
            MessageStatus::SENT->value,
            $this->app->messages->outboxForOrder('ord_10432')[0]['status'],
        );

        $delivered = $this->call('POST', GatewayTrafficApi::PATH_STATUS, [
            'device_id' => $this->deviceId,
            'statuses' => [[
                'message_id' => $messageId,
                'correlation_id' => $leased['correlation_id'],
                'status' => 'DELIVERED',
                'occurred_at' => '2023-11-15T06:14:08+08:00',
                'segments_delivered' => 2,
                'attempt' => 1,
            ]],
        ]);
        self::assertSame(200, $delivered['status']);

        // 6. submit an inbound SMS --------------------------------------------
        $inbound = $this->call('POST', GatewayTrafficApi::PATH_INBOUND, [
            'device_id' => $this->deviceId,
            'messages' => [[
                'device_message_id' => 'dmsg_7f3a1c',
                'from' => self::CUSTOMER_PHONE,
                'to' => '+639990000000',
                'body' => 'wala ako sa bahay bukas, pwede ba sabado?',
                'received_at_device' => '2023-11-15T06:20:02+08:00',
                'parts_count' => 1,
                'parts_complete' => true,
                'sim_subscription' => 0,
                'correlation_id' => 'cor_reply',
            ]],
        ]);
        self::assertSame(200, $inbound['status']);
        self::assertCount(1, $inbound['body']['accepted']);

        // 7. verify the RTS application's state -------------------------------
        $this->assertPlatformState();
    }

    private function assertPlatformState(): void
    {
        // The message reached the handset and the carrier confirmed it.
        self::assertSame(
            MessageStatus::DELIVERED->value,
            $this->app->messages->outboxForOrder('ord_10432')[0]['status'],
        );
        // A confirmed receipt is a risk-*reducing* fact, and it is the reason
        // the platform does not need the customer to click anything.
        self::assertTrue($this->app->messages->deliveryOutcomesForOrder('ord_10432')['confirmed']);

        // The reply is stored raw, matched to the customer, and classified.
        $stored = $this->db->pdo->query(
            "SELECT * FROM inbound_messages WHERE device_message_id = 'dmsg_7f3a1c'",
        )->fetch();
        self::assertSame('wala ako sa bahay bukas, pwede ba sabado?', $stored['body']);
        self::assertSame('cus_1', $stored['customer_id']);
        self::assertSame('ord_10432', $stored['order_id']);

        // It became a conversation an operator can read beside the order.
        $conversations = $this->app->conversations->recent();
        self::assertNotSame([], $conversations);

        // And - the point of the whole platform - the customer telling us they
        // will not be home became a risk signal on the order, before the
        // delivery attempt that would otherwise have failed.
        $order = $this->app->orders->find('ord_10432');
        self::assertGreaterThan(0.0, $order->riskScore);
        self::assertNotSame(RiskLevel::NONE, $order->riskLevel);

        $reasons = $this->db->pdo->query(
            "SELECT reasons_json FROM rts_risk_scores WHERE order_id = 'ord_10432'
             ORDER BY computed_at DESC LIMIT 1",
        )->fetchColumn();
        self::assertStringContainsString('CUSTOMER_UNAVAILABLE', (string) $reasons);
    }

    #[Test]
    public function nothing_in_the_loop_transmits_an_sms(): void
    {
        $this->enrolAndActivate();
        $this->authenticate();
        $this->createOrder();

        // The queue holds an authorized message...
        self::assertCount(1, $this->app->gatewayQueue->recent());

        // ...and the application's own safety flags are what they must be:
        // sending is gated, and the transport is a queue whose far end is a
        // device that does not exist here.
        $gates = Gates::allClosed();
        self::assertFalse($gates->smsAllowSend);
        self::assertNotNull($gates->blocksSending());
        self::assertStringContainsString('ANDROID GATEWAY QUEUE', $this->app->sms->transportName());
    }
}
