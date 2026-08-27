<?php

declare(strict_types=1);

namespace Rts\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Application\App;
use Rts\Application\Clock;
use Rts\Application\Gates;
use Rts\Domain\Gateway\AccessToken;
use Rts\Domain\Gateway\AuthNonce;
use Rts\Domain\Gateway\DeviceCrypto;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\EnrolmentCode;
use Rts\Domain\Gateway\GatewayDevice;
use Rts\Infrastructure\Persistence\Database;
use Rts\Infrastructure\Sms\FakeSmsTransport;
use Rts\Tests\Support\TestDeviceKey;

/**
 * The single-use credentials underneath the gateway API.
 *
 * Enrolment codes, nonces and tokens all have the same shape of guarantee -
 * short-lived, single-use, stored so a leak of the store is not a leak of the
 * credential - and all three are what an attacker would reach for first.
 */
final class GatewayCredentialsTest extends TestCase
{
    private const NOW = 1_700_000_000_000;
    private const MINUTE = 60_000;

    private App $app;

    protected function setUp(): void
    {
        $db = Database::inMemory();
        $db->migrate();
        $this->app = new App(
            $db,
            Gates::allClosed(),
            new FakeSmsTransport(self::NOW),
            null,
            Clock::fixedAt(self::NOW),
        );
    }

    private function code(int $ttlMillis = 30 * self::MINUTE): string
    {
        $code = DeviceCrypto::randomToken(15);
        $this->app->gateway->saveEnrolmentCode(new EnrolmentCode(
            codeHash: DeviceCrypto::sha256Hex($code),
            businessId: 'biz_test',
            label: 'handset',
            registeredMsisdn: '+63000000000',
            issuedAtMillis: self::NOW,
            expiresAtMillis: self::NOW + $ttlMillis,
        ));

        return $code;
    }

    private function device(string $id = 'dev_1', DeviceStatus $status = DeviceStatus::REGISTERED): GatewayDevice
    {
        $device = new GatewayDevice(
            deviceId: $id,
            businessId: 'biz_test',
            label: 'handset',
            publicKeySpki: (new TestDeviceKey())->publicKeyBase64Url,
            deviceStatus: $status,
            deviceFingerprint: 'test',
            androidVersion: '13',
            appVersion: '0.1.0',
            simIdentityHash: 'hash',
            registeredMsisdn: '+63000000000',
            createdAtMillis: self::NOW,
        );
        $this->app->gateway->saveDevice($device);

        return $device;
    }

    // ---- enrolment codes -------------------------------------------------

    #[Test]
    public function a_code_is_redeemable_once(): void
    {
        $code = $this->code();
        $hash = DeviceCrypto::sha256Hex($code);

        $first = $this->app->gateway->redeemCode($hash, self::NOW, fn () => $this->buildDevice('dev_a'));
        self::assertNotNull($first);

        $second = $this->app->gateway->redeemCode($hash, self::NOW, fn () => $this->buildDevice('dev_b'));
        self::assertNull($second);

        self::assertCount(1, $this->app->gateway->devices());
    }

    #[Test]
    public function redemption_records_which_device_used_the_code(): void
    {
        $code = $this->code();
        $hash = DeviceCrypto::sha256Hex($code);

        $device = $this->app->gateway->redeemCode($hash, self::NOW, fn () => $this->buildDevice('dev_a'));

        $stored = $this->app->gateway->findEnrolmentCode($hash);
        self::assertTrue($stored->isUsed());
        self::assertSame(self::NOW, $stored->usedAtMillis);
        self::assertSame($device->deviceId, $stored->usedByDeviceId);
    }

    #[Test]
    public function an_expired_code_is_not_redeemable(): void
    {
        $hash = DeviceCrypto::sha256Hex($this->code(ttlMillis: self::MINUTE));

        self::assertNull($this->app->gateway->redeemCode(
            $hash,
            self::NOW + (2 * self::MINUTE),
            fn () => $this->buildDevice('dev_a'),
        ));
        self::assertSame([], $this->app->gateway->devices());
    }

    #[Test]
    public function expiry_is_exclusive_at_the_boundary(): void
    {
        $hash = DeviceCrypto::sha256Hex($this->code(ttlMillis: self::MINUTE));
        $expiresAt = self::NOW + self::MINUTE;

        // Valid up to the instant before, and not at it.
        self::assertTrue($this->app->gateway->findEnrolmentCode($hash)->isRedeemable($expiresAt - 1));
        self::assertFalse($this->app->gateway->findEnrolmentCode($hash)->isRedeemable($expiresAt));
    }

    #[Test]
    public function an_unknown_code_hash_redeems_nothing(): void
    {
        self::assertNull($this->app->gateway->redeemCode(
            DeviceCrypto::sha256Hex('never-issued'),
            self::NOW,
            fn () => $this->buildDevice('dev_a'),
        ));
    }

    #[Test]
    public function a_failed_redemption_leaves_no_device_behind(): void
    {
        // The claim and the device insert are one transaction: a redemption
        // that loses the race must not leave a half-registered device.
        $hash = DeviceCrypto::sha256Hex($this->code());
        $this->app->gateway->redeemCode($hash, self::NOW, fn () => $this->buildDevice('dev_first'));

        $this->app->gateway->redeemCode($hash, self::NOW, fn () => $this->buildDevice('dev_second'));

        self::assertNotNull($this->app->gateway->findDevice('dev_first'));
        self::assertNull($this->app->gateway->findDevice('dev_second'));
    }

    // ---- nonces ----------------------------------------------------------

    #[Test]
    public function a_nonce_is_consumable_once(): void
    {
        $this->device();
        $nonce = DeviceCrypto::randomToken();
        $this->app->gateway->saveNonce(new AuthNonce($nonce, 'dev_1', self::NOW, self::NOW + (2 * self::MINUTE)));

        self::assertNotNull($this->app->gateway->consumeNonce($nonce, 'dev_1', self::NOW));
        self::assertNull($this->app->gateway->consumeNonce($nonce, 'dev_1', self::NOW));
    }

    #[Test]
    public function an_expired_nonce_cannot_be_consumed(): void
    {
        $nonce = DeviceCrypto::randomToken();
        $this->app->gateway->saveNonce(new AuthNonce($nonce, 'dev_1', self::NOW, self::NOW + self::MINUTE));

        self::assertNull($this->app->gateway->consumeNonce($nonce, 'dev_1', self::NOW + (2 * self::MINUTE)));
        self::assertFalse($this->app->gateway->findNonce($nonce)->isConsumed());
    }

    #[Test]
    public function a_nonce_is_bound_to_one_device(): void
    {
        $nonce = DeviceCrypto::randomToken();
        $this->app->gateway->saveNonce(new AuthNonce($nonce, 'dev_1', self::NOW, self::NOW + (2 * self::MINUTE)));

        self::assertNull($this->app->gateway->consumeNonce($nonce, 'dev_other', self::NOW));
        // And it is still available to the device it belongs to.
        self::assertNotNull($this->app->gateway->consumeNonce($nonce, 'dev_1', self::NOW));
    }

    #[Test]
    public function an_unknown_nonce_consumes_nothing(): void
    {
        self::assertNull($this->app->gateway->consumeNonce(DeviceCrypto::randomToken(), 'dev_1', self::NOW));
    }

    // ---- tokens ----------------------------------------------------------

    #[Test]
    public function a_token_expires(): void
    {
        $token = new AccessToken('tok', 'dev_1', self::NOW, self::NOW + (15 * self::MINUTE));

        self::assertFalse($token->isExpired(self::NOW));
        self::assertFalse($token->isExpired(self::NOW + (15 * self::MINUTE) - 1));
        self::assertTrue($token->isExpired(self::NOW + (15 * self::MINUTE)));
    }

    #[Test]
    public function tokens_die_when_a_device_is_suspended(): void
    {
        // A suspended device must not keep operating on a token it already
        // holds - the status change is worthless if the credential outlives it.
        $this->device();
        $this->app->gateway->saveToken(new AccessToken('tok_a', 'dev_1', self::NOW, self::NOW + self::MINUTE));
        $this->app->gateway->saveToken(new AccessToken('tok_b', 'dev_1', self::NOW, self::NOW + self::MINUTE));
        $this->app->gateway->saveToken(new AccessToken('tok_other', 'dev_2', self::NOW, self::NOW + self::MINUTE));

        $revoked = $this->app->gateway->revokeTokensFor('dev_1');

        self::assertSame(2, $revoked);
        self::assertNull($this->app->gateway->findToken('tok_a'));
        self::assertNull($this->app->gateway->findToken('tok_b'));
        self::assertNotNull($this->app->gateway->findToken('tok_other'), 'another device keeps its token');
    }

    #[Test]
    public function a_token_names_exactly_one_device(): void
    {
        $this->app->gateway->saveToken(new AccessToken('tok', 'dev_1', self::NOW, self::NOW + self::MINUTE));

        self::assertSame('dev_1', $this->app->gateway->findToken('tok')->deviceId);
    }

    // ---- device records --------------------------------------------------

    #[Test]
    public function the_device_record_binds_the_public_key(): void
    {
        $key = new TestDeviceKey();
        $device = new GatewayDevice(
            deviceId: 'dev_bound',
            businessId: 'biz_test',
            label: 'handset',
            publicKeySpki: $key->publicKeyBase64Url,
            deviceStatus: DeviceStatus::REGISTERED,
            deviceFingerprint: 'test',
            androidVersion: '13',
            appVersion: '0.1.0',
            simIdentityHash: 'hash',
            registeredMsisdn: '+63000000000',
            createdAtMillis: self::NOW,
        );
        $this->app->gateway->saveDevice($device);

        self::assertSame($key->publicKeyBase64Url, $this->app->gateway->findDevice('dev_bound')->publicKeySpki);
    }

    #[Test]
    public function only_an_operator_activates_a_device(): void
    {
        $device = $this->device();
        self::assertSame(DeviceStatus::REGISTERED, $device->deviceStatus);
        self::assertFalse($device->deviceStatus->maySend());

        $device->activate('operator_1', self::NOW);
        $this->app->gateway->saveDevice($device);

        $stored = $this->app->gateway->findDevice('dev_1');
        self::assertSame(DeviceStatus::ACTIVE, $stored->deviceStatus);
        self::assertSame('operator_1', $stored->activatedBy);
        self::assertSame(self::NOW, $stored->activatedAtMillis);
        self::assertTrue($stored->deviceStatus->maySend());
    }

    #[Test]
    public function a_revoked_status_survives_a_round_trip(): void
    {
        $device = $this->device();
        $device->revoke('sim swapped');
        $this->app->gateway->saveDevice($device);

        $stored = $this->app->gateway->findDevice('dev_1');
        self::assertSame(DeviceStatus::REVOKED, $stored->deviceStatus);
        self::assertTrue($stored->isRefused());
        self::assertSame('sim swapped', $stored->suspendedReason);
    }

    #[Test]
    public function an_unreadable_status_fails_closed(): void
    {
        // A row written by a future version, or corrupted. The device must be
        // refused, not treated as the nearest-looking status.
        $this->device();
        $this->app->db->pdo->exec("UPDATE gateway_devices SET device_status = 'SOMETHING_NEW' WHERE device_id = 'dev_1'");

        self::assertTrue($this->app->gateway->findDevice('dev_1')->isRefused());
    }

    #[Test]
    public function the_device_record_carries_no_customer_or_order_data(): void
    {
        // The same boundary the device enforces with PayloadGuard, held from
        // this end. A column that could hold an order id would eventually hold
        // one.
        $columns = [];
        foreach ($this->app->db->pdo->query('PRAGMA table_info(gateway_devices)') as $column) {
            $columns[] = strtolower((string) $column['name']);
        }

        foreach (['order', 'customer', 'address', 'recipient', 'amount', 'body', 'message'] as $forbidden) {
            foreach ($columns as $column) {
                self::assertStringNotContainsString($forbidden, $column, "leaked: $column");
            }
        }
    }

    private function buildDevice(string $deviceId): GatewayDevice
    {
        return new GatewayDevice(
            deviceId: $deviceId,
            businessId: 'biz_test',
            label: 'handset',
            publicKeySpki: (new TestDeviceKey())->publicKeyBase64Url,
            deviceStatus: DeviceStatus::REGISTERED,
            deviceFingerprint: 'test',
            androidVersion: '13',
            appVersion: '0.1.0',
            simIdentityHash: 'hash',
            registeredMsisdn: '+63000000000',
            createdAtMillis: self::NOW,
        );
    }
}
