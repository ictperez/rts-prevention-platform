package com.rtsprevention.gateway.core.support

import com.rtsprevention.gateway.core.contract.*
import com.rtsprevention.gateway.core.platform.CarrierMetadata
import com.rtsprevention.gateway.core.inbound.InboundSpool
import com.rtsprevention.gateway.core.outbound.MessageStore
import com.rtsprevention.gateway.core.outbound.OutboxEntry
import com.rtsprevention.gateway.core.outbound.OutboxState

/**
 * In-memory [MessageStore] with the same semantics the Room implementation
 * must provide.
 *
 * [insertIfAbsent] is the important one: it is a single atomic check-and-insert,
 * mirroring `INSERT OR IGNORE` plus a changed-rows check. Implementing it as
 * a separate `has()` then `insert()` would reintroduce exactly the race the
 * design removes, so the fake models the atomic form.
 */
class FakeMessageStore : MessageStore {

    private val rows = LinkedHashMap<String, OutboxEntry>()

    /** Survives a simulated process death; used by restart-recovery tests. */
    fun snapshot(): Map<String, OutboxEntry> = LinkedHashMap(rows)
    fun restoreFrom(other: Map<String, OutboxEntry>) { rows.clear(); rows.putAll(other) }
    fun all(): List<OutboxEntry> = rows.values.toList()

    @Synchronized
    override fun insertIfAbsent(entry: OutboxEntry): Boolean {
        if (rows.containsKey(entry.messageId)) return false
        rows[entry.messageId] = entry
        return true
    }

    override fun has(messageId: String): Boolean = rows.containsKey(messageId)

    override fun find(messageId: String): OutboxEntry? = rows[messageId]

    override fun findSendable(nowMillis: Long, limit: Int): List<OutboxEntry> =
        rows.values.filter { it.state.isSendable && (it.nextAttemptAtMillis ?: 0L) <= nowMillis }
            .take(limit)

    override fun findStaleSending(thresholdMillis: Long): List<OutboxEntry> =
        rows.values.filter {
            it.state == OutboxState.SENDING && (it.lastAttemptAtMillis ?: 0L) <= thresholdMillis
        }

    override fun findUnreportedTerminal(limit: Int): List<OutboxEntry> =
        rows.values.filter { it.state.isTerminal && !it.statusReported }.take(limit)

    override fun findSentAwaitingDelivery(sentBeforeMillis: Long, limit: Int): List<OutboxEntry> =
        rows.values.filter { it.state == OutboxState.SENT && (it.sentAtMillis ?: Long.MAX_VALUE) <= sentBeforeMillis }
            .take(limit)

    override fun recentSends(sinceMillis: Long): List<Pair<Long, Int>> =
        rows.values.mapNotNull { row ->
            val at = row.sentAtMillis ?: return@mapNotNull null
            if (at < sinceMillis) null else at to (row.segmentsSent ?: row.segmentsExpected)
        }

    override fun update(entry: OutboxEntry) { rows[entry.messageId] = entry }

    override fun sendableCount(): Int = rows.values.count { it.state.isSendable }

    override fun oldestSendableAcceptedAt(): Long? =
        rows.values.filter { it.state.isSendable }.minOfOrNull { it.acceptedAtMillis }

    override fun pruneTerminalBefore(cutoffMillis: Long): Int {
        val doomed = rows.values.filter { it.state.isTerminal && it.acceptedAtMillis < cutoffMillis }
        doomed.forEach { rows.remove(it.messageId) }
        return doomed.size
    }
}

class FakeInboundSpool : InboundSpool {
    private val rows = LinkedHashMap<String, InboundUpload>()
    private var lastReceived: Long? = null

    override fun enqueue(upload: InboundUpload) {
        rows[upload.deviceMessageId] = upload
        lastReceived = upload.receivedAtDeviceMillis
    }
    override fun pending(limit: Int): List<InboundUpload> = rows.values.take(limit)
    override fun acknowledge(deviceMessageIds: Collection<String>) { deviceMessageIds.forEach { rows.remove(it) } }
    override fun pendingCount(): Int = rows.size
    override fun lastReceivedAtMillis(): Long? = lastReceived
    override fun purgeAll(): Int = rows.size.also { rows.clear() }
    fun snapshot(): Map<String, InboundUpload> = LinkedHashMap(rows)
    fun restoreFrom(other: Map<String, InboundUpload>) { rows.clear(); rows.putAll(other) }
}

/**
 * Stands in for the Android radio.
 *
 * The only thing most tests care about is [transmissions] — how many SMS were
 * actually put on the air for a given message id. The whole point of the dedup
 * design is that this never exceeds one per id.
 */
class FakeSmsRadio {
    data class Transmission(val messageId: String, val to: String, val body: String, val atMillis: Long)

    val transmissions = mutableListOf<Transmission>()
    var nextResultCode: Int? = null

    fun send(messageId: String, to: String, body: String, atMillis: Long): Int {
        transmissions += Transmission(messageId, to, body, atMillis)
        return nextResultCode ?: -1
    }

    fun countFor(messageId: String): Int = transmissions.count { it.messageId == messageId }
    fun reset() { transmissions.clear(); nextResultCode = null }
}

/** Deterministic pseudo-random source so generated ids are reproducible. */
class SeededRandom(seed: Long = 42) {
    private var state = seed
    fun next(): Int { state = state * 6364136223846793005L + 1442695040888963407L; return (state ushr 33).toInt() }
}

object Fixtures {
    const val TEST_NUMBER = "+63900000001"

    fun config(
        localQueueMax: Int = 500,
        sendMinIntervalSeconds: Int = 0,
        sendWindowMax: Int = 1000,
        sendWindowSeconds: Int = 1800,
        sendingStaleSeconds: Int = 120
    ) = GatewayConfig(
        localQueueMax = localQueueMax,
        sendMinIntervalSeconds = sendMinIntervalSeconds,
        sendWindowMax = sendWindowMax,
        sendWindowSeconds = sendWindowSeconds,
        sendingStaleSeconds = sendingStaleSeconds
    )

    fun message(
        id: String = "msg_test_001",
        to: String = TEST_NUMBER,
        body: String = "RTS Gateway test message",
        nowMillis: Long = 1_000_000L,
        ttlMillis: Long = 3_600_000L,
        segments: Int = 1,
        priority: Priority = Priority.NORMAL
    ) = OutboundMessage(
        messageId = id,
        correlationId = "cor_test_001",
        to = to,
        body = body,
        segmentsExpected = segments,
        priority = priority,
        createdAtMillis = nowMillis,
        expiresAtMillis = nowMillis + ttlMillis,
        leaseExpiresAtMillis = nowMillis + 300_000L,
        requestDeliveryReport = true
    )

    fun deviceState(
        simPresent: Boolean = true,
        simMatches: Boolean = true,
        connected: Boolean = true,
        battery: Int = 100,
        charging: Boolean = true,
        carrier: CarrierMetadata = CarrierMetadata.UNKNOWN
    ) = DeviceState(
        simPresent = simPresent,
        simIdentityHash = "sha256-fake",
        simIdentityMatches = simMatches,
        networkType = if (connected) NetworkType.WIFI else NetworkType.NONE,
        networkConnected = connected,
        signalStrengthLevel = 3,
        batteryLevel = battery,
        batteryCharging = charging,
        storageAvailableMb = 4096,
        prepaidBalance = null,
        prepaidBalanceAvailable = false,
        carrier = carrier
    )

    fun permissions(
        send: Boolean = true,
        receive: Boolean = true,
        restrictedUnlocked: Boolean = true,
        batteryExempt: Boolean = true,
        notifications: Boolean = true
    ) = PermissionState(send, receive, restrictedUnlocked, batteryExempt, notifications)
}
