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
 * **Absence of a delivery report is not failure.** Whether the carrier returns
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
     *
     * Candidates are **queried from the store**, not tracked in memory. An
     * in-memory set is lost on process death, which would strand every SENT
     * row from before the restart: never terminal, never reported, invisible
     * to the cloud forever.
     */
    fun settleUnreported(limit: Int = 100): List<StatusReport> {
        val now = clock.nowMillis()
        val cutoff = now - deliveryWindowSeconds * 1000L
        return store.findSentAwaitingDelivery(cutoff, limit).mapNotNull { entry ->
            val id = entry.messageId
            if (entry.state != OutboxState.SENT) return@mapNotNull null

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
