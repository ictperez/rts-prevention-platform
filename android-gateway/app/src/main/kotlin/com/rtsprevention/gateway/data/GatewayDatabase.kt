package com.rtsprevention.gateway.data

import androidx.room.*
import com.rtsprevention.gateway.core.contract.InboundUpload
import com.rtsprevention.gateway.core.contract.Priority
import com.rtsprevention.gateway.core.inbound.InboundSpool
import com.rtsprevention.gateway.core.outbound.MessageStore
import com.rtsprevention.gateway.core.outbound.OutboxEntry
import com.rtsprevention.gateway.core.outbound.OutboxState

/**
 * The combined outbound queue and deduplication ledger.
 *
 * One table, deliberately — see [MessageStore] for why splitting them creates
 * an unrecoverable crash window in one direction or the other.
 *
 * Contains **no order or customer data**: a destination number, a rendered
 * body, and transport bookkeeping. Nothing here identifies an order.
 */
@Entity(tableName = "outbox")
data class OutboxRow(
    /** Cloud-issued. The dedup key, and therefore the primary key. */
    @PrimaryKey val messageId: String,
    val correlationId: String,
    val recipient: String,
    val body: String,
    val segmentsExpected: Int,
    val priority: String,
    val requestDeliveryReport: Boolean,
    val subscriptionHint: Int?,
    val state: String,
    val acceptedAtMillis: Long,
    val expiresAtMillis: Long,
    val attempt: Int,
    val lastAttemptAtMillis: Long?,
    val nextAttemptAtMillis: Long?,
    val sentAtMillis: Long?,
    val segmentsSent: Int?,
    val segmentsDelivered: Int?,
    val platformResultCode: Int?,
    val failureReason: String?,
    val statusReported: Boolean
)

@Entity(tableName = "inbound_spool")
data class InboundRow(
    @PrimaryKey val deviceMessageId: String,
    val sender: String,
    val recipient: String?,
    val body: String,
    val receivedAtDeviceMillis: Long,
    val partsCount: Int,
    val partsComplete: Boolean,
    val simSubscription: Int?,
    val correlationId: String
)

@Dao
interface OutboxDao {
    /**
     * The single atomic primitive the whole duplicate-prevention design rests
     * on.
     *
     * `OnConflictStrategy.IGNORE` returns -1 when the row already exists, so
     * the caller learns "already seen" without a separate read. Rewriting this
     * as `if (!exists) insert()` would reintroduce the race.
     */
    @Insert(onConflict = OnConflictStrategy.IGNORE)
    fun insertIfAbsent(row: OutboxRow): Long

    @Query("SELECT EXISTS(SELECT 1 FROM outbox WHERE messageId = :id)")
    fun exists(id: String): Boolean

    @Query("SELECT * FROM outbox WHERE messageId = :id")
    fun find(id: String): OutboxRow?

    @Query(
        """SELECT * FROM outbox
           WHERE state IN ('QUEUED','RETRY_SCHEDULED')
             AND (nextAttemptAtMillis IS NULL OR nextAttemptAtMillis <= :now)
           ORDER BY acceptedAtMillis ASC LIMIT :limit"""
    )
    fun findSendable(now: Long, limit: Int): List<OutboxRow>

    @Query("SELECT * FROM outbox WHERE state = 'SENDING' AND lastAttemptAtMillis <= :threshold")
    fun findStaleSending(threshold: Long): List<OutboxRow>

    @Query(
        """SELECT * FROM outbox
           WHERE statusReported = 0
             AND state IN ('DELIVERED','DELIVERY_FAILED','DELIVERY_UNKNOWN','SEND_FAILED','EXPIRED','INDETERMINATE')
           LIMIT :limit"""
    )
    fun findUnreportedTerminal(limit: Int): List<OutboxRow>

    /**
     * SENT rows still awaiting a delivery report.
     *
     * Queried rather than tracked in memory so that rows survive process
     * death. An in-memory set would strand every pre-restart SENT row: never
     * terminal, never reported, invisible to the cloud.
     */
    @Query(
        """SELECT * FROM outbox
           WHERE state = 'SENT' AND sentAtMillis IS NOT NULL AND sentAtMillis <= :sentBefore
           ORDER BY sentAtMillis ASC LIMIT :limit"""
    )
    fun findSentAwaitingDelivery(sentBefore: Long, limit: Int): List<OutboxRow>

    /** Send history for rehydrating the pacing window after a restart. */
    @Query(
        """SELECT sentAtMillis, segmentsSent, segmentsExpected FROM outbox
           WHERE sentAtMillis IS NOT NULL AND sentAtMillis >= :since"""
    )
    fun recentSends(since: Long): List<SentSample>

    @Update fun update(row: OutboxRow)

    @Query("SELECT COUNT(*) FROM outbox WHERE state IN ('QUEUED','RETRY_SCHEDULED')")
    fun sendableCount(): Int

    @Query("SELECT MIN(acceptedAtMillis) FROM outbox WHERE state IN ('QUEUED','RETRY_SCHEDULED')")
    fun oldestSendableAcceptedAt(): Long?

    /**
     * Prunes only TERMINAL rows, and only outside the dedup retention window.
     * Pruning a live row, or pruning too early, would make a redelivered
     * message sendable again.
     */
    @Query(
        """DELETE FROM outbox
           WHERE acceptedAtMillis < :cutoff
             AND state IN ('DELIVERED','DELIVERY_FAILED','DELIVERY_UNKNOWN','SEND_FAILED','EXPIRED','INDETERMINATE')"""
    )
    fun pruneTerminalBefore(cutoff: Long): Int

    @Query("SELECT * FROM outbox ORDER BY acceptedAtMillis DESC LIMIT 1")
    fun mostRecent(): OutboxRow?
}

/** Projection for pacer rehydration. */
data class SentSample(
    val sentAtMillis: Long,
    val segmentsSent: Int?,
    val segmentsExpected: Int
)

@Dao
interface InboundDao {
    @Insert(onConflict = OnConflictStrategy.IGNORE)
    fun insertIfAbsent(row: InboundRow): Long

    @Query("SELECT * FROM inbound_spool ORDER BY receivedAtDeviceMillis ASC LIMIT :limit")
    fun pending(limit: Int): List<InboundRow>

    @Query("DELETE FROM inbound_spool WHERE deviceMessageId IN (:ids)")
    fun acknowledge(ids: Collection<String>)

    @Query("SELECT COUNT(*) FROM inbound_spool")
    fun pendingCount(): Int

    @Query("SELECT MAX(receivedAtDeviceMillis) FROM inbound_spool")
    fun lastReceivedAtMillis(): Long?

    @Query("DELETE FROM inbound_spool")
    fun deleteAll(): Int
}

@Database(entities = [OutboxRow::class, InboundRow::class], version = 1, exportSchema = true)
abstract class GatewayDatabase : RoomDatabase() {
    abstract fun outboxDao(): OutboxDao
    abstract fun inboundDao(): InboundDao
}

// ---------------------------------------------------------------------------
// Adapters: Room rows <-> core types. The core module never sees Room.
// ---------------------------------------------------------------------------

class RoomMessageStore(private val dao: OutboxDao) : MessageStore {
    override fun insertIfAbsent(entry: OutboxEntry): Boolean = dao.insertIfAbsent(entry.toRow()) != -1L
    override fun has(messageId: String): Boolean = dao.exists(messageId)
    override fun find(messageId: String): OutboxEntry? = dao.find(messageId)?.toEntry()
    override fun findSendable(nowMillis: Long, limit: Int) = dao.findSendable(nowMillis, limit).map { it.toEntry() }
    override fun findStaleSending(thresholdMillis: Long) = dao.findStaleSending(thresholdMillis).map { it.toEntry() }
    override fun findUnreportedTerminal(limit: Int) = dao.findUnreportedTerminal(limit).map { it.toEntry() }
    override fun findSentAwaitingDelivery(sentBeforeMillis: Long, limit: Int) =
        dao.findSentAwaitingDelivery(sentBeforeMillis, limit).map { it.toEntry() }
    override fun recentSends(sinceMillis: Long): List<Pair<Long, Int>> =
        dao.recentSends(sinceMillis).map { it.sentAtMillis to (it.segmentsSent ?: it.segmentsExpected) }
    override fun update(entry: OutboxEntry) = dao.update(entry.toRow())
    override fun sendableCount(): Int = dao.sendableCount()
    override fun oldestSendableAcceptedAt(): Long? = dao.oldestSendableAcceptedAt()
    override fun pruneTerminalBefore(cutoffMillis: Long): Int = dao.pruneTerminalBefore(cutoffMillis)
}

class RoomInboundSpool(private val dao: InboundDao) : InboundSpool {
    override fun enqueue(upload: InboundUpload) { dao.insertIfAbsent(upload.toRow()) }
    override fun pending(limit: Int) = dao.pending(limit).map { it.toUpload() }
    override fun acknowledge(deviceMessageIds: Collection<String>) {
        if (deviceMessageIds.isNotEmpty()) dao.acknowledge(deviceMessageIds)
    }
    override fun pendingCount(): Int = dao.pendingCount()
    override fun lastReceivedAtMillis(): Long? = dao.lastReceivedAtMillis()
    override fun purgeAll(): Int = dao.deleteAll()
}

internal fun OutboxEntry.toRow() = OutboxRow(
    messageId, correlationId, to, body, segmentsExpected, priority.name, requestDeliveryReport,
    subscriptionHint, state.name, acceptedAtMillis, expiresAtMillis, attempt, lastAttemptAtMillis,
    nextAttemptAtMillis, sentAtMillis, segmentsSent, segmentsDelivered, platformResultCode,
    failureReason, statusReported
)

internal fun OutboxRow.toEntry() = OutboxEntry(
    messageId = messageId,
    correlationId = correlationId,
    to = recipient,
    body = body,
    segmentsExpected = segmentsExpected,
    priority = runCatching { Priority.valueOf(priority) }.getOrDefault(Priority.NORMAL),
    requestDeliveryReport = requestDeliveryReport,
    subscriptionHint = subscriptionHint,
    // An unrecognised persisted state fails closed to INDETERMINATE rather
    // than becoming sendable again.
    state = runCatching { OutboxState.valueOf(state) }.getOrDefault(OutboxState.INDETERMINATE),
    acceptedAtMillis = acceptedAtMillis,
    expiresAtMillis = expiresAtMillis,
    attempt = attempt,
    lastAttemptAtMillis = lastAttemptAtMillis,
    nextAttemptAtMillis = nextAttemptAtMillis,
    sentAtMillis = sentAtMillis,
    segmentsSent = segmentsSent,
    segmentsDelivered = segmentsDelivered,
    platformResultCode = platformResultCode,
    failureReason = failureReason,
    statusReported = statusReported
)

internal fun InboundUpload.toRow() = InboundRow(
    deviceMessageId, from, to, body, receivedAtDeviceMillis, partsCount, partsComplete,
    simSubscription, correlationId
)

internal fun InboundRow.toUpload() = InboundUpload(
    deviceMessageId, sender, recipient, body, receivedAtDeviceMillis, partsCount, partsComplete,
    simSubscription, correlationId
)
