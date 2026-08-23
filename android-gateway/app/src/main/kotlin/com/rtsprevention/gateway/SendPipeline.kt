package com.rtsprevention.gateway

import com.rtsprevention.gateway.core.contract.GatewayConfig
import com.rtsprevention.gateway.core.contract.StatusReport
import com.rtsprevention.gateway.core.delivery.DeliveryAggregator
import com.rtsprevention.gateway.core.delivery.PartDeliveryResult
import com.rtsprevention.gateway.core.outbound.*
import com.rtsprevention.gateway.platform.LogStore
import com.rtsprevention.gateway.sms.SmsDispatchException
import com.rtsprevention.gateway.sms.SmsSender
import java.util.concurrent.ConcurrentHashMap

/**
 * Drives outbound sending on the device.
 *
 * Thin by design: every decision — what may be sent, when, whether a failure is
 * retryable, what an interrupted send means — is made by [SendCoordinator] in
 * `:gateway-core`, which is unit-tested without a device. This class only
 * performs the I/O those decisions call for.
 */
class SendPipeline(
    private val coordinator: SendCoordinator,
    private val aggregator: DeliveryAggregator,
    private val store: MessageStore,
    private val sender: SmsSender,
    private val logs: LogStore,
    private val config: GatewayConfig,
    private val onStatus: (StatusReport) -> Unit
) {

    private val partsSent = ConcurrentHashMap<String, MutableSet<Int>>()

    /**
     * Sends everything currently due.
     *
     * @return true when the queue is drained or legitimately waiting;
     *         false when the caller should retry.
     */
    fun drainDue(): Boolean {
        var progressed = true
        while (progressed) {
            progressed = false
            when (val decision = coordinator.nextToSend()) {
                is SendDecision.Send -> {
                    dispatch(decision.entry)
                    progressed = true
                }
                is SendDecision.Wait -> return true
                is SendDecision.Halted -> {
                    logs.append("send halted: ${decision.reason}")
                    return true
                }
            }
        }
        return true
    }

    private fun dispatch(entry: OutboxEntry) {
        // The row was marked SENDING before we got here, so a process death
        // now leaves evidence rather than an invisible gap.
        try {
            val segments = sender.send(entry)
            logs.appendSend(entry.messageId, entry.to, entry.body, "handed to radio ($segments segment(s))")
            // The SENT status is confirmed by the platform callback, not here.
        } catch (e: SmsDispatchException) {
            // A throw means the message never reached the radio, which is a
            // cleaner outcome than silence — it can be classified normally.
            logs.appendSend(entry.messageId, entry.to, entry.body, "dispatch threw: ${e.cause?.javaClass?.simpleName}")
            coordinator.recordSendFailure(entry.messageId, SendResultCodes.ERROR_GENERIC_FAILURE)?.let(onStatus)
        }
    }

    /** Platform confirmed one part was sent. */
    fun onPartSent(messageId: String, partIndex: Int) {
        val entry = store.find(messageId) ?: return
        val seen = partsSent.getOrPut(messageId) { java.util.Collections.synchronizedSet(mutableSetOf()) }
        seen += partIndex
        if (seen.size >= entry.segmentsExpected.coerceAtLeast(1)) {
            partsSent.remove(messageId)
            // The SENT state is persisted, which is what makes the message
            // findable for delivery settlement later even across a restart.
            coordinator.recordSent(messageId, seen.size)?.let(onStatus)
        }
    }

    fun onSendFailed(messageId: String, resultCode: Int) {
        partsSent.remove(messageId)
        logs.append("send failed $messageId code=$resultCode (${FailureClassifier.describe(resultCode)})")
        coordinator.recordSendFailure(messageId, resultCode)?.let(onStatus)
    }

    /**
     * A carrier delivery report arrived.
     *
     * This is the **only** basis on which delivery is ever claimed. Whether
     * the carrier sends these at all is UNVERIFIED (V1, scoped to SMART).
     */
    fun onDeliveryResult(messageId: String, result: PartDeliveryResult) {
        aggregator.recordPart(messageId, result)?.let(onStatus)
    }

    /**
     * Settles messages that were sent but never reported on.
     *
     * Produces DELIVERY_UNKNOWN — a normal terminal state, never a failure.
     * If silence were treated as failure and the carrier simply does not send
     * reports, every customer would be marked unreachable.
     */
    fun settleUnreportedDeliveries() {
        // Candidates come from the store, so rows sent before a restart are
        // still settled rather than stranded in SENT forever.
        aggregator.settleUnreported().forEach(onStatus)
    }

    /**
     * Resolves sends interrupted by a process death.
     *
     * These become INDETERMINATE and are reported as such. They are **never**
     * re-sent: the SMS may already have reached the network, a duplicate
     * cannot be recalled, and deciding what to do about it needs the order
     * context this device deliberately does not have.
     */
    fun recoverInterrupted() {
        coordinator.recoverStaleSending().forEach {
            logs.append("recovered interrupted send ${it.messageId} → SEND_INDETERMINATE (not re-sent)")
            onStatus(it)
        }
        coordinator.expireOverdue().forEach(onStatus)
    }

    /**
     * Prunes terminal rows past the dedup retention window.
     *
     * The one job that could reintroduce duplicate sends if it were wrong, so
     * it only ever removes terminal rows older than the retention window.
     */
    fun pruneExpiredLedgerRows() {
        val cutoff = System.currentTimeMillis() - config.dedupRetentionHours * 3600_000L
        val removed = store.pruneTerminalBefore(cutoff)
        if (removed > 0) logs.append("pruned $removed terminal rows older than ${config.dedupRetentionHours}h")
    }

    fun pendingCount(): Int = store.sendableCount()
    fun pendingStatuses(limit: Int = 50): List<StatusReport> = coordinator.pendingStatusReports(limit)
    fun markReported(messageId: String) = coordinator.markStatusReported(messageId)

    fun setPaused(paused: Boolean) { coordinator.paused = paused }
    fun setMaySend(maySend: Boolean) { coordinator.maySend = maySend }

    /** Restores the pacing window from persisted history. Called once at startup. */
    fun rehydratePacing() = coordinator.rehydratePacer()
}
