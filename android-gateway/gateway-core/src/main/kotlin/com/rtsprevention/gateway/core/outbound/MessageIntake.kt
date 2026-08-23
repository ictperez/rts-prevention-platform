package com.rtsprevention.gateway.core.outbound

import com.rtsprevention.gateway.core.contract.AckResult
import com.rtsprevention.gateway.core.contract.GatewayConfig
import com.rtsprevention.gateway.core.contract.MessageAck
import com.rtsprevention.gateway.core.contract.OutboundMessage
import com.rtsprevention.gateway.core.guard.PayloadGuard
import com.rtsprevention.gateway.core.util.Clock

/**
 * Accepts leased messages into the local store.
 *
 * **This is the component that prevents a customer being messaged twice.**
 *
 * The cloud delivers instructions at-least-once: a lease whose acknowledgement
 * is lost — because the network dropped after the SMS was handed to the
 * radio but before the ACK reached the cloud — will be redelivered with the
 * same `message_id`. Nothing upstream can prevent that; only this class can
 * ensure the effect happens exactly once.
 *
 * A duplicate is answered [AckResult.DUPLICATE_IGNORED], which is a **success**,
 * not an error: it tells the cloud "already handled, stop redelivering".
 */
class MessageIntake(
    private val store: MessageStore,
    private val clock: Clock,
    private val config: GatewayConfig
) {

    /** Number of redelivered instructions refused. Reported in the heartbeat. */
    var dedupHits: Int = 0
        private set

    fun accept(message: OutboundMessage): MessageAck {
        val now = clock.nowMillis()
        val result = evaluate(message, now)
        return MessageAck(messageId = message.messageId, result = result, acceptedAtMillis = now)
    }

    fun acceptAll(messages: List<OutboundMessage>): List<MessageAck> = messages.map { accept(it) }

    private fun evaluate(message: OutboundMessage, now: Long): AckResult {
        // 1. Structural validation, including the cloud/device boundary check.
        //    An invalid instruction is never stored and never sent.
        if (!PayloadGuard.isAcceptableOutbound(message)) return AckResult.REJECTED_INVALID

        // 2. Deduplication — deliberately BEFORE the expiry check.
        //
        //    If this id was accepted earlier and has since expired, the honest
        //    answer is still "already seen", not "expired". Answering EXPIRED
        //    would invite the cloud to treat it as never-handled.
        if (store.has(message.messageId)) {
            dedupHits++
            return AckResult.DUPLICATE_IGNORED
        }

        // 3. Expiry on arrival. Never send a stale operational message.
        if (now >= message.expiresAtMillis) return AckResult.REJECTED_EXPIRED

        // 4. Backpressure. Report it; never silently drop.
        if (store.sendableCount() >= config.localQueueMax) return AckResult.REJECTED_QUEUE_FULL

        // 5. Single atomic insert. The row is both queue entry and ledger entry.
        val entry = OutboxEntry(
            messageId = message.messageId,
            correlationId = message.correlationId,
            to = message.to,
            body = message.body,
            segmentsExpected = message.segmentsExpected,
            priority = message.priority,
            requestDeliveryReport = message.requestDeliveryReport,
            subscriptionHint = message.subscriptionHint,
            state = OutboxState.QUEUED,
            acceptedAtMillis = now,
            expiresAtMillis = message.expiresAtMillis
        )

        val inserted = store.insertIfAbsent(entry)
        if (!inserted) {
            // Lost a race with a concurrent intake of the same id. The other
            // writer owns it; this one must not send.
            dedupHits++
            return AckResult.DUPLICATE_IGNORED
        }
        return AckResult.ACCEPTED
    }
}
