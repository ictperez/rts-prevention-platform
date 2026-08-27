<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * Device proof-of-possession (contract §2, mirroring `cloud/.../crypto/Crypto.kt`).
 *
 * The device holds a P-256 key generated **inside** the Android Keystore and
 * marked non-exportable. It proves possession by signing a nonce this server
 * issues. That is the whole authentication story, and it is why there is no
 * permanent bearer credential on the phone to steal.
 *
 * ### The encodings are the device's, not ours
 *
 * `DeviceKeyStore.kt` dictates all three, and every one of them must match
 * exactly or authentication fails for reasons nobody can see:
 *
 *  - **public key** — base64url, **unpadded**, of the X.509 SubjectPublicKeyInfo
 *    DER (`java.security.PublicKey.getEncoded()`);
 *  - **signature** — base64url, unpadded, of the **DER** ECDSA signature from
 *    `Signature.getInstance("SHA256withECDSA")`. Not the raw r‖s pair;
 *  - **signed bytes** — the base64url-**decoded** nonce, not its text.
 *    `SyncCoordinator.kt` calls `Base64.getUrlDecoder().decode(challenge.nonce)`
 *    before signing, so a server that verified over the nonce string would
 *    reject every genuine device.
 *
 * There is no path in this class that returns true without a real
 * verification. Every failure - bad base64, malformed DER, wrong curve, wrong
 * key, wrong bytes - returns false.
 */
final class DeviceCrypto
{
    /** secp256r1, the only curve the device generates and the only one accepted. */
    private const CURVE = 'prime256v1';

    /** 32 bytes of randomness, base64url. Nonces, tokens and enrolment codes. */
    public static function randomToken(int $bytes = 32): string
    {
        return self::base64UrlEncode(random_bytes($bytes));
    }

    public static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** Null on anything that is not valid base64url - never a partial decode. */
    public static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }

        $padded = strtr($value, '-_', '+/') . str_repeat('=', (4 - (strlen($value) % 4)) % 4);
        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }

    /** SHA-256, hex. Used to store enrolment codes without storing the code. */
    public static function sha256Hex(string $value): string
    {
        return hash('sha256', $value);
    }

    /**
     * Parses a device public key, rejecting anything that is not P-256.
     *
     * A key of the wrong curve or the wrong algorithm can never authenticate,
     * so an enrolment carrying one is refused at enrolment rather than becoming
     * an unexplainable auth failure days later.
     *
     * @return \OpenSSLAsymmetricKey|null
     */
    public static function parseP256PublicKey(string $base64Url): ?\OpenSSLAsymmetricKey
    {
        $der = self::base64UrlDecode($base64Url);
        if ($der === null || $der === '') {
            return null;
        }

        // OpenSSL wants PEM; the device sends DER. Wrapping is the whole
        // conversion - the bytes are identical.
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";

        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            return null;
        }

        $details = @openssl_pkey_get_details($key);
        if ($details === false
            || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC
            || ($details['ec']['curve_name'] ?? null) !== self::CURVE
        ) {
            return null;
        }

        return $key;
    }

    /**
     * Verifies SHA256withECDSA over the raw nonce bytes.
     *
     * @param string $publicKeyBase64Url base64url SPKI, as bound at enrolment
     * @param string $nonceBase64Url the challenge exactly as issued
     * @param string $signatureBase64Url base64url of the DER signature
     */
    public static function verifySignature(
        string $publicKeyBase64Url,
        string $nonceBase64Url,
        string $signatureBase64Url,
    ): bool {
        $key = self::parseP256PublicKey($publicKeyBase64Url);
        if ($key === null) {
            return false;
        }

        $nonceBytes = self::base64UrlDecode($nonceBase64Url);
        $signatureBytes = self::base64UrlDecode($signatureBase64Url);
        if ($nonceBytes === null || $signatureBytes === null
            || $nonceBytes === '' || $signatureBytes === ''
        ) {
            return false;
        }

        // openssl_verify returns 1 valid, 0 invalid, -1 error. Only 1 passes:
        // treating -1 as anything but a failure would turn a library problem
        // into an authentication bypass.
        return @openssl_verify($nonceBytes, $signatureBytes, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Constant-time comparison for secrets.
     *
     * Enrolment codes are compared by hash, and a hash comparison that returns
     * early leaks how much of a guess was right.
     */
    public static function constantTimeEquals(string $a, string $b): bool
    {
        return hash_equals($a, $b);
    }
}
