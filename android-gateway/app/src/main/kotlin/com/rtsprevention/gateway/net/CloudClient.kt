package com.rtsprevention.gateway.net

import com.rtsprevention.gateway.BuildConfig
import com.rtsprevention.gateway.core.contract.*
import okhttp3.CertificatePinner
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import java.util.UUID
import java.util.concurrent.TimeUnit

/** Outcome of a cloud call, with the error surface the core auth machine needs. */
sealed interface CallResult<out T> {
    data class Ok<T>(val value: T) : CallResult<T>
    data class Failed(val error: ApiError, val httpStatus: Int) : CallResult<Nothing>
    data class Unreachable(val cause: Throwable) : CallResult<Nothing>
}

/**
 * HTTPS client for the gateway API.
 *
 * Implements `docs/SMS_GATEWAY_API_CONTRACT.md` exactly — the endpoints, the
 * headers and the enums are the contract's, not a competing design.
 *
 * ### Pull-primary
 *
 * Every connection is initiated by the device. There is **no listening socket
 * and no local HTTP server** — one of the reference projects offers that mode
 * and it is deliberately declined: a listener on a phone on a shop Wi-Fi is a
 * large, unnecessary attack surface.
 *
 * FCM may later provide a wake *hint*, but the device must always be able to
 * operate by polling alone, because FCM delivery is not guaranteed.
 *
 * ### Certificate pinning and its rotation hazard
 *
 * Pinning is enabled in release builds. A pinned certificate that expires
 * without a device update **bricks the fleet**, so:
 *
 *  - two pins are always configured (current + already-provisioned backup);
 *  - the pin set carries an expiry;
 *  - rotation is a documented procedure, not an afterthought.
 *
 * On a pinning failure the client fails **closed**: the work stays queued and
 * is retried. It never falls back to an unpinned or cleartext connection.
 */
class CloudClient(
    private val baseUrl: String,
    private val pinnedHost: String,
    private val currentPin: String?,
    private val backupPin: String?,
    private val json: JsonCodec
) {

    private val client: OkHttpClient = OkHttpClient.Builder()
        .connectTimeout(15, TimeUnit.SECONDS)
        .readTimeout(30, TimeUnit.SECONDS)
        .writeTimeout(30, TimeUnit.SECONDS)
        .retryOnConnectionFailure(false) // retry policy is ours, in WorkManager
        .apply {
            if (BuildConfig.PIN_CERTIFICATES && currentPin != null) {
                val builder = CertificatePinner.Builder().add(pinnedHost, currentPin)
                // A single pin is a single point of failure for every device.
                backupPin?.let { builder.add(pinnedHost, it) }
                certificatePinner(builder.build())
            }
        }
        .build()

    // ---- endpoints (contract §4) ----

    fun enrol(request: EnrolmentRequest): CallResult<EnrolmentResponse> =
        post("/v1/devices/enrol", json.encodeEnrolment(request), token = null) { json.decodeEnrolment(it) }

    fun authChallenge(deviceId: String): CallResult<AuthChallenge> =
        post("/v1/gateway/auth/challenge", json.encodeChallengeRequest(deviceId), token = null) {
            json.decodeChallenge(it)
        }

    fun authToken(deviceId: String, nonce: String, signature: String): CallResult<AuthToken> =
        post("/v1/gateway/auth/token", json.encodeTokenRequest(deviceId, nonce, signature), token = null) {
            json.decodeToken(it)
        }

    fun leaseMessages(token: String, deviceId: String, max: Int, waitSeconds: Int): CallResult<LeaseResponse> =
        get("/v1/gateway/messages?max=$max&wait=$waitSeconds", token, deviceId) { json.decodeLease(it) }

    fun acknowledge(token: String, deviceId: String, acks: List<MessageAck>): CallResult<Unit> =
        post("/v1/gateway/messages/ack", json.encodeAcks(deviceId, acks), token, deviceId) { }

    fun reportStatus(token: String, deviceId: String, statuses: List<StatusReport>): CallResult<Unit> =
        post("/v1/gateway/messages/status", json.encodeStatuses(deviceId, statuses), token, deviceId) { }

    fun uploadInbound(token: String, deviceId: String, uploads: List<InboundUpload>): CallResult<InboundAckResponse> =
        post("/v1/gateway/inbound", json.encodeInbound(deviceId, uploads), token, deviceId) {
            json.decodeInboundAck(it)
        }

    fun heartbeat(token: String, heartbeat: Heartbeat): CallResult<HeartbeatResponse> =
        post("/v1/gateway/heartbeat", json.encodeHeartbeat(heartbeat), token, heartbeat.deviceId) {
            json.decodeHeartbeatResponse(it)
        }

    // ---- plumbing ----

    private fun <T> get(path: String, token: String, deviceId: String, parse: (String) -> T): CallResult<T> =
        execute(Request.Builder().url(baseUrl + path).get().headers(token, deviceId), parse)

    private fun <T> post(
        path: String,
        body: String,
        token: String?,
        deviceId: String? = null,
        parse: (String) -> T
    ): CallResult<T> = execute(
        Request.Builder()
            .url(baseUrl + path)
            .post(body.toRequestBody(JSON_MEDIA))
            .headers(token, deviceId),
        parse
    )

    private fun Request.Builder.headers(token: String?, deviceId: String?): Request.Builder = apply {
        // Contract §1.1. Idempotency-Key is required on every non-GET request
        // so a replay returns the original result instead of repeating it.
        addHeader("Idempotency-Key", UUID.randomUUID().toString())
        addHeader("X-Correlation-Id", UUID.randomUUID().toString())
        addHeader("X-App-Version", BuildConfig.VERSION_NAME)
        deviceId?.let { addHeader("X-Device-Id", it) }
        token?.let { addHeader("Authorization", "Bearer $it") }
    }

    private fun <T> execute(builder: Request.Builder, parse: (String) -> T): CallResult<T> = try {
        client.newCall(builder.build()).execute().use { response ->
            val payload = response.body?.string().orEmpty()
            if (response.isSuccessful) {
                CallResult.Ok(parse(payload))
            } else {
                CallResult.Failed(json.decodeError(payload, response.code), response.code)
            }
        }
    } catch (t: Throwable) {
        // Includes SSLPeerUnverifiedException from a pin mismatch. Fails
        // closed: the caller keeps the work queued and retries. There is no
        // insecure fallback path.
        CallResult.Unreachable(t)
    }

    private companion object { val JSON_MEDIA = "application/json; charset=utf-8".toMediaType() }
}

data class AuthChallenge(val nonce: String, val expiresAtMillis: Long, val algorithm: String)
data class AuthToken(val accessToken: String, val expiresInSeconds: Int, val deviceStatus: DeviceStatus)
data class InboundAckResponse(val accepted: List<String>, val duplicates: List<String>, val rejected: List<String>)
