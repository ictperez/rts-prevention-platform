package com.rtsprevention.gateway.core.auth

import com.rtsprevention.gateway.core.contract.ApiErrorCode
import com.rtsprevention.gateway.core.contract.DeviceStatus
import com.rtsprevention.gateway.core.util.Clock

/** What the transport layer should do about credentials right now. */
sealed interface AuthAction {
    /** Use the held token. */
    data class UseToken(val token: String) : AuthAction
    /** Run the nonce → sign → token exchange. */
    data object AcquireToken : AuthAction
    /** Stop operating entirely. Heartbeats only, no work requests. */
    data class Stop(val reason: String) : AuthAction
}

/**
 * Device authentication state machine.
 *
 * Implements the approved model: **proof of possession of a non-exportable
 * Keystore key, exchanged for a short-lived access token**. There is
 * deliberately no permanent bearer API key — a static credential on a phone is
 * replayable indefinitely once extracted and cannot be revoked faster than it
 * can be copied.
 *
 * The private key never appears in this class. Signing is delegated to an
 * Android Keystore-backed implementation in :app; core only sequences the
 * exchange, which is what makes the sequencing testable.
 */
class AuthState(private val clock: Clock) {

    private var token: String? = null
    private var tokenExpiresAtMillis: Long = 0
    private var stopped: String? = null

    var deviceStatus: DeviceStatus = DeviceStatus.PENDING_ENROLMENT
        private set

    /** Refresh this far ahead of expiry so a request never races the deadline. */
    private val refreshSkewMillis = 60_000L

    fun onTokenIssued(accessToken: String, expiresInSeconds: Int, status: DeviceStatus) {
        token = accessToken
        tokenExpiresAtMillis = clock.nowMillis() + expiresInSeconds * 1000L
        deviceStatus = status
        if (!status.maySend && status != DeviceStatus.REGISTERED && status != DeviceStatus.DEGRADED) {
            // ACTIVE is required to send; REGISTERED and DEGRADED may still
            // authenticate and report. Everything else halts the device.
            if (status == DeviceStatus.SUSPENDED || status == DeviceStatus.REVOKED) {
                stopped = "device status $status"
            }
        }
    }

    fun onDeviceStatus(status: DeviceStatus) {
        deviceStatus = status
        when (status) {
            DeviceStatus.SUSPENDED, DeviceStatus.REVOKED -> stopped = "device status $status"
            DeviceStatus.UNKNOWN_VALUE -> stopped = "unrecognised device status from cloud"
            else -> Unit
        }
    }

    /**
     * Applies an API error.
     *
     * @return true if the caller may retry, false otherwise.
     */
    fun onApiError(code: ApiErrorCode): Boolean {
        if (code.stopsDevice) {
            stopped = "cloud returned $code"
            token = null
            return false
        }
        if (code == ApiErrorCode.INVALID_TOKEN) {
            // Discard and re-acquire once; the caller backs off if it recurs.
            token = null
            tokenExpiresAtMillis = 0
            return true
        }
        return code.retryable
    }

    fun next(): AuthAction {
        stopped?.let { return AuthAction.Stop(it) }
        val held = token
        val now = clock.nowMillis()
        return if (held != null && now < tokenExpiresAtMillis - refreshSkewMillis) {
            AuthAction.UseToken(held)
        } else {
            AuthAction.AcquireToken
        }
    }

    /** True when the device may request and send work. */
    fun maySend(): Boolean = stopped == null && deviceStatus.maySend

    fun isStopped(): Boolean = stopped != null
    fun stopReason(): String? = stopped

    /** Clears a halt after an operator re-activates the device. */
    fun resetAfterReactivation() {
        stopped = null
        token = null
        tokenExpiresAtMillis = 0
    }
}
