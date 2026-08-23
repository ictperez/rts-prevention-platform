package com.rtsprevention.gateway.core.outbound

import com.rtsprevention.gateway.core.contract.GatewayConfig
import com.rtsprevention.gateway.core.contract.MessageStatus
import com.rtsprevention.gateway.core.contract.StatusReport
import com.rtsprevention.gateway.core.util.Clock

/**
 * A pre-send safety gate.
 *
 * Consulted immediately before any message is selected for sending. It exists
 * because the platform can revoke SMS permission, eject a SIM, or lose
 * telephony at any moment — including between the cloud's last heartbeat and
 * the next send. Without this check the gateway would keep handing messages to
 * a radio that cannot deliver them, burning attempts and producing misleading
 * failures.
 *
 * Returns null when sending is permitted, or a human-readable blocking reason.
 */
fun interface SendGate {
    fun blockingReason(): String?
}

/** What the caller should do next with a candidate message. */
sealed interface SendDecision {
    /** Hand to the platform now. The row has already been marked SENDING. */
    data class Send(val entry: OutboxEntry) : SendDecision
    /** Nothing is due. Check again at [notBeforeMillis], or on a new lease. */
    data class Wait(val notBeforeMillis: Long) : SendDecision
    /** Sending is halted (paused, or the device may not send). */
    data class Halted(val reason: String) : SendDecision
}

/**
 * Owns the outbound state machine.
 *
 * All time and all persistence arrive through injected collaborators, so every
 * transition below is exercised in unit tests without a device, a network or a
 * real clock.
 */
class SendCoordinator(
    private val store: MessageStore,
    private val pacer: Pacer,
    private val clock: Clock,
    private val config: GatewayConfig,
    /**
     * Device-side preconditions (permissions, SIM, telephony). Defaults to
     * "no opinion" so the core can be tested standalone; :app always supplies
     * a real gate.
     */
    private val gate: SendGate = SendGate { null }
) {

    /** Set from a PAUSE_SENDING / RESUME_SENDING command, or an unhealthy state. */
    var paused: Boolean = false

    /**
     * Whether the cloud currently permits this device to send.
     *
     * **Defaults to false — fail closed.** Sending is enabled only after the
     * cloud confirms `ACTIVE` in *this* session. A device that reboots while
     * suspended must not resume sending from its local queue merely because a
     * fresh object was constructed with an optimistic default.
     */
    var maySend: Boolean = false

    /**
     * Chooses the next message to send and marks it SENDING.
     *
     * Marking happens **before** the send is attempted, so a process death
     * mid-send leaves evidence. [recoverStaleSending] then resolves it without
     * ever resending blind.
     */
    fun nextToSend(): SendDecision {
        val now = clock.nowMillis()
        if (!maySend) return SendDecision.Halted("device not permitted to send by cloud")
        if (paused) return SendDecision.Halted("sending paused by cloud command")

        // Device-side preconditions, checked on every selection rather than
        // once at startup: permissions can be revoked and a SIM ejected at any
        // moment, including between heartbeats.
        gate.blockingReason()?.let { return SendDecision.Halted(it) }

        // Expire anything past its deadline before considering it for sending.
        expireOverdue(now)

        val candidates = store.findSendable(now, limit = 10)
        if (candidates.isEmpty()) return SendDecision.Wait(now + config.pollIdleIntervalSeconds * 1000L)

        // Priority first, then oldest-accepted. Priority orders the queue; it
        // never bypasses pacing.
        val ordered = candidates.sortedWith(
            compareBy({ it.priority.ordinal }, { it.acceptedAtMillis })
        )

        val next = ordered.first()
        val allowedAt = pacer.nextAllowedAt(now, next.segmentsExpected)
        if (allowedAt > now) return SendDecision.Wait(allowedAt)

        val marked = next.copy(
            state = OutboxState.SENDING,
            attempt = next.attempt + 1,
            lastAttemptAtMillis = now,
            nextAttemptAtMillis = null
        )
        store.update(marked)
        return SendDecision.Send(marked)
    }

    /** Platform accepted the message for transmission. */
    fun recordSent(messageId: String, segmentsSent: Int): StatusReport? {
        val entry = store.find(messageId) ?: return null
        val now = clock.nowMillis()
        pacer.recordSend(now, segmentsSent)
        val updated = entry.copy(
            state = OutboxState.SENT,
            sentAtMillis = now,
            segmentsSent = segmentsSent,
            platformResultCode = null,
            failureReason = null
        )
        store.update(updated)
        return report(updated, MessageStatus.SENT, now)
    }

    /**
     * Platform reported a send failure.
     *
     * A transient failure is rescheduled with backoff; a permanent one is
     * terminal immediately (AG-6.2). Note that the pacer records the attempt
     * either way — a failed send still consumed a slot on the radio.
     */
    fun recordSendFailure(messageId: String, resultCode: Int, maxAttempts: Int = 5): StatusReport? {
        val entry = store.find(messageId) ?: return null
        val now = clock.nowMillis()
        pacer.recordSend(now, entry.segmentsExpected)

        val kind = FailureClassifier.classify(resultCode)
        val reason = FailureClassifier.describe(resultCode)

        val retryable = kind == FailureKind.TRANSIENT && entry.attempt < maxAttempts
        return if (retryable) {
            val delay = Backoff.delayMillis(entry.attempt, jitterSeed = messageId.hashCode().toLong())
            val updated = entry.copy(
                state = OutboxState.RETRY_SCHEDULED,
                nextAttemptAtMillis = now + delay,
                platformResultCode = resultCode,
                failureReason = reason
            )
            store.update(updated)
            report(updated, MessageStatus.RETRYING, now)
        } else {
            val updated = entry.copy(
                state = OutboxState.SEND_FAILED,
                platformResultCode = resultCode,
                failureReason = reason
            )
            store.update(updated)
            report(updated, MessageStatus.SEND_FAILED, now)
        }
    }

    /**
     * Resolves rows left SENDING by a process death.
     *
     * **These are never re-sent.** The SMS may already have reached the
     * network, and a duplicate cannot be recalled, so the row becomes
     * [OutboxState.INDETERMINATE] and the cloud is told exactly that. Deciding
     * what to do about an indeterminate message is a cloud judgement with the
     * order context this device deliberately does not have (AG-6.5).
     */
    fun recoverStaleSending(): List<StatusReport> {
        val now = clock.nowMillis()
        val threshold = now - config.sendingStaleSeconds * 1000L
        return store.findStaleSending(threshold).map { entry ->
            val updated = entry.copy(
                state = OutboxState.INDETERMINATE,
                failureReason = "process ended while send was in flight; outcome unknown"
            )
            store.update(updated)
            report(updated, MessageStatus.SEND_INDETERMINATE, now)
        }
    }

    /** Moves past-deadline sendable rows to EXPIRED. Returns their reports. */
    fun expireOverdue(nowMillis: Long = clock.nowMillis()): List<StatusReport> {
        val due = store.findSendable(Long.MAX_VALUE, limit = 500).filter { it.isExpiredAt(nowMillis) }
        return due.map { entry ->
            val updated = entry.copy(
                state = OutboxState.EXPIRED,
                failureReason = "expired before send"
            )
            store.update(updated)
            report(updated, MessageStatus.EXPIRED, nowMillis)
        }
    }

    /**
     * Restores the pacing window from persisted send history.
     *
     * Called once at startup. Without it the pacer starts empty after every
     * reboot and could immediately burst a full window of messages — the exact
     * behaviour the Android outgoing-SMS guard punishes.
     */
    fun rehydratePacer() {
        val since = clock.nowMillis() - config.sendWindowSeconds * 1000L
        store.recentSends(since)
            .sortedBy { it.first }
            .forEach { (at, segments) -> pacer.recordSend(at, segments) }
    }

    /** Marks a terminal row's status as accepted by the cloud. */
    fun markStatusReported(messageId: String) {
        store.find(messageId)?.let { store.update(it.copy(statusReported = true)) }
    }

    fun pendingStatusReports(limit: Int = 50): List<StatusReport> =
        store.findUnreportedTerminal(limit).map { entry ->
            report(entry, entry.state.toMessageStatus(), entry.sentAtMillis ?: entry.acceptedAtMillis)
        }

    private fun report(entry: OutboxEntry, status: MessageStatus, atMillis: Long) = StatusReport(
        messageId = entry.messageId,
        correlationId = entry.correlationId,
        status = status,
        occurredAtMillis = atMillis,
        segmentsSent = entry.segmentsSent,
        segmentsDelivered = entry.segmentsDelivered,
        platformResultCode = entry.platformResultCode,
        reason = entry.failureReason,
        attempt = entry.attempt
    )
}

internal fun OutboxState.toMessageStatus(): MessageStatus = when (this) {
    OutboxState.SENT -> MessageStatus.SENT
    OutboxState.DELIVERED -> MessageStatus.DELIVERED
    OutboxState.DELIVERY_FAILED -> MessageStatus.DELIVERY_FAILED
    OutboxState.DELIVERY_UNKNOWN -> MessageStatus.DELIVERY_UNKNOWN
    OutboxState.SEND_FAILED -> MessageStatus.SEND_FAILED
    OutboxState.EXPIRED -> MessageStatus.EXPIRED
    OutboxState.INDETERMINATE -> MessageStatus.SEND_INDETERMINATE
    OutboxState.RETRY_SCHEDULED -> MessageStatus.RETRYING
    OutboxState.QUEUED, OutboxState.SENDING -> MessageStatus.RETRYING
}
