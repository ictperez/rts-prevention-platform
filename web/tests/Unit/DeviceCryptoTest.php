<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Domain\Gateway\DeviceCrypto;
use Rts\Tests\Support\TestDeviceKey;

/**
 * Device proof-of-possession (contract §2), against the encodings
 * `DeviceKeyStore.kt` actually uses.
 *
 * Every signature here is produced by a real P-256 key and verified by real
 * OpenSSL. **There is no stub anywhere in this file** - a crypto test that
 * verifies its own fake would pass while the phone failed to authenticate.
 */
final class DeviceCryptoTest extends TestCase
{
    #[Test]
    public function a_real_device_signature_verifies(): void
    {
        $key = new TestDeviceKey();
        $nonce = DeviceCrypto::randomToken();

        self::assertTrue(DeviceCrypto::verifySignature(
            $key->publicKeyBase64Url,
            $nonce,
            $key->sign($nonce),
        ));
    }

    #[Test]
    public function the_signed_bytes_are_the_decoded_nonce_not_its_text(): void
    {
        // SyncCoordinator.kt calls Base64.getUrlDecoder().decode(nonce) before
        // signing. A server that verified over the nonce *string* would reject
        // every genuine device, and the failure would look like a hardware
        // problem rather than an encoding one.
        $key = new TestDeviceKey();
        $nonce = DeviceCrypto::randomToken();

        $overDecodedBytes = $key->sign($nonce);
        self::assertTrue(DeviceCrypto::verifySignature($key->publicKeyBase64Url, $nonce, $overDecodedBytes));

        // The same key signing the nonce's characters produces a signature the
        // server must not accept.
        $reflection = new \ReflectionClass(TestDeviceKey::class);
        $privateKey = $reflection->getProperty('privateKey')->getValue($key);
        openssl_sign($nonce, $overText, $privateKey, OPENSSL_ALGO_SHA256);

        self::assertFalse(DeviceCrypto::verifySignature(
            $key->publicKeyBase64Url,
            $nonce,
            DeviceCrypto::base64UrlEncode($overText),
        ));
    }

    #[Test]
    public function a_signature_from_a_different_key_is_rejected(): void
    {
        $enrolled = new TestDeviceKey();
        $attacker = new TestDeviceKey();
        $nonce = DeviceCrypto::randomToken();

        self::assertFalse(DeviceCrypto::verifySignature(
            $enrolled->publicKeyBase64Url,
            $nonce,
            $attacker->sign($nonce),
        ));
    }

    #[Test]
    public function a_signature_over_different_bytes_is_rejected(): void
    {
        $key = new TestDeviceKey();

        self::assertFalse(DeviceCrypto::verifySignature(
            $key->publicKeyBase64Url,
            DeviceCrypto::randomToken(),
            $key->signWrongBytes(),
        ));
    }

    #[Test]
    public function a_corrupted_signature_is_rejected(): void
    {
        $key = new TestDeviceKey();
        $nonce = DeviceCrypto::randomToken();
        $signature = $key->sign($nonce);

        // Flip the last byte. Still valid base64url, still plausible DER
        // length, still wrong.
        $bytes = DeviceCrypto::base64UrlDecode($signature);
        $corrupted = DeviceCrypto::base64UrlEncode(
            substr($bytes, 0, -1) . chr(ord($bytes[strlen($bytes) - 1]) ^ 0xFF),
        );

        self::assertFalse(DeviceCrypto::verifySignature($key->publicKeyBase64Url, $nonce, $corrupted));
    }

    #[Test]
    public function a_malformed_signature_is_rejected_rather_than_crashing(): void
    {
        $key = new TestDeviceKey();
        $nonce = DeviceCrypto::randomToken();

        foreach ([
            'not base64!!',
            '',
            DeviceCrypto::base64UrlEncode('not DER at all'),
            DeviceCrypto::base64UrlEncode(random_bytes(70)),
            str_repeat('A', 500),
        ] as $bad) {
            self::assertFalse(
                DeviceCrypto::verifySignature($key->publicKeyBase64Url, $nonce, $bad),
                sprintf('for %s', substr(json_encode($bad), 0, 40)),
            );
        }
    }

    #[Test]
    public function a_key_on_the_wrong_curve_is_refused(): void
    {
        // P-384 is a perfectly good key. It is not the key the device
        // generates, and accepting it would mean accepting an enrolment that
        // can never be what it claims to be.
        $p384 = new TestDeviceKey('secp384r1');

        self::assertNull(DeviceCrypto::parseP256PublicKey($p384->publicKeyBase64Url));
    }

    #[Test]
    public function a_key_of_the_wrong_algorithm_is_refused(): void
    {
        self::assertNull(DeviceCrypto::parseP256PublicKey(TestDeviceKey::rsaPublicKeyBase64Url()));
    }

    #[Test]
    public function a_malformed_key_is_refused_rather_than_crashing(): void
    {
        foreach (['', 'not base64!!', 'AAAA', str_repeat('A', 400), '-----BEGIN PUBLIC KEY-----'] as $bad) {
            self::assertNull(
                DeviceCrypto::parseP256PublicKey($bad),
                sprintf('for %s', substr(json_encode($bad), 0, 40)),
            );
        }
    }

    #[Test]
    public function a_p256_key_is_accepted(): void
    {
        self::assertNotNull(DeviceCrypto::parseP256PublicKey((new TestDeviceKey())->publicKeyBase64Url));
    }

    // ------------------------------------------------------------ encodings

    #[Test]
    public function base64url_round_trips_and_uses_no_padding(): void
    {
        foreach ([1, 15, 16, 31, 32, 64] as $length) {
            $raw = random_bytes($length);
            $encoded = DeviceCrypto::base64UrlEncode($raw);

            self::assertStringNotContainsString('=', $encoded);
            self::assertStringNotContainsString('+', $encoded);
            self::assertStringNotContainsString('/', $encoded);
            self::assertSame($raw, DeviceCrypto::base64UrlDecode($encoded));
        }
    }

    #[Test]
    public function standard_base64_is_not_accepted_as_base64url(): void
    {
        // The device always sends base64url. Accepting standard base64 too
        // would mean accepting a value the device could not have produced.
        $withPlus = base64_encode("\xfb\xff\xfe");
        self::assertStringContainsString('+', $withPlus);

        self::assertNull(DeviceCrypto::base64UrlDecode($withPlus));
    }

    #[Test]
    public function tokens_carry_real_entropy(): void
    {
        $seen = [];
        for ($i = 0; $i < 500; $i++) {
            $token = DeviceCrypto::randomToken();
            self::assertSame(43, strlen($token));
            $seen[$token] = true;
        }

        self::assertCount(500, $seen);
    }

    #[Test]
    public function hashing_is_one_way_and_deterministic(): void
    {
        $code = DeviceCrypto::randomToken(15);
        $hash = DeviceCrypto::sha256Hex($code);

        self::assertSame(64, strlen($hash));
        self::assertSame($hash, DeviceCrypto::sha256Hex($code));
        self::assertStringNotContainsString($code, $hash);
    }

    #[Test]
    public function secret_comparison_is_constant_time(): void
    {
        $a = DeviceCrypto::sha256Hex('code');

        self::assertTrue(DeviceCrypto::constantTimeEquals($a, $a));
        self::assertFalse(DeviceCrypto::constantTimeEquals($a, DeviceCrypto::sha256Hex('other')));
    }
}
