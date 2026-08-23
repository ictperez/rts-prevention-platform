package com.rtsprevention.gateway.core.outbound

/**
 * Persistent outbound queue **and** deduplication ledger — deliberately one
 * store, not two.
 *
 * ### Why one table
 *
 * A separate ledger would need writing alongside the queue row, and a crash
 * between those two writes is unrecoverable in one direction or the other:
 *
 *  - ledger first, queue second → crash leaves the id marked "seen" with
 *    nothing to send. The message is **silently lost** and redelivery is
 *    refused.
 *  - queue first, ledger second → crash leaves a sendable row with no ledger
 *    entry. Redelivery is accepted and the customer is **messaged twice**.
 *
 * Making the queue row *be* the ledger removes the window entirely: acceptance
 * is a single insert, and "have I seen this id?" is a lookup in the same table.
 *
 * Terminal rows are therefore **retained** for the dedup retention window
 * (`GatewayConfig.dedupRetentionHours`) rather than deleted on completion.
 *
 * ### The one primitive that must be atomic
 *
 * [insertIfAbsent] must be a single atomic operation (in SQLite:
 * `INSERT OR IGNORE` plus a changed-rows check). Implementing it as
 * `if (!has(id)) insert(id)` reintroduces the race this design exists to
 * remove.
 */
interface MessageStore {

    /**
     * Insert if and only if [entry]'s `messageId` is absent.
     *
     * @return true if the row was inserted (first time seen);
     *         false if the id was already present (**duplicate — do not send**).
     */
    fun insertIfAbsent(entry: OutboxEntry): Boolean

    /** True if this message id has ever been accepted, in any state. */
    fun has(messageId: String): Boolean

    fun find(messageId: String): OutboxEntry?

    /** Sendable rows (QUEUED or RETRY_SCHEDULED) due at or before [nowMillis]. */
    fun findSendable(nowMillis: Long, limit: Int): List<OutboxEntry>

    /** Rows stuck in SENDING since before [thresholdMillis]. */
    fun findStaleSending(thresholdMillis: Long): List<OutboxEntry>

    /** Terminal rows whose status the cloud has not yet acknowledged. */
    fun findUnreportedTerminal(limit: Int): List<OutboxEntry>

    fun update(entry: OutboxEntry)

    /** Count of rows still awaiting a send. */
    fun sendableCount(): Int

    /** Acceptance timestamp of the oldest sendable row, or null. */
    fun oldestSendableAcceptedAt(): Long?

    /**
     * Delete terminal rows accepted before [cutoffMillis].
     *
     * **Never prune a non-terminal row**, and never prune inside the dedup
     * retention window — doing either would make a redelivered message
     * sendable again.
     */
    fun pruneTerminalBefore(cutoffMillis: Long): Int
}
