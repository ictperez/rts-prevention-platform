package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.contract.AckResult
import com.rtsprevention.gateway.core.outbound.MessageIntake
import com.rtsprevention.gateway.core.outbound.OutboxState
import com.rtsprevention.gateway.core.outbound.Pacer
import com.rtsprevention.gateway.core.outbound.SendCoordinator
import com.rtsprevention.gateway.core.outbound.SendDecision
import com.rtsprevention.gateway.core.support.*
import com.rtsprevention.gateway.core.util.MutableClock
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertTrue
import org.junit.jupiter.api.DisplayName

/**
 * **The most important test in the gateway.**
 *
 * The failure window it protects:
 *
 * ```
 *   SMS handed to the Android/carrier radio
 *        ↓
 *   network drops before the cloud receives the acknowledgement
 *        ↓
 *   cloud legitimately redelivers the SAME message_id
 *        ↓
 *   device MUST NOT transmit a second SMS
 * ```
 *
 * Nothing upstream can close this window — the cloud cannot know whether the
 * radio accepted the message. Only the device-side ledger can, and a duplicate
 * SMS to a real customer cannot be recalled.
 */
@DisplayName("ACK-loss window: a redelivered message id must never transmit twice")
class AckLossDeduplicationTest {

    private val clock = MutableClock(1_000_000L)
    private val store = FakeMessageStore()
    private val config = Fixtures.config()
    private val radio = FakeSmsRadio()
    private val intake = MessageIntake(store, clock, config)
    private val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }

    /** Accept → select → transmit → record. Mirrors the real send worker. */
    private fun deliverAndSend(messageId: String): AckResult {
        val ack = intake.accept(Fixtures.message(id = messageId, nowMillis = clock.nowMillis()))
        if (ack.result == AckResult.ACCEPTED) {
            val decision = coordinator.nextToSend()
            if (decision is SendDecision.Send) {
                val code = radio.send(
                    decision.entry.messageId, decision.entry.to, decision.entry.body, clock.nowMillis()
                )
                if (code == SendResultOk) coordinator.recordSent(decision.entry.messageId, 1)
            }
        }
        return ack.result
    }

    private val SendResultOk = -1

    @Test
    fun `redelivered message id after a lost ACK does not transmit again`() {
        val id = "msg_ack_loss_001"

        // Round 1 — the SMS genuinely goes out.
        val first = deliverAndSend(id)
        assertEquals(AckResult.ACCEPTED, first)
        assertEquals(1, radio.countFor(id), "first delivery should transmit exactly once")

        // The acknowledgement never reaches the cloud. Time passes; the lease
        // expires cloud-side and the same instruction is redelivered.
        clock.advanceSeconds(600)

        val second = deliverAndSend(id)

        assertEquals(
            AckResult.DUPLICATE_IGNORED, second,
            "a redelivered id must be answered DUPLICATE_IGNORED, which tells the cloud to stop redelivering"
        )
        assertEquals(
            1, radio.countFor(id),
            "THE CRITICAL ASSERTION: the customer must receive exactly one SMS"
        )
    }

    @Test
    fun `many redeliveries of the same id still transmit exactly once`() {
        val id = "msg_ack_loss_002"
        assertEquals(AckResult.ACCEPTED, deliverAndSend(id))

        repeat(25) {
            clock.advanceSeconds(30)
            assertEquals(AckResult.DUPLICATE_IGNORED, deliverAndSend(id))
        }

        assertEquals(1, radio.countFor(id), "25 redeliveries must not produce 25 SMS")
        assertEquals(25, intake.dedupHits, "every refusal is counted for the heartbeat")
    }

    @Test
    fun `dedup survives process death after the send`() {
        val id = "msg_ack_loss_003"
        assertEquals(AckResult.ACCEPTED, deliverAndSend(id))
        assertEquals(1, radio.countFor(id))

        // Process dies. Only what was persisted survives.
        val persisted = store.snapshot()

        val revivedStore = FakeMessageStore().apply { restoreFrom(persisted) }
        val revivedIntake = MessageIntake(revivedStore, clock, config)
        val revivedCoordinator = SendCoordinator(revivedStore, Pacer(config), clock, config).apply { maySend = true }

        clock.advanceSeconds(120)
        val ack = revivedIntake.accept(Fixtures.message(id = id, nowMillis = clock.nowMillis()))
        assertEquals(AckResult.DUPLICATE_IGNORED, ack.result)

        val decision = revivedCoordinator.nextToSend()
        assertTrue(decision !is SendDecision.Send, "nothing should be sendable after restart")
        assertEquals(1, radio.countFor(id), "restart must not resurrect a sent message")
    }

    @Test
    fun `a row left SENDING by process death becomes INDETERMINATE and is never resent`() {
        val id = "msg_ack_loss_004"
        intake.accept(Fixtures.message(id = id, nowMillis = clock.nowMillis()))

        // Selected and marked SENDING; the process dies before the outcome is
        // known. The SMS may or may not have reached the network.
        val decision = coordinator.nextToSend()
        assertTrue(decision is SendDecision.Send)
        assertEquals(OutboxState.SENDING, store.find(id)?.state)

        val persisted = store.snapshot()
        val revivedStore = FakeMessageStore().apply { restoreFrom(persisted) }
        val revivedCoordinator = SendCoordinator(revivedStore, Pacer(config), clock, config).apply { maySend = true }

        clock.advanceSeconds(config.sendingStaleSeconds.toLong() + 10)
        val recovered = revivedCoordinator.recoverStaleSending()

        assertEquals(1, recovered.size)
        assertEquals(
            OutboxState.INDETERMINATE, revivedStore.find(id)?.state,
            "an in-flight send interrupted by process death is indeterminate, never retried blind"
        )

        val next = revivedCoordinator.nextToSend()
        assertTrue(next !is SendDecision.Send, "an indeterminate message must not be re-selected for sending")
    }

    @Test
    fun `duplicate arriving in the same lease batch transmits once`() {
        val id = "msg_ack_loss_005"
        val batch = listOf(
            Fixtures.message(id = id, nowMillis = clock.nowMillis()),
            Fixtures.message(id = id, nowMillis = clock.nowMillis())
        )

        val acks = intake.acceptAll(batch)

        assertEquals(AckResult.ACCEPTED, acks[0].result)
        assertEquals(AckResult.DUPLICATE_IGNORED, acks[1].result)

        var sends = 0
        while (true) {
            val d = coordinator.nextToSend()
            if (d !is SendDecision.Send) break
            radio.send(d.entry.messageId, d.entry.to, d.entry.body, clock.nowMillis())
            coordinator.recordSent(d.entry.messageId, 1)
            sends++
        }
        assertEquals(1, sends)
        assertEquals(1, radio.countFor(id))
    }
}
