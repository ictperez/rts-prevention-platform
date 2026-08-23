package com.rtsprevention.gateway.net

import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import java.security.KeyPairGenerator
import java.security.KeyStore
import java.security.Signature
import java.util.Base64

/**
 * Device credential held in the Android Keystore.
 *
 * The private key is generated **inside** the Keystore and is marked
 * non-exportable. It never appears in application memory, never reaches
 * storage the app can read, and cannot be extracted by dumping app data.
 *
 * This is why there is no permanent bearer API key: a static token on a phone
 * is replayable indefinitely once copied and cannot be revoked faster than it
 * can be exfiltrated. Proof of possession of a hardware-held key cannot be
 * replayed off-device.
 *
 * **NEEDS VERIFICATION (V-Keystore):** whether the target device provides
 * hardware-backed key storage and attestation. Without hardware backing this
 * still works, at reduced assurance — and that reduction must be recorded, not
 * assumed away.
 */
class DeviceKeyStore(private val alias: String = "rts_gateway_device_key") {

    private val keyStore: KeyStore = KeyStore.getInstance(ANDROID_KEYSTORE).apply { load(null) }

    fun hasKey(): Boolean = keyStore.containsAlias(alias)

    /** Generates the device keypair. Returns the Base64 SPKI public key. */
    fun createKeyPair(): String {
        val generator = KeyPairGenerator.getInstance(KeyProperties.KEY_ALGORITHM_EC, ANDROID_KEYSTORE)
        val spec = KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_SIGN)
            .setAlgorithmParameterSpec(java.security.spec.ECGenParameterSpec("secp256r1"))
            .setDigests(KeyProperties.DIGEST_SHA256)
            // Not user-authentication bound: the gateway runs unattended.
            .setUserAuthenticationRequired(false)
            .build()
        generator.initialize(spec)
        val pair = generator.generateKeyPair()
        return Base64.getUrlEncoder().withoutPadding().encodeToString(pair.public.encoded)
    }

    fun publicKeyBase64(): String? {
        val cert = keyStore.getCertificate(alias) ?: return null
        return Base64.getUrlEncoder().withoutPadding().encodeToString(cert.publicKey.encoded)
    }

    /**
     * Signs a cloud-issued nonce.
     *
     * This is the whole authentication exchange from the device's side: the
     * cloud proves nothing to us beyond TLS, and we prove possession of a key
     * that cannot leave this handset.
     */
    fun signNonce(nonce: ByteArray): String {
        val entry = keyStore.getEntry(alias, null) as? KeyStore.PrivateKeyEntry
            ?: error("device key missing; re-enrolment required")
        val signature = Signature.getInstance("SHA256withECDSA").apply {
            initSign(entry.privateKey)
            update(nonce)
        }
        return Base64.getUrlEncoder().withoutPadding().encodeToString(signature.sign())
    }

    /** Used on revocation and on ROTATE_CREDENTIAL. */
    fun deleteKey() { if (keyStore.containsAlias(alias)) keyStore.deleteEntry(alias) }

    private companion object { const val ANDROID_KEYSTORE = "AndroidKeyStore" }
}
