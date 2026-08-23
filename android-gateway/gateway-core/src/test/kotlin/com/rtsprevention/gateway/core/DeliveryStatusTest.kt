package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.contract.MessageStatus
import com.rtsprevention.gateway.core.delivery.DeliveryAggregator
import com.rtsprevention.gateway.core.delivery.PartDeliveryResult
import com.rtsprevention.gateway.core.outbound.*
import com.rtsprevention.gateway.core.support.*
import com.rtsprevention.gateway.core.util.MutableClock
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

@DisplayName("Delivery reports, retry classification and DELIVERY_UNKNOWN")
class DeliveryStatusTest {

    private val clock = MutableClock(1_000_000L)
    private val store = FakeMessageStore()
    private val config = Fixtures.config()
    private val intake = MessageIntake(store, clock, config)
    private val coordinator = SendCoordinator(store, Pacer(config), clock, config)
    private val aggregator = DeliveryAggregator(store, clock, deliveryWindowSeconds = 300)

    private fun queueAndSend(id: String, segments: Int = 1): OutboxEntry {
        intake.accept(Fixtures.message(id = id, nowMillis = clock.nowMillis(), segments = segments))
        val d = coordinator.nextToSend() as SendDecision.Send
        coordinator.recordSent(d.entry.messageId, segments)
        return store.find(id)!!
    }

    // --- 10. Delivery report handling ---

    @Test
    fun `a single-part delivery report marks the message delivered`() {
        queueAndSend("msg_del_1")
        val report = aggregator.recordPart("msg_del_1", PartDeliveryResult(0, delivered = true))
        assertNotNull(report)
        assertEquals(MessageStatus.DELIVERED, report.status)
        assertEquals(OutboxState.DELIVERED, store.find("msg_del_1")?.state)
    }

    @Test
    fun `a multipart message is delivered only when every part is`() {
        queueAndSend("msg_del_multi", segments = 3)
        assertNull(aggregator.recordPart("msg_del_multi", PartDeliveryResult(0, true)))
        assertNull(aggregator.recordPart("msg_del_multi", PartDeliveryResult(1, true)))
        val final = aggregator.recordPart("msg_del_multi", PartDeliveryResult(2, true))
        assertNotNull(final)
        assertEquals(MessageStatus.DELIVERED, final.status)
        assertEquals(3, final.segmentsDelivered)
    }

    @Test
    fun `any failed part fails the whole message`() {
        queueAndSend("msg_del_partfail", segments = 3)
        aggregator.recordPart("msg_del_partfail", PartDeliveryResult(0, true))
        val report = aggregator.recordPart("msg_del_partfail", PartDeliveryResult(1, delivered = false))
        assertNotNull(report)
        assertEquals(MessageStatus.DELIVERY_FAILED, report.status)
        assertEquals(OutboxState.DELIVERY_FAILED, store.find("msg_del_partfail")?.state)
    }

    // --- 11. DELIVERY_UNKNOWN handling ---

    @Test
    fun `silence settles to DELIVERY_UNKNOWN, never to a failure`() {
        queueAndSend("msg_silent")
        clock.advanceSeconds(400) // past the delivery window

        val reports = aggregator.settleUnreported(listOf("msg_silent"))

        assertEquals(1, reports.size)
        assertEquals(
            MessageStatus.DELIVERY_UNKNOWN, reports.first().status,
            "absence of a delivery report is NOT failure — carrier DLR support is unverified (V1)"
        )
        val entry = store.find("msg_silent")!!
        assertEquals(OutboxState.DELIVERY_UNKNOWN, entry.state)
        assertNull(entry.failureReason, "DELIVERY_UNKNOWN carries no failure reason; it is a normal outcome")
    }

    @Test
    fun `DELIVERY_UNKNOWN is terminal and is not confused with any failure state`() {
        queueAndSend("msg_unknown_terminal")
        clock.advanceSeconds(400)
        aggregator.settleUnreported(listOf("msg_unknown_terminal"))

        val state = store.find("msg_unknown_terminal")!!.state
        assertTrue(state.isTerminal)
        assertNotEquals(OutboxState.DELIVERY_FAILED, state)
        assertNotEquals(OutboxState.SEND_FAILED, state)
        assertFalse(MessageStatus.DELIVERY_UNKNOWN.name.contains("FAIL"))
    }

    @Test
    fun `a message still inside the delivery window is not settled early`() {
        queueAndSend("msg_waiting")
        clock.advanceSeconds(60)
        assertTrue(aggregator.settleUnreported(listOf("msg_waiting")).isEmpty())
        assertEquals(OutboxState.SENT, store.find("msg_waiting")?.state)
    }

    // --- retry classification ---

    @Test
    fun `a transient failure is retried with backoff`() {
        intake.accept(Fixtures.message(id = "msg_transient", nowMillis = clock.nowMillis()))
        coordinator.nextToSend()
        val report = coordinator.recordSendFailure("msg_transient", SendResultCodes.ERROR_NO_SERVICE)

        assertEquals(MessageStatus.RETRYING, report?.status)
        val entry = store.find("msg_transient")!!
        assertEquals(OutboxState.RETRY_SCHEDULED, entry.state)
        assertTrue((entry.nextAttemptAtMillis ?: 0) > clock.nowMillis(), "retry is scheduled in the future")
    }

    @Test
    fun `a permanent failure is terminal immediately and is never retried`() {
        intake.accept(Fixtures.message(id = "msg_permanent", nowMillis = clock.nowMillis()))
        coordinator.nextToSend()
        val report = coordinator.recordSendFailure("msg_permanent", SendResultCodes.INVALID_ARGUMENTS)

        assertEquals(MessageStatus.SEND_FAILED, report?.status)
        assertEquals(OutboxState.SEND_FAILED, store.find("msg_permanent")?.state)
        assertTrue(coordinator.nextToSend() !is SendDecision.Send)
    }

    @Test
    fun `an unrecognised platform code fails closed as permanent`() {
        assertEquals(FailureKind.PERMANENT, FailureClassifier.classify(9999))
    }

    @Test
    fun `the platform send-limit error is not retried`() {
        // Retrying into the Android outgoing-SMS guard makes it worse. Pacing
        // exists to stop this firing at all; if it fires, surface it.
        assertEquals(FailureKind.PERMANENT, FailureClassifier.classify(SendResultCodes.ERROR_LIMIT_EXCEEDED))
    }

    @Test
    fun `retries stop at the attempt cap`() {
        // A long TTL, so this exercises the attempt cap rather than expiry —
        // the two terminal paths must not be confused for one another.
        intake.accept(
            Fixtures.message(id = "msg_cap", nowMillis = clock.nowMillis(), ttlMillis = 30 * 24 * 3600_000L)
        )
        repeat(3) {
            val d = coordinator.nextToSend()
            if (d is SendDecision.Send) {
                coordinator.recordSendFailure("msg_cap", SendResultCodes.ERROR_NO_SERVICE, maxAttempts = 3)
                clock.advanceSeconds(7200)
            }
        }
        assertEquals(
            OutboxState.SEND_FAILED, store.find("msg_cap")?.state,
            "after the attempt cap the message is terminal, not endlessly retried"
        )
        assertEquals(3, store.find("msg_cap")?.attempt)
    }
}
