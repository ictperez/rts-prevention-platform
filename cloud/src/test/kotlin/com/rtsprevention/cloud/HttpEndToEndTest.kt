package com.rtsprevention.cloud

import com.rtsprevention.cloud.domain.GatewayApi
import com.rtsprevention.cloud.http.HttpApi
import com.rtsprevention.cloud.store.JournaledStore
import com.rtsprevention.gateway.core.util.Clock
import com.sun.net.httpserver.HttpServer
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.util.UUID
import kotlin.test.*
import kotlinx.serialization.json.*
import org.junit.jupiter.api.AfterAll
import org.junit.jupiter.api.BeforeAll
import org.junit.jupiter.api.DisplayName
import org.junit.jupiter.api.TestInstance

/**
 * The same four endpoints over a real socket.
 *
 * This is where the parts the direct tests cannot see are exercised: HTTP
 * status codes, headers, the idempotency replay path, and the JSON actually
 * crossing the wire. The client here sends exactly the headers `CloudClient.kt`
 * sends.
 */
@TestInstance(TestInstance.Lifecycle.PER_CLASS)
@DisplayName("Cloud bootstrap over HTTP")
class HttpEndToEndTest {

    private lateinit var server: HttpServer
    private lateinit var base: String
    private val store = JournaledStore()
    private val clock = Clock { System.currentTimeMillis() }
    private val http: HttpClient = HttpClient.newHttpClient()
    private val key = TestDeviceKey()

    @BeforeAll
    fun start() {
        // Port 0: the OS picks a free one, so the suite cannot collide with
        // anything already listening.
        server = HttpApi(GatewayApi(store, clock), store, clock).start(0, "127.0.0.1")
        base = "http://127.0.0.1:${server.address.port}"
    }

    @AfterAll
    fun stop() = server.stop(0)

    private data class Reply(val status: Int, val body: JsonObject)

    private fun post(
        path: String,
        body: JsonObject?,
        token: String? = null,
        deviceId: String? = null,
        idempotencyKey: String? = UUID.randomUUID().toString(),
        method: String = "POST"
    ): Reply {
        val builder = HttpRequest.newBuilder(URI.create(base + path))
            .method(
                method,
                if (body == null) HttpRequest.BodyPublishers.noBody()
                else HttpRequest.BodyPublishers.ofString(body.toString())
            )
            .header("Content-Type", "application/json")
            .header("X-Correlation-Id", UUID.randomUUID().toString())
            .header("X-App-Version", "0.1.0")
        idempotencyKey?.let { builder.header("Idempotency-Key", it) }
        deviceId?.let { builder.header("X-Device-Id", it) }
        token?.let { builder.header("Authorization", "Bearer $it") }

        val response = http.send(builder.build(), HttpResponse.BodyHandlers.ofString())
        val parsed = runCatching { Json.parseToJsonElement(response.body()).jsonObject }
            .getOrElse { JsonObject(emptyMap()) }
        return Reply(response.statusCode(), parsed)
    }

    private fun enrolAndAuthenticate(): Pair<String, String> {
        val code = store.issueCode(clock.nowMillis())
        val enrolment = post("/v1/devices/enrol", enrolmentBody(code, key))
        assertEquals(200, enrolment.status, "enrolment failed: ${enrolment.body}")
        val deviceId = enrolment.body.text("device_id")

        val challenge = post("/v1/gateway/auth/challenge", buildJsonObject { put("device_id", deviceId) })
        val nonce = challenge.body.text("nonce")
        val token = post(
            "/v1/gateway/auth/token",
            buildJsonObject {
                put("device_id", deviceId); put("nonce", nonce); put("signature", key.sign(nonce))
            }
        )
        assertEquals(200, token.status, "token failed: ${token.body}")
        return deviceId to token.body.text("access_token")
    }

    @Test
    fun `the full enrol, authenticate and heartbeat sequence works over HTTP`() {
        val (deviceId, token) = enrolAndAuthenticate()

        val heartbeat = post("/v1/gateway/heartbeat", heartbeatBody(deviceId), token = token, deviceId = deviceId)

        assertEquals(200, heartbeat.status)
        assertTrue(heartbeat.body.getValue("acknowledged").jsonPrimitive.boolean)
        assertEquals("REGISTERED", heartbeat.body.text("device_status"))
        assertNotNull(store.device(deviceId)!!.lastHeartbeatAtMillis)
    }

    @Test
    fun `a replayed request returns the original result without repeating the effect`() {
        val code = store.issueCode(clock.nowMillis())
        val key = TestDeviceKey()
        val idempotencyKey = UUID.randomUUID().toString()

        val first = post("/v1/devices/enrol", enrolmentBody(code, key), idempotencyKey = idempotencyKey)
        assertEquals(200, first.status)
        val before = store.devices().size

        // The device retries after a lost response. It must get the same device
        // id back, and must not enrol a second time.
        val replay = post("/v1/devices/enrol", enrolmentBody(code, key), idempotencyKey = idempotencyKey)

        assertEquals(200, replay.status)
        assertEquals(first.body.text("device_id"), replay.body.text("device_id"))
        assertEquals(before, store.devices().size, "a replay must not create a second device")
    }

    @Test
    fun `the same idempotency key on a different endpoint is a conflict`() {
        val (deviceId, _) = enrolAndAuthenticate()
        val idempotencyKey = UUID.randomUUID().toString()

        assertEquals(
            200,
            post("/v1/gateway/auth/challenge", buildJsonObject { put("device_id", deviceId) }, idempotencyKey = idempotencyKey).status
        )
        val reused = post("/v1/devices/enrol", enrolmentBody("whatever", key), idempotencyKey = idempotencyKey)

        assertEquals(409, reused.status)
        assertEquals("IDEMPOTENCY_CONFLICT", reused.body.errorCode())
    }

    @Test
    fun `a request without an idempotency key is refused`() {
        val result = post(
            "/v1/gateway/auth/challenge",
            buildJsonObject { put("device_id", "dev_anything") },
            idempotencyKey = null
        )

        assertEquals(400, result.status)
        assertEquals("INVALID_REQUEST", result.body.errorCode())
    }

    @Test
    fun `unparseable JSON is refused rather than treated as empty`() {
        val request = HttpRequest.newBuilder(URI.create("$base/v1/devices/enrol"))
            .POST(HttpRequest.BodyPublishers.ofString("{not json"))
            .header("Idempotency-Key", UUID.randomUUID().toString())
            .build()
        val response = http.send(request, HttpResponse.BodyHandlers.ofString())

        assertEquals(400, response.statusCode())
    }

    @Test
    fun `GET is not accepted on a command endpoint`() {
        val request = HttpRequest.newBuilder(URI.create("$base/v1/gateway/heartbeat")).GET()
            .header("Idempotency-Key", UUID.randomUUID().toString())
            .build()
        val response = http.send(request, HttpResponse.BodyHandlers.ofString())

        assertEquals(405, response.statusCode())
    }

    @Test
    fun `an unauthenticated heartbeat is refused over HTTP`() {
        val (deviceId, _) = enrolAndAuthenticate()

        val result = post("/v1/gateway/heartbeat", heartbeatBody(deviceId), deviceId = deviceId)

        assertEquals(401, result.status)
        assertEquals("INVALID_TOKEN", result.body.errorCode())
    }

    @Test
    fun `the bind address is chosen per environment`() {
        // Explicit setting always wins.
        assertEquals("10.0.0.5", HttpApi.resolveBindAddress(explicit = "10.0.0.5", containerMarker = "svc"))
        // Inside a managed container, all interfaces - otherwise the platform
        // cannot reach the process and the deployment fails its health check.
        assertEquals("0.0.0.0", HttpApi.resolveBindAddress(explicit = null, containerMarker = "rts-cloud"))
        assertEquals("0.0.0.0", HttpApi.resolveBindAddress(explicit = "  ", containerMarker = "rts-cloud"))
        // On a laptop, loopback: a device-enrolment API has no business on the
        // local network by default.
        assertEquals("127.0.0.1", HttpApi.resolveBindAddress(explicit = null, containerMarker = null))
        assertEquals("127.0.0.1", HttpApi.resolveBindAddress(explicit = null, containerMarker = ""))
    }

    @Test
    fun `the health endpoint reveals nothing about devices`() {
        val response = http.send(
            HttpRequest.newBuilder(URI.create("$base/healthz")).GET().build(),
            HttpResponse.BodyHandlers.ofString()
        )

        assertEquals(200, response.statusCode())
        val body = Json.parseToJsonElement(response.body()).jsonObject
        assertEquals(setOf("status"), body.keys, "liveness must not leak device state")
    }
}
