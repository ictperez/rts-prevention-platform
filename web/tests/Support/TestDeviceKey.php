<?php

declare(strict_types=1);

namespace Rts\Tests\Support;

use Rts\Domain\Gateway\DeviceCrypto;

/**
 * A stand-in for the Android device's Keystore key.
 *
 * A **real** P-256 keypair producing **real** SHA256withECDSA signatures over
 * the base64url-decoded nonce, in the encodings `DeviceKeyStore.kt` uses. It is
 * the Kotlin `TestDeviceKey` in PHP, and it exists so authentication is tested
 * as it actually happens rather than through a stub that agrees with itself.
 *
 * There is no method here that produces a signature the server would accept
 * without verifying it.
 */
final class TestDeviceKey
{
    private \OpenSSLAsymmetricKey $privateKey;

    public readonly string $publicKeyBase64Url;

    public function __construct(string $curve = 'prime256v1')
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => $curve,
        ]);

        if ($key === false) {
            throw new \RuntimeException('could not generate a test key on curve ' . $curve);
        }

        $this->privateKey = $key;
        $this->publicKeyBase64Url = self::spkiBase64Url($key);
    }

    /** Signs the nonce exactly as the device does: decode, then sign the bytes. */
    public function sign(string $nonceBase64Url): string
    {
        $bytes = DeviceCrypto::base64UrlDecode($nonceBase64Url);
        if ($bytes === null) {
            throw new \InvalidArgumentException('nonce is not base64url');
        }

        openssl_sign($bytes, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return DeviceCrypto::base64UrlEncode($signature);
    }

    /** A signature over different bytes - structurally valid, semantically wrong. */
    public function signWrongBytes(): string
    {
        openssl_sign(random_bytes(32), $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return DeviceCrypto::base64UrlEncode($signature);
    }

    private static function spkiBase64Url(\OpenSSLAsymmetricKey $key): string
    {
        $pem = openssl_pkey_get_details($key)['key'];
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $pem), true);

        return DeviceCrypto::base64UrlEncode((string) $der);
    }

    /** An RSA key: the wrong algorithm entirely. */
    public static function rsaPublicKeyBase64Url(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);

        return self::spkiBase64Url($key);
    }
}
