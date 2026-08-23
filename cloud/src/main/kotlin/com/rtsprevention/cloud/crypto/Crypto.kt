package com.rtsprevention.cloud.crypto

import java.security.KeyFactory
import java.security.MessageDigest
import java.security.SecureRandom
import java.security.Signature
import java.security.interfaces.ECPublicKey
import java.security.spec.X509EncodedKeySpec
import java.util.Base64

/**
 * Device proof-of-possession.
 *
 * The device holds a P-256 key generated inside the Android Keystore and marked
 * non-exportable; it proves possession by signing a nonce this server issues.
 * That is the whole authentication story, and it is why there is no permanent
 * bearer credential to steal.
 *
 * Encodings are dictated by `DeviceKeyStore.kt` on the device and must match
 * exactly:
 *
 *  - public key: **base64url, unpadded**, of the X.509 SubjectPublicKeyInfo DER
 *    (`java.security.PublicKey.getEncoded()`);
 *  - signature: **base64url, unpadded**, of the DER ECDSA signature produced by
 *    `Signature.getInstance("SHA256withECDSA")`;
 *  - the signed bytes are the **base64url-decoded nonce**, not its text.
 */
object Crypto {

    private val random = SecureRandom()
    private val encoder: Base64.Encoder = Base64.getUrlEncoder().withoutPadding()
    private val decoder: Base64.Decoder = Base64.getUrlDecoder()

    /** 32 bytes of randomness, base64url. Used for nonces, tokens and codes. */
    fun randomToken(bytes: Int = 32): String {
        val buffer = ByteArray(bytes)
        random.nextBytes(buffer)
        return encoder.encodeToString(buffer)
    }

    fun decodeBase64Url(value: String): ByteArray? = runCatching { decoder.decode(value) }.getOrNull()

    /** SHA-256, hex. Used to store enrolment codes without storing the code. */
    fun sha256Hex(value: String): String =
        MessageDigest.getInstance("SHA-256")
            .digest(value.toByteArray(Charsets.UTF_8))
            .joinToString("") { "%02x".format(it) }

    /**
     * Parses a device public key, rejecting anything that is not P-256.
     *
     * A key of the wrong curve or the wrong algorithm is a malformed
     * enrolment, not a key to accept and worry about later.
     */
    fun parseP256PublicKey(base64Url: String): ECPublicKey? {
        val der = decodeBase64Url(base64Url) ?: return null
        val key = runCatching {
            KeyFactory.getInstance("EC").generatePublic(X509EncodedKeySpec(der))
        }.getOrNull() as? ECPublicKey ?: return null
        // secp256r1 field size, in bits.
        return if (key.params.curve.field.fieldSize == 256) key else null
    }

    /**
     * Verifies SHA256withECDSA over the raw nonce bytes.
     *
     * Returns false for every failure - bad base64, malformed DER, wrong key,
     * wrong bytes. **There is no path here that returns true without a real
     * verification.**
     */
    fun verifySignature(publicKeyBase64Url: String, nonceBase64Url: String, signatureBase64Url: String): Boolean {
        val key = parseP256PublicKey(publicKeyBase64Url) ?: return false
        val nonceBytes = decodeBase64Url(nonceBase64Url) ?: return false
        val signatureBytes = decodeBase64Url(signatureBase64Url) ?: return false
        if (nonceBytes.isEmpty() || signatureBytes.isEmpty()) return false
        return runCatching {
            Signature.getInstance("SHA256withECDSA").run {
                initVerify(key)
                update(nonceBytes)
                verify(signatureBytes)
            }
        }.getOrDefault(false)
    }

    /**
     * Constant-time comparison for secrets.
     *
     * Enrolment codes are compared by hash, and a hash comparison that returns
     * early leaks how much of a guess was right.
     */
    fun constantTimeEquals(a: String, b: String): Boolean =
        MessageDigest.isEqual(a.toByteArray(Charsets.UTF_8), b.toByteArray(Charsets.UTF_8))
}
