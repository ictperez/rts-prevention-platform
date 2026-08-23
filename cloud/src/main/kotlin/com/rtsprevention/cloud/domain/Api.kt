package com.rtsprevention.cloud.domain

import com.rtsprevention.cloud.crypto.Crypto
import com.rtsprevention.cloud.store.*
import com.rtsprevention.gateway.core.contract.ApiErrorCode
import com.rtsprevention.gateway.core.contract.DeviceStatus
import com.rtsprevention.gateway.core.util.Clock
import java.time.Instant
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import kotlinx.serialization.json.*

/** What the transport should send back. */
data class ApiResult(val status: Int, val body: JsonObject)

/** Headers the contract requires on every request (§1.1). */
data class RequestHeaders(
    val idempotencyKey: String?,
    val correlationId: String?,
    val deviceId: String?,
    val bearerToken: String?,
    val appVersion: String?
)

data class ServerConfig(
    val nonceTtlSeconds: Long = 120,
    val tokenTtlSeconds: Long = 900,
    val heartbeatIntervalSeconds: Int = 60,
    val pollIntervalSeconds: Int = 15,
    val pollIdleIntervalSeconds: Int = 60,
    val maxLeaseBatch: Int = 5,
    val sendMinIntervalSeconds: Int = 8,
    val sendWindowMax: Int = 20,
    val sendWindowSeconds: Int = 1800,
    val dedupRetentionHours: Int = 168,
    val localQueueMax: Int = 500,
    val configVersion: Int = 1
)

/**
 * The four bootstrap endpoints.
 *
 * Every request shape here is taken from the device's own `CloudClient.kt` and
 * `JsonCodec.kt`, and every response key from what `JsonCodec` actually reads -
 * not from a reading of the contract document alone. Where the two could drift,
 * the device wins: it is the code that must interoperate.
 *
 * The class is deliberately transport-free. It takes a parsed body and headers
 * and returns a status and a body, so the same logic is exercised whether it is
 * called directly or over a socket.
 */
class GatewayApi(
    private val store: GatewayStore,
    private val clock: Clock,
    private val config: ServerConfig = ServerConfig()
) {

    // ---- POST /v1/devices/enrol ------------------------------------------

    fun enrol(body: JsonObject?, headers: RequestHeaders): ApiResult {
        val now = clock.nowMillis()
        if (body == null) return error(400, ApiErrorCode.INVALID_REQUEST, "malformed JSON body", headers)

        val code = body.bounded("enrolment_code", 1, 64)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "enrolment_code missing or malformed", headers)
        val publicKey = body.bounded("device_public_key", 1, 1000)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "device_public_key missing or malformed", headers)
        val fingerprint = body.bounded("device_fingerprint", 1, 200)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "device_fingerprint missing or malformed", headers)
        val androidVersion = body.bounded("android_version", 1, 40)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "android_version missing or malformed", headers)
        val appVersion = body.bounded("app_version", 1, 40)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "app_version missing or malformed", headers)
        val simIdentity = body.textOrNull("sim_identity").orEmpty()
        if (simIdentity.length > 200) {
            return error(400, ApiErrorCode.INVALID_REQUEST, "sim_identity too long", headers)
        }

        // A key that is not a P-256 SPKI can never authenticate, so enrolment
        // with one is refused now rather than becoming an unexplainable auth
        // failure later.
        if (Crypto.parseP256PublicKey(publicKey) == null) {
            return error(400, ApiErrorCode.INVALID_REQUEST, "device_public_key is not a P-256 SPKI key", headers)
        }

        val device = store.redeemCode(Crypto.sha256Hex(code), now) { record ->
            DeviceRecord(
                deviceId = "dev_" + Crypto.randomToken(9),
                businessId = record.businessId,
                label = record.label,
                publicKeySpki = publicKey,
                // REGISTERED, never ACTIVE. An operator activates a device;
                // enrolling one must not be the same act as trusting it.
                deviceStatus = DeviceStatus.REGISTERED,
                deviceFingerprint = fingerprint,
                androidVersion = androidVersion,
                appVersion = appVersion,
                simIdentityHash = simIdentity,
                registeredMsisdn = record.registeredMsisdn,
                createdAtMillis = now,
                configVersion = config.configVersion
            )
        } ?: return error(
            403, ApiErrorCode.INVALID_REQUEST,
            // One message for unknown, used and expired alike: distinguishing
            // them tells someone guessing codes which guesses were close.
            "enrolment code is not valid", headers
        )

        return ApiResult(
            200,
            buildJsonObject {
                put("device_id", device.deviceId)
                put("device_status", device.deviceStatus.name)
                put("business_id", device.businessId)
                put("sender_msisdn", device.registeredMsisdn)
                put("config", configJson())
                // The operator runs the self-test from the checklist before the
                // device carries anything.
                put("requires_self_test", true)
            }
        )
    }

    // ---- POST /v1/gateway/auth/challenge ---------------------------------

    fun challenge(body: JsonObject?, headers: RequestHeaders): ApiResult {
        val now = clock.nowMillis()
        val deviceId = body?.bounded("device_id", 1, 64)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "device_id missing or malformed", headers)

        val device = store.device(deviceId)
            ?: return error(404, ApiErrorCode.NOT_FOUND, "unknown device", headers)
        if (device.deviceStatus == DeviceStatus.REVOKED) {
            return error(403, ApiErrorCode.DEVICE_REVOKED, "device revoked", headers)
        }

        val nonce = Crypto.randomToken()
        val expiresAt = now + config.nonceTtlSeconds * 1000
        store.putNonce(NonceRecord(nonce, deviceId, now, expiresAt))

        return ApiResult(
            200,
            buildJsonObject {
                put("nonce", nonce)
                put("expires_at", iso(expiresAt))
                put("algorithm", "EC")
            }
        )
    }

    // ---- POST /v1/gateway/auth/token -------------------------------------

    fun token(body: JsonObject?, headers: RequestHeaders): ApiResult {
        val now = clock.nowMillis()
        val deviceId = body?.bounded("device_id", 1, 64)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "device_id missing or malformed", headers)
        val nonce = body.bounded("nonce", 1, 128)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "nonce missing or malformed", headers)
        val signature = body.bounded("signature", 1, 512)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "signature missing or malformed", headers)

        val device = store.device(deviceId)
            ?: return error(404, ApiErrorCode.NOT_FOUND, "unknown device", headers)
        if (device.deviceStatus == DeviceStatus.REVOKED) {
            return error(403, ApiErrorCode.DEVICE_REVOKED, "device revoked", headers)
        }

        // Consumed before verification, and consumed exactly once: a nonce that
        // fails verification is spent regardless, so a wrong signature cannot be
        // retried against the same challenge.
        store.consumeNonce(nonce, deviceId, now)
            ?: return error(401, ApiErrorCode.INVALID_TOKEN, "challenge is not valid", headers)

        if (!Crypto.verifySignature(device.publicKeySpki, nonce, signature)) {
            return error(401, ApiErrorCode.INVALID_TOKEN, "signature verification failed", headers)
        }

        val accessToken = Crypto.randomToken()
        val expiresAt = now + config.tokenTtlSeconds * 1000
        store.putToken(TokenRecord(accessToken, deviceId, now, expiresAt))

        return ApiResult(
            200,
            buildJsonObject {
                put("access_token", accessToken)
                put("expires_in", config.tokenTtlSeconds.toInt())
                put("device_status", device.deviceStatus.name)
            }
        )
    }

    // ---- POST /v1/gateway/heartbeat --------------------------------------

    fun heartbeat(body: JsonObject?, headers: RequestHeaders): ApiResult {
        val now = clock.nowMillis()
        val bearer = headers.bearerToken
            ?: return error(401, ApiErrorCode.INVALID_TOKEN, "missing bearer token", headers)

        val token = store.token(bearer)
            ?: return error(401, ApiErrorCode.INVALID_TOKEN, "unknown token", headers)
        if (token.isExpired(now)) {
            return error(401, ApiErrorCode.INVALID_TOKEN, "token expired", headers)
        }

        val device = store.device(token.deviceId)
            ?: return error(404, ApiErrorCode.NOT_FOUND, "unknown device", headers)
        if (device.deviceStatus == DeviceStatus.REVOKED) {
            return error(403, ApiErrorCode.DEVICE_REVOKED, "device revoked", headers)
        }

        val reportedDeviceId = body?.bounded("device_id", 1, 64)
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "device_id missing or malformed", headers)
        // A token authenticates one device. Reporting as another is either a
        // bug or an attempt, and both deserve refusal rather than a merge.
        if (reportedDeviceId != token.deviceId) {
            return error(403, ApiErrorCode.INVALID_REQUEST, "device_id does not match the token", headers)
        }

        val state = body["state"] as? JsonObject
            ?: return error(400, ApiErrorCode.INVALID_REQUEST, "state missing", headers)
        if (body["permissions"] !is JsonObject) {
            return error(400, ApiErrorCode.INVALID_REQUEST, "permissions missing", headers)
        }
        if (body["queue"] !is JsonObject) {
            return error(400, ApiErrorCode.INVALID_REQUEST, "queue missing", headers)
        }
        if (body.bounded("app_version", 1, 40) == null) {
            return error(400, ApiErrorCode.INVALID_REQUEST, "app_version missing or malformed", headers)
        }

        // Carrier attribution (contract §7.1). Diagnostic only - recorded, and
        // read by nothing that makes a decision. Absent or malformed is normal
        // and never a failure.
        val carrierName = state.textOrNull("sim_operator_name")?.takeIf { it.length in 1..40 }
        val carrierNumeric = state.textOrNull("sim_operator_numeric")
            ?.takeIf { it.length in 5..6 && it.all(Char::isDigit) }

        store.putDevice(
            device.copy(
                lastHeartbeatAtMillis = now,
                lastCarrierName = carrierName,
                lastCarrierNumeric = carrierNumeric,
                appVersion = body.textOrNull("app_version") ?: device.appVersion,
                androidVersion = body.textOrNull("android_version") ?: device.androidVersion
            )
        )

        return ApiResult(
            200,
            buildJsonObject {
                put("acknowledged", true)
                put("device_status", device.deviceStatus.name)
                put("server_time", iso(now))
                put("config_version", config.configVersion)
                put("config", configJson())
                // No commands in the bootstrap. The array is present because the
                // device reads it, and empty because nothing here may steer a
                // device that is not yet carrying traffic.
                put("commands", JsonArray(emptyList()))
            }
        )
    }

    // ---- helpers ---------------------------------------------------------

    private fun configJson(): JsonObject = buildJsonObject {
        put("heartbeat_interval_seconds", config.heartbeatIntervalSeconds)
        put("poll_interval_seconds", config.pollIntervalSeconds)
        put("poll_idle_interval_seconds", config.pollIdleIntervalSeconds)
        put("max_lease_batch", config.maxLeaseBatch)
        put("send_min_interval_seconds", config.sendMinIntervalSeconds)
        put("send_window_max", config.sendWindowMax)
        put("send_window_seconds", config.sendWindowSeconds)
        put("dedup_retention_hours", config.dedupRetentionHours)
        put("local_queue_max", config.localQueueMax)
    }

    private fun error(
        status: Int,
        code: ApiErrorCode,
        message: String,
        headers: RequestHeaders
    ): ApiResult = ApiResult(
        status,
        buildJsonObject {
            putJsonObject("error") {
                put("code", code.name)
                put("message", message)
                put("retryable", code.retryable)
                headers.correlationId?.let { put("correlation_id", it) }
            }
        }
    )

    private fun iso(millis: Long): String =
        Instant.ofEpochMilli(millis)
            .atZone(ZoneId.of("Asia/Manila"))
            .format(DateTimeFormatter.ISO_OFFSET_DATE_TIME)

    private fun JsonObject.textOrNull(key: String): String? =
        (this[key] as? JsonPrimitive)?.takeIf { it.isString }?.contentOrNull

    /** A string field that is present, a string, and within bounds. */
    private fun JsonObject.bounded(key: String, min: Int, max: Int): String? =
        textOrNull(key)?.takeIf { it.length in min..max }
}
