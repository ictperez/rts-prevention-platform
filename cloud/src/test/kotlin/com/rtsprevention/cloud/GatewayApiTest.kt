package com.rtsprevention.cloud

import com.rtsprevention.cloud.domain.GatewayApi
import com.rtsprevention.cloud.domain.ServerConfig
import com.rtsprevention.cloud.store.JournaledStore
import com.rtsprevention.gateway.core.contract.DeviceStatus
import com.rtsprevention.gateway.core.util.MutableClock
import kotlin.test.*
import kotlinx.serialization.json.*
import org.junit.jupiter.api.DisplayName

/**
 * Enrolment, challenge, token and heartbeat, driven directly.
 *
 * Time is injected, so every expiry rule is tested by moving a clock rather
 * than by sleeping - the same discipline `gateway-core` uses on the device.
 */
@DisplayName("Cloud bootstrap: enrolment, authentication and heartbeat")
class GatewayApiTest {

    private val clock = MutableClock(1_700_000_000_000)
    private val store = JournaledStore()
    private val config = ServerConfig()
    private val api = GatewayApi(store, clock, config)
    private val key = TestDeviceKey()

    private fun enrolNewDevice(): String {
        val code = store.issueCode(clock.nowMillis())
        val result = api.enrol(enrolmentBody(code, key), headers())
        assertEquals(200, result.status)
        return result.body.text("device_id")
    }

    private fun authenticate(deviceId: String): String {
        val challenge = api.challenge(buildJsonObject { put("device_id", deviceId) }, headers())
        val nonce = challenge.body.text("nonce")
        val token = api.token(
            buildJsonObject {
                put("device_id", deviceId); put("nonce", nonce); put("signature", key.sign(nonce))
            },
            headers()
        )
        assertEquals(200, token.status, "authentication should succeed: ${token.body}")
        return token.body.text("access_token")
    }

    // ---- enrolment -------------------------------------------------------

    @Test
    fun `a valid enrolment code registers the device`() {
        val code = store.issueCode(clock.nowMillis())
        val result = api.enrol(enrolmentBody(code, key), headers())

        assertEquals(200, result.status)
        val deviceId = result.body.text("device_id")
        assertTrue(deviceId.startsWith("dev_"), "device id should be cloud-issued: $deviceId")
        // REGISTERED, not ACTIVE: an operator activates a device, enrolment
        // does not.
        assertEquals("REGISTERED", result.body.text("device_status"))
        assertEquals("biz_test", result.body.text("business_id"))
        assertEquals("+63000000000", result.body.text("sender_msisdn"))
        assertTrue(result.body.getValue("requires_self_test").jsonPrimitive.boolean)

        val cfg = result.body.getValue("config").jsonObject
        assertEquals(60, cfg.getValue("heartbeat_interval_seconds").jsonPrimitive.int)
        assertEquals(500, cfg.getValue("local_queue_max").jsonPrimitive.int)

        val stored = store.device(deviceId)
        assertNotNull(stored)
        assertEquals(key.publicKeyBase64Url, stored.publicKeySpki, "the device key must be bound at enrolment")
    }

    @Test
    fun `an expired enrolment code is refused`() {
        val code = store.issueCode(clock.nowMillis(), ttlMillis = 60_000)
        clock.advanceSeconds(61)

        val result = api.enrol(enrolmentBody(code, key), headers())

        assertEquals(403, result.status)
        assertEquals("INVALID_REQUEST", result.body.errorCode())
        assertTrue(store.devices().isEmpty(), "no device may be created from an expired code")
    }

    @Test
    fun `an enrolment code cannot be used twice`() {
        val code = store.issueCode(clock.nowMillis())

        val first = api.enrol(enrolmentBody(code, key), headers())
        assertEquals(200, first.status)

        // A second handset presenting the same code must not enrol.
        val second = api.enrol(enrolmentBody(code, TestDeviceKey()), headers())
        assertEquals(403, second.status)
        assertEquals(1, store.devices().size, "one code, one device")
    }

    @Test
    fun `an unknown enrolment code is refused`() {
        val result = api.enrol(enrolmentBody("not-a-real-code", key), headers())

        assertEquals(403, result.status)
        assertEquals("INVALID_REQUEST", result.body.errorCode())
        // Unknown, used and expired all answer identically: a distinguishable
        // response tells someone guessing which guesses were close.
        val expired = store.issueCode(clock.nowMillis(), ttlMillis = -1)
        val expiredResult = api.enrol(enrolmentBody(expired, key), headers())
        assertEquals(result.status, expiredResult.status)
        assertEquals(
            result.body.getValue("error").jsonObject.text("message"),
            expiredResult.body.getValue("error").jsonObject.text("message")
        )
    }

    @Test
    fun `a public key that is not P-256 is refused at enrolment`() {
        val code = store.issueCode(clock.nowMillis())
        val body = buildJsonObject {
            put("enrolment_code", code)
            put("device_public_key", "bm90LWEta2V5")
            put("device_fingerprint", "Xiaomi/test/TQ3A")
            put("android_version", "13")
            put("app_version", "0.1.0")
            put("sim_identity", "hash")
        }

        val result = api.enrol(body, headers())

        assertEquals(400, result.status)
        assertEquals("INVALID_REQUEST", result.body.errorCode())
        // The code survives: a malformed request must not burn a credential.
        assertEquals(200, api.enrol(enrolmentBody(code, key), headers()).status)
    }

    @Test
    fun `malformed device metadata is refused field by field`() {
        val required = listOf("enrolment_code", "device_public_key", "device_fingerprint", "android_version", "app_version")
        for (missing in required) {
            val code = store.issueCode(clock.nowMillis())
            val full = enrolmentBody(code, key)
            val body = JsonObject(full.filterKeys { it != missing })

            val result = api.enrol(body, headers())

            assertEquals(400, result.status, "missing $missing should be rejected")
            assertEquals("INVALID_REQUEST", result.body.errorCode())
        }
        // An over-long value is refused as firmly as a missing one.
        val code = store.issueCode(clock.nowMillis())
        val oversize = JsonObject(enrolmentBody(code, key) + ("app_version" to JsonPrimitive("v".repeat(41))))
        assertEquals(400, api.enrol(oversize, headers()).status)
    }

    // ---- challenge and token --------------------------------------------

    @Test
    fun `a challenge issues a single-use nonce`() {
        val deviceId = enrolNewDevice()

        val result = api.challenge(buildJsonObject { put("device_id", deviceId) }, headers())

        assertEquals(200, result.status)
        assertEquals("EC", result.body.text("algorithm"))
        val nonce = result.body.text("nonce")
        assertTrue(nonce.length >= 32, "nonce should carry real entropy")
        // The device parses this with OffsetDateTime.parse; an unparseable
        // timestamp would leave it with an expiry of 0.
        java.time.OffsetDateTime.parse(result.body.text("expires_at"))

        val second = api.challenge(buildJsonObject { put("device_id", deviceId) }, headers())
        assertNotEquals(nonce, second.body.text("nonce"), "each challenge must be fresh")
    }

    @Test
    fun `a valid ECDSA proof yields a short-lived token`() {
        val deviceId = enrolNewDevice()
        val challenge = api.challenge(buildJsonObject { put("device_id", deviceId) }, headers())
        val nonce = challenge.body.text("nonce")

        val result = api.token(
            buildJsonObject {
                put("device_id", deviceId); put("nonce", nonce); put("signature", key.sign(nonce))
            },
            headers()
        )

        assertEquals(200, result.status)
        assertTrue(result.body.text("access_token").isNotEmpty())
        assertEquals(900, result.body.getValue("expires_in").jsonPrimitive.int)
        assertEquals("REGISTERED", result.body.text("device_status"))
    }

    @Test
    fun `a signature from the wrong key is rejected`() {
        val deviceId = enrolNewDevice()
        val challenge = api.challenge(buildJsonObject { put("device_id", deviceId) }, headers())
        val nonce = challenge.body.text("nonce")
        val impostor = TestDeviceKey()

        val result = api.token(
            buildJsonObject {
                put("device_id", deviceId); put("nonce", nonce); put("signature", impostor.sign(nonce))
            },
            headers()
        )

        assertEquals(401, result.status)
        assertEquals("INVALID_TOKEN", result.body.errorCode())
    }

    @Test
    fun `a corrupted signature is rejected`() {
        val deviceId = enrolNewDevice()
        val challenge = api.challenge(buildJsonObject { put("device_id", deviceId) }, headers())
        val nonce = challenge.body.text("nonce")
        val mangled = key.sign(nonce).let { it.dropLast(4) + "AAAA" }

        val result = api.token(
            buildJsonObject { put("device_id", deviceId); put("nonce", nonce); put("signature", mangled) },
            headers()
        )

        assertEquals(401, result.status)
    }

    @Test
    fun `an expired nonce is rejected even with a valid signature`() {
        val deviceId = enrolNewDevice()
        val challenge = api.challenge(buildJsonObject { put("device_id", deviceId) }, headers())
        val nonce = challenge.body.text("nonce")
        val signature = key.sign(nonce)

        clock.advanceSeconds(config.nonceTtlSeconds + 1)

        val result = api.token(
            buildJsonObject { put("device_id", deviceId); put("nonce", nonce); put("signature", signature) },
            headers()
        )

        assertEquals(401, result.status)
        assertEquals("INVALID_TOKEN", result.body.errorCode())
    }

    @Test
    fun `a nonce cannot be replayed`() {
        val deviceId = enrolNewDevice()
        val challenge = api.challenge(buildJsonObject { put("device_id", deviceId) }, headers())
        val nonce = challenge.body.text("nonce")
        val signature = key.sign(nonce)
        val request = buildJsonObject {
            put("device_id", deviceId); put("nonce", nonce); put("signature", signature)
        }

        assertEquals(200, api.token(request, headers()).status)
        // Replaying a captured exchange must not mint a second token.
        assertEquals(401, api.token(request, headers()).status)
    }

    @Test
    fun `a failed proof still spends its nonce`() {
        val deviceId = enrolNewDevice()
        val challenge = api.challenge(buildJsonObject { put("device_id", deviceId) }, headers())
        val nonce = challenge.body.text("nonce")

        val wrong = api.token(
            buildJsonObject {
                put("device_id", deviceId); put("nonce", nonce); put("signature", TestDeviceKey().sign(nonce))
            },
            headers()
        )
        assertEquals(401, wrong.status)

        // The right signature afterwards must not rescue a spent challenge, or
        // an attacker could grind against one nonce.
        val retry = api.token(
            buildJsonObject { put("device_id", deviceId); put("nonce", nonce); put("signature", key.sign(nonce)) },
            headers()
        )
        assertEquals(401, retry.status)
    }

    @Test
    fun `an unknown device cannot obtain a challenge or a token`() {
        val challenge = api.challenge(buildJsonObject { put("device_id", "dev_does_not_exist") }, headers())
        assertEquals(404, challenge.status)
        assertEquals("NOT_FOUND", challenge.body.errorCode())

        val token = api.token(
            buildJsonObject {
                put("device_id", "dev_does_not_exist"); put("nonce", "AAAA"); put("signature", "AAAA")
            },
            headers()
        )
        assertEquals(404, token.status)
    }

    @Test
    fun `a revoked device is refused at every step`() {
        val deviceId = enrolNewDevice()
        val token = authenticate(deviceId)
        store.putDevice(store.device(deviceId)!!.copy(deviceStatus = DeviceStatus.REVOKED))

        assertEquals(403, api.challenge(buildJsonObject { put("device_id", deviceId) }, headers()).status)
        val heartbeat = api.heartbeat(heartbeatBody(deviceId), headers(token = token))
        assertEquals(403, heartbeat.status)
        assertEquals("DEVICE_REVOKED", heartbeat.body.errorCode())
    }

    @Test
    fun `a suspended device still authenticates and heartbeats, and is told it is suspended`() {
        // Contract 5: a suspended device continues heartbeats only. It has to
        // be able to hear that it is suspended.
        val deviceId = enrolNewDevice()
        store.putDevice(store.device(deviceId)!!.copy(deviceStatus = DeviceStatus.SUSPENDED))

        val token = authenticate(deviceId)
        val heartbeat = api.heartbeat(heartbeatBody(deviceId), headers(token = token))

        assertEquals(200, heartbeat.status)
        assertEquals("SUSPENDED", heartbeat.body.text("device_status"))
    }

    // ---- heartbeat -------------------------------------------------------

    @Test
    fun `a valid heartbeat is acknowledged and recorded`() {
        val deviceId = enrolNewDevice()
        val token = authenticate(deviceId)

        val result = api.heartbeat(heartbeatBody(deviceId), headers(token = token))

        assertEquals(200, result.status)
        assertTrue(result.body.getValue("acknowledged").jsonPrimitive.boolean)
        assertEquals("REGISTERED", result.body.text("device_status"))
        assertEquals(1, result.body.getValue("config_version").jsonPrimitive.int)
        assertTrue(result.body.getValue("commands").jsonArray.isEmpty())
        java.time.OffsetDateTime.parse(result.body.text("server_time"))

        val stored = store.device(deviceId)!!
        assertEquals(clock.nowMillis(), stored.lastHeartbeatAtMillis)
        assertEquals("SMART Prepaid", stored.lastCarrierName)
        assertEquals("51503", stored.lastCarrierNumeric)
    }

    @Test
    fun `carrier metadata is optional and never fails a heartbeat`() {
        val deviceId = enrolNewDevice()
        val token = authenticate(deviceId)

        // Absent, then malformed. Both are normal readings, not faults.
        val absent = api.heartbeat(heartbeatBody(deviceId, carrierName = null, carrierNumeric = null), headers(token = token))
        assertEquals(200, absent.status)
        assertNull(store.device(deviceId)!!.lastCarrierName)

        val malformed = api.heartbeat(
            heartbeatBody(deviceId, carrierName = "x".repeat(80), carrierNumeric = "51x03"),
            headers(token = token)
        )
        assertEquals(200, malformed.status)
        assertNull(store.device(deviceId)!!.lastCarrierNumeric, "a malformed value is dropped, not stored")
    }

    @Test
    fun `an unauthenticated heartbeat is refused`() {
        val deviceId = enrolNewDevice()

        val noToken = api.heartbeat(heartbeatBody(deviceId), headers())
        assertEquals(401, noToken.status)
        assertEquals("INVALID_TOKEN", noToken.body.errorCode())

        val badToken = api.heartbeat(heartbeatBody(deviceId), headers(token = "not-a-token"))
        assertEquals(401, badToken.status)
    }

    @Test
    fun `an expired token is refused`() {
        val deviceId = enrolNewDevice()
        val token = authenticate(deviceId)
        assertEquals(200, api.heartbeat(heartbeatBody(deviceId), headers(token = token)).status)

        clock.advanceSeconds(config.tokenTtlSeconds + 1)

        val result = api.heartbeat(heartbeatBody(deviceId), headers(token = token))
        assertEquals(401, result.status)
        assertEquals("INVALID_TOKEN", result.body.errorCode())
    }

    @Test
    fun `a token cannot be used to report as another device`() {
        val deviceId = enrolNewDevice()
        val token = authenticate(deviceId)
        val otherCode = store.issueCode(clock.nowMillis())
        val other = api.enrol(enrolmentBody(otherCode, TestDeviceKey()), headers()).body.text("device_id")

        val result = api.heartbeat(heartbeatBody(other), headers(token = token))

        assertEquals(403, result.status)
    }

    @Test
    fun `a heartbeat missing required sections is refused`() {
        val deviceId = enrolNewDevice()
        val token = authenticate(deviceId)

        for (section in listOf("state", "permissions", "queue", "device_id", "app_version")) {
            val result = api.heartbeat(heartbeatBody(deviceId, omit = section), headers(token = token))
            assertEquals(400, result.status, "a heartbeat without $section should be rejected")
            assertEquals("INVALID_REQUEST", result.body.errorCode())
        }
    }

    @Test
    fun `a malformed body is refused rather than assumed empty`() {
        assertEquals(400, api.enrol(null, headers()).status)
        assertEquals(400, api.challenge(null, headers()).status)
        assertEquals(400, api.token(null, headers()).status)
    }
}
