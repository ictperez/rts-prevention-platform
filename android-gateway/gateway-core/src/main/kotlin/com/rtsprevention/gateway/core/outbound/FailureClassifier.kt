package com.rtsprevention.gateway.core.outbound

/**
 * Platform send-failure result codes.
 *
 * Values mirror `android.telephony.SmsManager.RESULT_ERROR_*`. They are
 * redeclared here so the core module stays free of Android imports; :app maps
 * the framework constants onto these.
 */
object SendResultCodes {
    const val OK = -1                       // Activity.RESULT_OK
    const val ERROR_GENERIC_FAILURE = 1
    const val ERROR_RADIO_OFF = 2
    const val ERROR_NULL_PDU = 3
    const val ERROR_NO_SERVICE = 4
    const val ERROR_LIMIT_EXCEEDED = 5
    const val ERROR_SHORT_CODE_NOT_ALLOWED = 7
    const val ERROR_SHORT_CODE_NEVER_ALLOWED = 8
    const val RADIO_NOT_AVAILABLE = 9
    const val NETWORK_REJECT = 10
    const val INVALID_ARGUMENTS = 11
    const val INVALID_STATE = 12
    const val NO_MEMORY = 13
    const val INVALID_SMS_FORMAT = 14
    const val SYSTEM_ERROR = 15
    const val MODEM_ERROR = 16
    const val NETWORK_ERROR = 17
    const val ENCODING_ERROR = 18
    const val INVALID_SMSC_ADDRESS = 19
    const val OPERATION_NOT_ALLOWED = 20
    const val INTERNAL_ERROR = 21
    const val NO_RESOURCES = 22
    const val CANCELLED = 23
    const val REQUEST_NOT_SUPPORTED = 24
}

enum class FailureKind {
    /** Worth another attempt: radio off, no service, transient modem trouble. */
    TRANSIENT,
    /**
     * Will never succeed by retrying: bad number, encoding, not allowed.
     * AG-6.2 — burning retries on a certain failure delays everything else.
     */
    PERMANENT
}

/**
 * Decides whether a failed send should be retried.
 *
 * When a code is unrecognised the classifier returns [FailureKind.PERMANENT] —
 * fail closed. An unknown failure retried indefinitely is worse than one
 * surfaced to an operator.
 */
object FailureClassifier {

    private val transient = setOf(
        SendResultCodes.ERROR_RADIO_OFF,
        SendResultCodes.ERROR_NO_SERVICE,
        SendResultCodes.RADIO_NOT_AVAILABLE,
        SendResultCodes.ERROR_GENERIC_FAILURE,
        SendResultCodes.NO_MEMORY,
        SendResultCodes.NO_RESOURCES,
        SendResultCodes.SYSTEM_ERROR,
        SendResultCodes.MODEM_ERROR,
        SendResultCodes.NETWORK_ERROR,
        SendResultCodes.INTERNAL_ERROR
    )

    private val permanent = setOf(
        SendResultCodes.ERROR_NULL_PDU,
        SendResultCodes.ERROR_SHORT_CODE_NOT_ALLOWED,
        SendResultCodes.ERROR_SHORT_CODE_NEVER_ALLOWED,
        SendResultCodes.NETWORK_REJECT,
        SendResultCodes.INVALID_ARGUMENTS,
        SendResultCodes.INVALID_STATE,
        SendResultCodes.INVALID_SMS_FORMAT,
        SendResultCodes.ENCODING_ERROR,
        SendResultCodes.INVALID_SMSC_ADDRESS,
        SendResultCodes.OPERATION_NOT_ALLOWED,
        SendResultCodes.REQUEST_NOT_SUPPORTED,
        SendResultCodes.CANCELLED,
        // The Android outgoing-SMS guard. Retrying makes it worse; pacing is
        // meant to prevent this ever firing. Surfaced rather than retried.
        SendResultCodes.ERROR_LIMIT_EXCEEDED
    )

    fun classify(resultCode: Int): FailureKind = when (resultCode) {
        in transient -> FailureKind.TRANSIENT
        in permanent -> FailureKind.PERMANENT
        else -> FailureKind.PERMANENT
    }

    fun describe(resultCode: Int): String = when (resultCode) {
        SendResultCodes.ERROR_RADIO_OFF -> "radio off"
        SendResultCodes.ERROR_NO_SERVICE -> "no service"
        SendResultCodes.ERROR_NULL_PDU -> "null PDU"
        SendResultCodes.ERROR_LIMIT_EXCEEDED -> "platform send limit exceeded"
        SendResultCodes.ERROR_GENERIC_FAILURE -> "generic failure"
        SendResultCodes.NETWORK_REJECT -> "network reject"
        SendResultCodes.INVALID_ARGUMENTS -> "invalid arguments"
        SendResultCodes.INVALID_SMS_FORMAT -> "invalid SMS format"
        SendResultCodes.ENCODING_ERROR -> "encoding error"
        SendResultCodes.OPERATION_NOT_ALLOWED -> "operation not allowed"
        else -> "platform result $resultCode"
    }
}

/** Exponential backoff with deterministic jitter (AG-6.1). */
object Backoff {
    fun delayMillis(attempt: Int, baseSeconds: Int = 30, maxSeconds: Int = 3600, jitterSeed: Long = 0): Long {
        val exponent = (attempt - 1).coerceIn(0, 10)
        val raw = baseSeconds.toLong() shl exponent
        val capped = raw.coerceAtMost(maxSeconds.toLong())
        // Jitter is derived, not random, so backoff is reproducible in tests.
        val jitter = if (capped > 4) Math.floorMod(jitterSeed, capped / 4) else 0
        return (capped + jitter) * 1000L
    }
}
