package com.rtsprevention.gateway.core.outbound

import com.rtsprevention.gateway.core.contract.MessageStatus
import com.rtsprevention.gateway.core.contract.Priority

/**
 * Local lifecycle of one outbound message.
 *
 * Note that terminal rows are **retained**, not deleted, for the dedup
 * retention window. The row *is* the deduplication ledger — see [MessageStore].
 */
enum class OutboxState {
    /** Accepted, persisted, awaiting a send slot. */
    QUEUED,

    /**
     * Handed to the platform; outcome not yet known.
     *
     * A row left in this state across a process death is the dangerous case:
     * the SMS may or may not have reached the network. It is never blindly
     * re-sent — see [SendCoordinator.recoverStaleSending].
     */
    SENDING,

    /** Platform reported the message was sent. Awaiting any delivery report. */
    SENT,

    /** Transient failure; scheduled for another attempt. */
    RETRY_SCHEDULED,

    // ---- terminal ----
    DELIVERED,
    DELIVERY_FAILED,
    /** No delivery report arrived within the window. **Normal, not a failure.** */
    DELIVERY_UNKNOWN,
    /** Permanent send failure, or retries exhausted. */
    SEND_FAILED,
    /** Passed its expiry before it could be sent. Never sent. */
    EXPIRED,
    /** Process died mid-send. Reported to the cloud; never auto-resent. */
    INDETERMINATE;

    val isTerminal: Boolean
        get() = this in setOf(DELIVERED, DELIVERY_FAILED, DELIVERY_UNKNOWN, SEND_FAILED, EXPIRED, INDETERMINATE)

    val isSendable: Boolean
        get() = this == QUEUED || this == RETRY_SCHEDULED
}

/**
 * One row of the combined outbox / dedup ledger.
 *
 * Deliberately contains **no order or customer data** — a destination number, a
 * rendered body, and transport bookkeeping. If this class ever grows an
 * `orderId`, the cloud/device boundary has been breached.
 */
data class OutboxEntry(
    /** Cloud-issued. The deduplication key. Never generated on the device. */
    val messageId: String,
    val correlationId: String,
    val to: String,
    val body: String,
    val segmentsExpected: Int,
    val priority: Priority,
    val requestDeliveryReport: Boolean,
    val subscriptionHint: Int?,

    val state: OutboxState,
    val acceptedAtMillis: Long,
    val expiresAtMillis: Long,
    val attempt: Int = 0,
    val lastAttemptAtMillis: Long? = null,
    val nextAttemptAtMillis: Long? = null,
    val sentAtMillis: Long? = null,
    val segmentsSent: Int? = null,
    val segmentsDelivered: Int? = null,
    val platformResultCode: Int? = null,
    val failureReason: String? = null,
    /** True once the terminal status has been accepted by the cloud. */
    val statusReported: Boolean = false
) {
    fun isExpiredAt(nowMillis: Long): Boolean = nowMillis >= expiresAtMillis
}
