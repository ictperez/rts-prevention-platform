package com.rtsprevention.cloud

import com.rtsprevention.cloud.crypto.Crypto
import com.rtsprevention.cloud.domain.RequestHeaders
import com.rtsprevention.cloud.store.EnrolmentCodeRecord
import com.rtsprevention.cloud.store.JournaledStore
import java.security.KeyPair
import java.security.KeyPairGenerator
import java.security.Signature
import java.security.spec.ECGenParameterSpec
import java.util.Base64
import java.util.UUID
import kotlinx.serialization.json.*

/**
 * A real P-256 keypair, used exactly as the Android Keystore uses one.
 *
 * The tests sign with a genuine private key and the server verifies with
 * `java.security` - no stubbed verifier, no "assume the signature is fine"
 * shortcut. If the encodings did not match the device's, these tests would
 * fail, which is the point of writing them this way.
 */
class TestDeviceKey {
    private val pair: KeyPair = KeyPairGenerator.getInstance("EC").apply {
        initialize(ECGenParameterSpec("secp256r1"))
    }.generateKeyPair()

    /** Base64url SPKI - exactly what `DeviceKeyStore.createKeyPair()` returns. */
    val publicKeyBase64Url: String =
        Base64.getUrlEncoder().withoutPadding().encodeToString(pair.public.encoded)

    /** Signs the base64url-decoded nonce, as `DeviceKeyStore.signNonce` does. */
    fun sign(nonceBase64Url: String): String {
        val bytes = Base64.getUrlDecoder().decode(nonceBase64Url)
        val signature = Signature.getInstance("SHA256withECDSA").apply {
            initSign(pair.private)
            update(bytes)
        }
        return Base64.getUrlEncoder().withoutPadding().encodeToString(signature.sign())
    }
}

/** Fresh headers, as the device sends them: a new key and id per request. */
fun headers(token: String? = null, deviceId: String? = null) = RequestHeaders(
    idempotencyKey = UUID.randomUUID().toString(),
    correlationId = UUID.randomUUID().toString(),
    deviceId = deviceId,
    bearerToken = token,
    appVersion = "0.1.0"
)

/** Issues a code and returns the plaintext, as the operator CLI would. */
fun JournaledStore.issueCode(
    nowMillis: Long,
    ttlMillis: Long = 30 * 60_000L,
    businessId: String = "biz_test",
    label: String = "test handset",
    msisdn: String = "+63000000000"
): String {
    val code = Crypto.randomToken(15)
    putEnrolmentCode(
        EnrolmentCodeRecord(
            codeHash = Crypto.sha256Hex(code),
            businessId = businessId,
            label = label,
            registeredMsisdn = msisdn,
            issuedAtMillis = nowMillis,
            expiresAtMillis = nowMillis + ttlMillis
        )
    )
    return code
}

fun enrolmentBody(code: String, key: TestDeviceKey) = buildJsonObject {
    put("enrolment_code", code)
    put("device_public_key", key.publicKeyBase64Url)
    put("device_fingerprint", "Xiaomi/test/TQ3A.230805.001")
    put("android_version", "13")
    put("app_version", "0.1.0")
    put("sim_identity", "sha256-of-sim-discriminator")
}

fun heartbeatBody(
    deviceId: String,
    carrierName: String? = "SMART Prepaid",
    carrierNumeric: String? = "51503",
    omit: String? = null
) = buildJsonObject {
    if (omit != "device_id") put("device_id", deviceId)
    put("reported_at", "2026-08-23T18:30:00+08:00")
    if (omit != "app_version") put("app_version", "0.1.0")
    put("android_version", "13")
    put("uptime_seconds", 3600)
    if (omit != "state") {
        putJsonObject("state") {
            put("sim_present", true)
            put("sim_identity_matches", true)
            put("network_type", "WIFI")
            put("network_connected", true)
            put("battery_level", 87)
            put("battery_charging", true)
            put("storage_available_mb", 4096)
            put("prepaid_balance", JsonNull)
            put("prepaid_balance_available", false)
            if (carrierName != null) put("sim_operator_name", carrierName) else put("sim_operator_name", JsonNull)
            if (carrierNumeric != null) put("sim_operator_numeric", carrierNumeric) else put("sim_operator_numeric", JsonNull)
        }
    }
    if (omit != "permissions") {
        putJsonObject("permissions") {
            put("sms_send", true)
            put("sms_receive", true)
            put("restricted_settings_unlocked", true)
            put("battery_optimisation_exempt", true)
        }
    }
    if (omit != "queue") {
        putJsonObject("queue") {
            put("outbound_depth", 0)
            put("outbound_oldest_age_seconds", 0)
            put("inbound_pending_upload", 0)
            put("status_pending_upload", 0)
        }
    }
    putJsonObject("counters_since_last_heartbeat") {
        put("sent", 0); put("send_failed", 0); put("delivered", 0)
        put("inbound_received", 0); put("dedup_hits", 0); put("retries", 0)
    }
    put("last_error", JsonNull)
    put("offline_duration_seconds", 0)
}

fun JsonObject.errorCode(): String? =
    (this["error"] as? JsonObject)?.get("code")?.jsonPrimitive?.contentOrNull

fun JsonObject.text(key: String): String = this[key]!!.jsonPrimitive.content
