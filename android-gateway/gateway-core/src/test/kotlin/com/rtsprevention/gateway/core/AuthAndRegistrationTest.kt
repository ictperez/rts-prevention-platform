package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.auth.AuthAction
import com.rtsprevention.gateway.core.auth.AuthState
import com.rtsprevention.gateway.core.contract.*
import com.rtsprevention.gateway.core.util.MutableClock
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

@DisplayName("Device registration, authentication and command handling")
class AuthAndRegistrationTest {

    private val clock = MutableClock(1_000_000L)
    private val auth = AuthState(clock)

    // --- 1. Device registration ---

    @Test
    fun `enrolment sends a public key and a SIM identity hash, never a raw identifier or a private key`() {
        val request = EnrolmentRequest(
            enrolmentCode = "AAAA-BBBB-CCCC",
            devicePublicKey = "base64-public-key",
            deviceFingerprint = "TestCo/model/build",
            androidVersion = "15",
            appVersion = "0.1.0",
            simIdentityHash = "sha256-of-sim-identifier",
            reportedMsisdn = "+63900000001"
        )
        val fields = EnrolmentRequest::class.java.declaredFields.map { it.name }.toSet()
        assertFalse("devicePrivateKey" in fields, "a private key must never leave the device")
        assertFalse("simIdentity" in fields, "the raw SIM identifier is never transmitted; only a hash")
        assertTrue(request.simIdentityHash.startsWith("sha256"))
    }

    @Test
    fun `a newly registered device may not send until an operator activates it`() {
        auth.onDeviceStatus(DeviceStatus.REGISTERED)
        assertFalse(auth.maySend(), "REGISTERED is not ACTIVE — no auto-activation")
        auth.onDeviceStatus(DeviceStatus.ACTIVE)
        assertTrue(auth.maySend())
    }

    // --- 2. Authentication ---

    @Test
    fun `with no token the device acquires one by proof of possession`() {
        assertIs<AuthAction.AcquireToken>(auth.next())
    }

    @Test
    fun `a fresh token is reused until it approaches expiry`() {
        auth.onTokenIssued("token-abc", expiresInSeconds = 3600, status = DeviceStatus.ACTIVE)
        assertEquals("token-abc", (auth.next() as AuthAction.UseToken).token)

        clock.advanceSeconds(3000)
        assertIs<AuthAction.UseToken>(auth.next())

        // Inside the refresh skew: re-acquire rather than race the deadline.
        clock.advanceSeconds(560)
        assertIs<AuthAction.AcquireToken>(auth.next())
    }

    @Test
    fun `there is no permanent bearer key in the auth model`() {
        val members = AuthState::class.java.declaredFields.map { it.name.lowercase() } +
            AuthState::class.java.declaredMethods.map { it.name.lowercase() }
        assertFalse(members.any { it.contains("apikey") }, "a permanent API key is explicitly not the auth mechanism")
    }

    // --- 16. Authentication failure ---

    @Test
    fun `an invalid token is discarded and re-acquired once`() {
        auth.onTokenIssued("token-old", 3600, DeviceStatus.ACTIVE)
        val retry = auth.onApiError(ApiErrorCode.INVALID_TOKEN)
        assertTrue(retry)
        assertIs<AuthAction.AcquireToken>(auth.next())
    }

    @Test
    fun `a suspended device stops entirely`() {
        auth.onTokenIssued("token-x", 3600, DeviceStatus.ACTIVE)
        val retry = auth.onApiError(ApiErrorCode.DEVICE_SUSPENDED)

        assertFalse(retry)
        assertTrue(auth.isStopped())
        assertFalse(auth.maySend())
        assertIs<AuthAction.Stop>(auth.next())
    }

    @Test
    fun `a revoked device stops and cannot recover by itself`() {
        auth.onApiError(ApiErrorCode.DEVICE_REVOKED)
        assertIs<AuthAction.Stop>(auth.next())

        // Only an explicit operator re-activation clears the halt.
        auth.resetAfterReactivation()
        auth.onDeviceStatus(DeviceStatus.ACTIVE)
        assertFalse(auth.isStopped())
    }

    @Test
    fun `an unknown device status halts the device rather than being guessed at`() {
        auth.onDeviceStatus(DeviceStatus.parse("SOMETHING_NEW"))
        assertEquals(DeviceStatus.UNKNOWN_VALUE, auth.deviceStatus)
        assertTrue(auth.isStopped(), "an unrecognised status fails closed")
    }

    @Test
    fun `retryable and non-retryable API errors are distinguished`() {
        assertTrue(ApiErrorCode.SERVER_ERROR.retryable)
        assertTrue(ApiErrorCode.RATE_LIMITED.retryable)
        assertFalse(ApiErrorCode.INVALID_REQUEST.retryable)
        assertFalse(ApiErrorCode.MESSAGE_EXPIRED.retryable)
        assertFalse(
            ApiErrorCode.parse("SOMETHING_UNRECOGNISED").retryable,
            "an unknown error code is treated as non-retryable — fail closed"
        )
    }

    // --- 17. Invalid / expired command ---

    @Test
    fun `an unrecognised command is ignored rather than guessed at`() {
        assertEquals(GatewayCommand.UNKNOWN_VALUE, GatewayCommand.parse("DELETE_EVERYTHING"))
        assertEquals(GatewayCommand.UNKNOWN_VALUE, GatewayCommand.parse(null))
    }

    @Test
    fun `the command set cannot express a send`() {
        // Contract §7: commands are a bounded, CONTENT-FREE enum. The invariant
        // is not that no name contains "send" — RESUME_SENDING legitimately
        // does — but that a command cannot CARRY anything. No recipient, no
        // body, no payload of any kind, so no cloud response (even a
        // compromised one) can cause a transmission.
        val instanceFields = GatewayCommand::class.java.declaredFields
            .filter { !java.lang.reflect.Modifier.isStatic(it.modifiers) }
        assertTrue(
            instanceFields.isEmpty(),
            "GatewayCommand must carry no data; found fields: ${instanceFields.map { it.name }}"
        )

        // The set is fixed and small. Growing it is a deliberate contract change.
        assertEquals(
            setOf(
                "PAUSE_SENDING", "RESUME_SENDING", "FLUSH_QUEUE",
                "RUN_SELF_TEST", "ROTATE_CREDENTIAL", "CLEAR_EXPIRED", "UNKNOWN_VALUE"
            ),
            GatewayCommand.entries.map { it.name }.toSet()
        )
    }
}
