package com.rtsprevention.gateway.core.delivery

import com.rtsprevention.gateway.core.contract.MessageStatus
import com.rtsprevention.gateway.core.contract.StatusReport
import com.rtsprevention.gateway.core.outbound.MessageStore
import com.rtsprevention.gateway.core.outbound.OutboxState
import com.rtsprevention.gateway.core.util.Clock

/** One per-part delivery callback from the platform. */
data class PartDeliveryResult(val partIndex: Int, val delivered: Boolean, val resultCode: Int? = null)

/**
 * Turns platform delivery callbacks into a single message-level status.
 *
 * ### The rule that matters
 *
 * **Absence of a delivery report is not failure.** Whether SMART returns
 * delivery reports to the handset at all is **UNVERIFIED** (register V1), and
 * whether Android surfaces them per part for multipart messages is likewise
 * **UNVERIFIED** (V2).
 *
 * If silence were treated as failure and the carrier simply does not send
 * reports, every customer would be marked unreachable and the cloud risk model
 * would fill with false `INVALID_PHONE` signals. So a message with no report
 * inside the window resolves to [MessageStatus.DELIVERY_UNKNOWN], which is a
 * **normal terminal state that carries no negative meaning**.
 *
 * No delivery confirmation may be claimed until V1 is closed on the real
 * device and SIM.
 */
class DeliveryAggregator(
    private val store: MessageStore,
    private val clock: Clock,
    /** How long to wait for reports before settling on DELIVERY_UNKNOWN. */
    private val deliveryWindowSeconds: Int = 300
) {

    private val parts = mutableMapOf<String, MutableMap<Int, PartDeliveryResult>>()

    /**
     * Records one part result.
     *
     * @return a status report once the message reaches a terminal delivery
     *         state, or null while parts are still outstanding.
     */
    fun recordPart(messageId: String, result: PartDeliveryResult): StatusReport? {
        val entry = store.find(messageId) ?: return null
        val seen = parts.getOrPut(messageId) { mutableMapOf() }
        seen[result.partIndex] = result

        val expected = entry.segmentsExpected.coerceAtLeast(1)
        val delivered = seen.values.count { it.delivered }
        val failed = seen.values.count { !it.delivered }
        val now = clock.nowMillis()

        // AG-3.4: any failed part fails the message; delivered only when all
        // parts are accounted for and none failed.
        return when {
            failed > 0 -> {
                val updated = entry.copy(
                    state = OutboxState.DELIVERY_FAILED,
                    segmentsDelivered = delivered,
                    failureReason = "carrier reported non-delivery for $failed of $expected part(s)"
                )
                store.update(updated)
                parts.remove(messageId)
                StatusReport(
                    messageId, entry.correlationId, MessageStatus.DELIVERY_FAILED, now,
                    segmentsSent = entry.segmentsSent, segmentsDelivered = delivered,
                    reason = updated.failureReason, attempt = entry.attempt
                )
            }
            delivered >= expected -> {
                val updated = entry.copy(state = OutboxState.DELIVERED, segmentsDelivered = delivered)
                store.update(updated)
                parts.remove(messageId)
                StatusReport(
                    messageId, entry.correlationId, MessageStatus.DELIVERED, now,
                    segmentsSent = entry.segmentsSent, segmentsDelivered = delivered,
                    attempt = entry.attempt
                )
            }
            else -> null // still waiting on other parts
        }
    }

    /**
     * Settles messages that were sent but never reported on.
     *
     * Called periodically. Produces [MessageStatus.DELIVERY_UNKNOWN], never a
     * failure status.
     */
    fun settleUnreported(sentEntries: List<String>): List<StatusReport> {
        val now = clock.nowMillis()
        val cutoff = now - deliveryWindowSeconds * 1000L
        return sentEntries.mapNotNull { id ->
            val entry = store.find(id) ?: return@mapNotNull null
            if (entry.state != OutboxState.SENT) return@mapNotNull null
            val sentAt = entry.sentAtMillis ?: return@mapNotNull null
            if (sentAt > cutoff) return@mapNotNull null

            val updated = entry.copy(
                state = OutboxState.DELIVERY_UNKNOWN,
                // Deliberately not phrased as an error.
                failureReason = null
            )
            store.update(updated)
            parts.remove(id)
            StatusReport(
                messageId = id,
                correlationId = entry.correlationId,
                status = MessageStatus.DELIVERY_UNKNOWN,
                occurredAtMillis = now,
                segmentsSent = entry.segmentsSent,
                segmentsDelivered = entry.segmentsDelivered,
                attempt = entry.attempt
            )
        }
    }
}
