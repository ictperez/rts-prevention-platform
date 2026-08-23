package com.rtsprevention.gateway.core.contract

/**
 * Enumerations from `docs/SMS_GATEWAY_API_CONTRACT.md` §10.
 *
 * These names are the wire contract. They are not renamed for local
 * convenience; a mismatch here is a protocol break.
 *
 * Contract rule 8: an unknown enum value from the cloud is mapped to
 * [UNKNOWN_VALUE] and raises a diagnostic event. It is never coerced to the
 * nearest-looking member.
 */

enum class DeviceStatus {
    PENDING_ENROLMENT, REGISTERED, ACTIVE, DEGRADED, UNHEALTHY, OFFLINE,
    SUSPENDED, REVOKED,
    /** Sentinel for a value this build does not recognise. Fails closed. */
    UNKNOWN_VALUE;

    /** Only ACTIVE permits sending. Everything else stops the device. */
    val maySend: Boolean get() = this == ACTIVE

    companion object {
        fun parse(raw: String?): DeviceStatus =
            entries.firstOrNull { it.name == raw && it != UNKNOWN_VALUE } ?: UNKNOWN_VALUE
    }
}

enum class AckResult {
    ACCEPTED,
    /** Already in the message store. Re-acknowledged, **not** sent again. */
    DUPLICATE_IGNORED,
    REJECTED_EXPIRED,
    REJECTED_QUEUE_FULL,
    REJECTED_INVALID
}

enum class MessageStatus {
    SENT, SEND_FAILED, DELIVERED, DELIVERY_FAILED, DELIVERY_UNKNOWN, EXPIRED, RETRYING,
    /**
     * Not in the published contract's happy path: the process died while a send
     * was in flight, so the SMS may or may not have reached the network.
     * Reported so the cloud can decide; **never silently re-sent** (AG-6.5).
     */
    SEND_INDETERMINATE;

    val isTerminal: Boolean
        get() = this in setOf(DELIVERED, DELIVERY_FAILED, DELIVERY_UNKNOWN, EXPIRED, SEND_INDETERMINATE)
}

enum class Priority { HIGH, NORMAL, LOW;
    companion object { fun parse(raw: String?): Priority = entries.firstOrNull { it.name == raw } ?: NORMAL }
}

enum class NetworkType { WIFI, MOBILE, NONE }

/**
 * The complete set of control commands the cloud may send (contract §7).
 *
 * Deliberately tiny and content-free: no command can carry a recipient or a
 * body, so no cloud response — even a compromised one — can cause a send.
 * The only path to sending is a leased message that passed the cloud send
 * pipeline.
 */
enum class GatewayCommand {
    PAUSE_SENDING, RESUME_SENDING, FLUSH_QUEUE, RUN_SELF_TEST, ROTATE_CREDENTIAL, CLEAR_EXPIRED,
    /** Unrecognised command. Ignored, logged, never guessed at. */
    UNKNOWN_VALUE;

    companion object {
        fun parse(raw: String?): GatewayCommand =
            entries.firstOrNull { it.name == raw && it != UNKNOWN_VALUE } ?: UNKNOWN_VALUE
    }
}

/** Error codes from contract §3, with their retry semantics. */
enum class ApiErrorCode(val retryable: Boolean, val stopsDevice: Boolean = false) {
    INVALID_REQUEST(false),
    INVALID_TOKEN(true),
    DEVICE_SUSPENDED(false, stopsDevice = true),
    DEVICE_REVOKED(false, stopsDevice = true),
    NOT_FOUND(false),
    IDEMPOTENCY_CONFLICT(false),
    MESSAGE_EXPIRED(false),
    PAYLOAD_TOO_LARGE(false),
    RATE_LIMITED(true),
    SERVER_ERROR(true),
    /** Contract §3: an unrecognised code is treated as NON-retryable. Fail closed. */
    UNKNOWN_VALUE(false);

    companion object {
        fun parse(raw: String?): ApiErrorCode =
            entries.firstOrNull { it.name == raw && it != UNKNOWN_VALUE } ?: UNKNOWN_VALUE
    }
}
