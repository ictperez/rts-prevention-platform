package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.contract.AckResult
import com.rtsprevention.gateway.core.contract.MessageStatus
import com.rtsprevention.gateway.core.contract.Priority
import com.rtsprevention.gateway.core.outbound.*
import com.rtsprevention.gateway.core.support.*
import com.rtsprevention.gateway.core.util.MutableClock
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

@DisplayName("Outbound intake: retrieval, persistence, expiry, dedup, backpressure")
class OutboundIntakeTest {

    private val clock = MutableClock(1_000_000L)
    private val store = FakeMessageStore()
    private val config = Fixtures.config()
    private val intake = MessageIntake(store, clock, config)

    // --- 3. Successful outbound message retrieval ---

    @Test
    fun `a valid leased message is accepted and queued`() {
        val ack = intake.accept(Fixtures.message(nowMillis = clock.nowMillis()))
        assertEquals(AckResult.ACCEPTED, ack.result)
        assertEquals(OutboxState.QUEUED, store.find("msg_test_001")?.state)
        assertEquals(1, store.sendableCount())
    }

    @Test
    fun `a batch is accepted message by message`() {
        val batch = (1..5).map { Fixtures.message(id = "msg_batch_$it", nowMillis = clock.nowMillis()) }
        val acks = intake.acceptAll(batch)
        assertEquals(5, acks.count { it.result == AckResult.ACCEPTED })
        assertEquals(5, store.sendableCount())
    }

    // --- 4. Outbound queue persistence ---

    @Test
    fun `accepted messages survive a simulated process restart`() {
        intake.acceptAll((1..3).map { Fixtures.message(id = "msg_persist_$it", nowMillis = clock.nowMillis()) })
        val persisted = store.snapshot()

        val revived = FakeMessageStore().apply { restoreFrom(persisted) }
        assertEquals(3, revived.sendableCount())
        assertTrue(revived.has("msg_persist_2"))
        assertEquals(OutboxState.QUEUED, revived.find("msg_persist_2")?.state)
    }

    @Test
    fun `the stored row carries no order or customer fields`() {
        intake.accept(Fixtures.message(nowMillis = clock.nowMillis()))
        val entry = store.find("msg_test_001")!!
        // The type simply has nowhere to put such data — asserted by naming the
        // full property set the device retains.
        val retained = setOf(
            "messageId", "correlationId", "to", "body", "segmentsExpected", "priority",
            "requestDeliveryReport", "subscriptionHint", "state", "acceptedAtMillis",
            "expiresAtMillis", "attempt", "lastAttemptAtMillis", "nextAttemptAtMillis",
            "sentAtMillis", "segmentsSent", "segmentsDelivered", "platformResultCode",
            "failureReason", "statusReported"
        )
        val actual = OutboxEntry::class.java.declaredFields.map { it.name }.toSet()
        val unexpected = actual - retained
        assertTrue(unexpected.isEmpty(), "OutboxEntry gained unexpected fields: $unexpected")
        assertEquals(Fixtures.TEST_NUMBER, entry.to)
    }

    // --- 5. Message expiry ---

    @Test
    fun `a message already past its expiry is rejected on arrival`() {
        val stale = Fixtures.message(id = "msg_stale", nowMillis = clock.nowMillis(), ttlMillis = 1000)
        clock.advanceSeconds(60)
        val ack = intake.accept(stale)
        assertEquals(AckResult.REJECTED_EXPIRED, ack.result)
        assertFalse(store.has("msg_stale"), "an expired message is never stored or sent")
    }

    @Test
    fun `a message that expires while queued is expired, not sent`() {
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }
        intake.accept(Fixtures.message(id = "msg_ttl", nowMillis = clock.nowMillis(), ttlMillis = 60_000))

        clock.advanceSeconds(120)
        val reports = coordinator.expireOverdue()

        assertEquals(1, reports.size)
        assertEquals(MessageStatus.EXPIRED, reports.first().status)
        assertEquals(OutboxState.EXPIRED, store.find("msg_ttl")?.state)
        assertTrue(coordinator.nextToSend() !is SendDecision.Send, "an expired message must never be selected")
    }

    // --- 6. Device-side deduplication ---

    @Test
    fun `a repeated message id is refused without being stored twice`() {
        val msg = Fixtures.message(id = "msg_dup", nowMillis = clock.nowMillis())
        assertEquals(AckResult.ACCEPTED, intake.accept(msg).result)
        assertEquals(AckResult.DUPLICATE_IGNORED, intake.accept(msg).result)
        assertEquals(1, store.all().count { it.messageId == "msg_dup" })
    }

    @Test
    fun `dedup wins over expiry so the cloud is told the truth`() {
        // Accepted while valid, then redelivered after it expired. The honest
        // answer is "already seen", not "expired" — EXPIRED would suggest the
        // device never handled it.
        val id = "msg_dup_then_expire"
        assertEquals(
            AckResult.ACCEPTED,
            intake.accept(Fixtures.message(id = id, nowMillis = clock.nowMillis(), ttlMillis = 60_000)).result
        )
        clock.advanceSeconds(600)
        val ack = intake.accept(Fixtures.message(id = id, nowMillis = 1_000_000L, ttlMillis = 60_000))
        assertEquals(AckResult.DUPLICATE_IGNORED, ack.result)
    }

    @Test
    fun `dedup survives terminal states because terminal rows are retained`() {
        val id = "msg_terminal_dedup"
        intake.accept(Fixtures.message(id = id, nowMillis = clock.nowMillis()))
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }
        val d = coordinator.nextToSend() as SendDecision.Send
        coordinator.recordSent(d.entry.messageId, 1)

        assertEquals(AckResult.DUPLICATE_IGNORED, intake.accept(Fixtures.message(id = id)).result)
    }

    @Test
    fun `pruning never removes a row inside the retention window`() {
        val id = "msg_prune"
        intake.accept(Fixtures.message(id = id, nowMillis = clock.nowMillis()))
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }
        val d = coordinator.nextToSend() as SendDecision.Send
        coordinator.recordSent(d.entry.messageId, 1)

        // Cutoff before the row was accepted: nothing may be pruned, or a
        // redelivery would become sendable again.
        assertEquals(0, store.pruneTerminalBefore(cutoffMillis = 999_999L))
        assertTrue(store.has(id))
    }

    @Test
    fun `pruning never removes a non-terminal row`() {
        intake.accept(Fixtures.message(id = "msg_live", nowMillis = clock.nowMillis()))
        assertEquals(0, store.pruneTerminalBefore(cutoffMillis = Long.MAX_VALUE))
        assertTrue(store.has("msg_live"))
    }

    // --- 8. Duplicate cloud delivery + backpressure ---

    @Test
    fun `queue capacity produces backpressure rather than a silent drop`() {
        val small = Fixtures.config(localQueueMax = 2)
        val limited = MessageIntake(store, clock, small)
        assertEquals(AckResult.ACCEPTED, limited.accept(Fixtures.message(id = "msg_q1")).result)
        assertEquals(AckResult.ACCEPTED, limited.accept(Fixtures.message(id = "msg_q2")).result)

        val ack = limited.accept(Fixtures.message(id = "msg_q3"))
        assertEquals(AckResult.REJECTED_QUEUE_FULL, ack.result)
        assertFalse(store.has("msg_q3"), "a rejected message is not stored, so the cloud may safely redeliver it")
    }

    @Test
    fun `priority orders the queue but never bypasses pacing`() {
        val paced = Fixtures.config(sendMinIntervalSeconds = 60)
        val pacer = Pacer(paced)
        val coordinator = SendCoordinator(store, pacer, clock, paced).apply { maySend = true }
        val pacedIntake = MessageIntake(store, clock, paced)

        pacedIntake.accept(Fixtures.message(id = "msg_low", priority = Priority.LOW, nowMillis = clock.nowMillis()))
        pacedIntake.accept(Fixtures.message(id = "msg_high", priority = Priority.HIGH, nowMillis = clock.nowMillis()))

        val first = coordinator.nextToSend()
        assertTrue(first is SendDecision.Send)
        assertEquals("msg_high", first.entry.messageId, "HIGH is selected first")
        coordinator.recordSent("msg_high", 1)

        // The next message must wait for the pacing interval even though one is
        // queued and ready.
        val second = coordinator.nextToSend()
        assertTrue(second is SendDecision.Wait, "pacing applies regardless of priority")
    }
}
