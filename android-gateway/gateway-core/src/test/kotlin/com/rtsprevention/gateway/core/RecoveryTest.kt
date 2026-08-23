package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.contract.AckResult
import com.rtsprevention.gateway.core.contract.MessageStatus
import com.rtsprevention.gateway.core.outbound.*
import com.rtsprevention.gateway.core.support.*
import com.rtsprevention.gateway.core.util.MutableClock
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

@DisplayName("Offline, restart and local database recovery")
class RecoveryTest {

    private val clock = MutableClock(1_000_000L)
    private val config = Fixtures.config()

    // --- 12. Offline / reconnect recovery ---

    @Test
    fun `work queued while offline drains on reconnect without duplicates`() {
        val store = FakeMessageStore()
        val intake = MessageIntake(store, clock, config)
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }
        val radio = FakeSmsRadio()

        // Offline: the device cannot report, but it can still hold work.
        coordinator.maySend = false
        (1..3).forEach { intake.accept(Fixtures.message(id = "msg_off_$it", nowMillis = clock.nowMillis())) }
        assertTrue(coordinator.nextToSend() is SendDecision.Halted)
        assertEquals(3, store.sendableCount(), "nothing is dropped while offline")

        // Reconnect.
        coordinator.maySend = true
        clock.advanceSeconds(30)
        var drained = 0
        while (true) {
            val d = coordinator.nextToSend()
            if (d !is SendDecision.Send) break
            radio.send(d.entry.messageId, d.entry.to, d.entry.body, clock.nowMillis())
            coordinator.recordSent(d.entry.messageId, 1)
            drained++
        }
        assertEquals(3, drained)
        assertEquals(3, radio.transmissions.size)
        assertEquals(3, radio.transmissions.map { it.messageId }.toSet().size, "no duplicates on drain")
    }

    @Test
    fun `terminal statuses accumulate for upload while the cloud is unreachable`() {
        val store = FakeMessageStore()
        val intake = MessageIntake(store, clock, config)
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }

        intake.accept(Fixtures.message(id = "msg_rep_1", nowMillis = clock.nowMillis()))
        val d = coordinator.nextToSend() as SendDecision.Send
        coordinator.recordSendFailure(d.entry.messageId, SendResultCodes.INVALID_ARGUMENTS)

        val pending = coordinator.pendingStatusReports()
        assertEquals(1, pending.size)
        assertEquals(MessageStatus.SEND_FAILED, pending.first().status)

        // Once the cloud accepts it, it stops being pending.
        coordinator.markStatusReported("msg_rep_1")
        assertTrue(coordinator.pendingStatusReports().isEmpty())
    }

    // --- 13. Device restart recovery ---

    @Test
    fun `queued work survives restart and remains sendable exactly once`() {
        val store = FakeMessageStore()
        MessageIntake(store, clock, config).acceptAll(
            (1..3).map { Fixtures.message(id = "msg_boot_$it", nowMillis = clock.nowMillis()) }
        )
        val persisted = store.snapshot()

        // Reboot: fresh objects, same persisted state.
        val revivedStore = FakeMessageStore().apply { restoreFrom(persisted) }
        val revivedCoordinator = SendCoordinator(revivedStore, Pacer(config), clock, config).apply { maySend = true }
        val radio = FakeSmsRadio()

        var sends = 0
        while (true) {
            val d = revivedCoordinator.nextToSend()
            if (d !is SendDecision.Send) break
            radio.send(d.entry.messageId, d.entry.to, d.entry.body, clock.nowMillis())
            revivedCoordinator.recordSent(d.entry.messageId, 1)
            sends++
        }
        assertEquals(3, sends)
        assertEquals(3, radio.transmissions.map { it.messageId }.toSet().size)
    }

    @Test
    fun `an already-sent message is not re-sent after restart`() {
        val store = FakeMessageStore()
        val intake = MessageIntake(store, clock, config)
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }
        val radio = FakeSmsRadio()

        intake.accept(Fixtures.message(id = "msg_sent_boot", nowMillis = clock.nowMillis()))
        val d = coordinator.nextToSend() as SendDecision.Send
        radio.send(d.entry.messageId, d.entry.to, d.entry.body, clock.nowMillis())
        coordinator.recordSent(d.entry.messageId, 1)

        val revivedStore = FakeMessageStore().apply { restoreFrom(store.snapshot()) }
        val revivedCoordinator = SendCoordinator(revivedStore, Pacer(config), clock, config).apply { maySend = true }

        assertTrue(revivedCoordinator.nextToSend() !is SendDecision.Send)
        assertEquals(1, radio.countFor("msg_sent_boot"))
    }

    @Test
    fun `a scheduled retry survives restart and is not attempted early`() {
        val store = FakeMessageStore()
        val intake = MessageIntake(store, clock, config)
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }

        intake.accept(Fixtures.message(id = "msg_retry_boot", nowMillis = clock.nowMillis()))
        coordinator.nextToSend()
        coordinator.recordSendFailure("msg_retry_boot", SendResultCodes.ERROR_NO_SERVICE)
        val nextAttemptAt = store.find("msg_retry_boot")!!.nextAttemptAtMillis!!

        val revivedStore = FakeMessageStore().apply { restoreFrom(store.snapshot()) }
        val revivedCoordinator = SendCoordinator(revivedStore, Pacer(config), clock, config).apply { maySend = true }

        assertTrue(revivedCoordinator.nextToSend() !is SendDecision.Send, "backoff is respected across restart")

        clock.setMillis(nextAttemptAt + 1)
        assertTrue(revivedCoordinator.nextToSend() is SendDecision.Send)
    }

    // --- 18. Local database recovery ---

    @Test
    fun `a lost local database is safe because the cloud redelivers unacknowledged work`() {
        val store = FakeMessageStore()
        MessageIntake(store, clock, config).accept(Fixtures.message(id = "msg_dbloss", nowMillis = clock.nowMillis()))

        // Catastrophic local data loss — the store comes back empty.
        val emptyStore = FakeMessageStore()
        val recoveredIntake = MessageIntake(emptyStore, clock, config)

        // The cloud has no acknowledgement, so it redelivers. With the ledger
        // gone the device accepts it again — the correct behaviour, since the
        // alternative is a message never sent at all.
        val ack = recoveredIntake.accept(Fixtures.message(id = "msg_dbloss", nowMillis = clock.nowMillis()))
        assertEquals(
            AckResult.ACCEPTED, ack.result,
            "after total local data loss the device re-accepts; at-least-once beats never"
        )
    }

    @Test
    fun `partial store corruption does not make terminal messages sendable again`() {
        val store = FakeMessageStore()
        val intake = MessageIntake(store, clock, config)
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }

        intake.accept(Fixtures.message(id = "msg_intact", nowMillis = clock.nowMillis()))
        val d = coordinator.nextToSend() as SendDecision.Send
        coordinator.recordSent(d.entry.messageId, 1)

        // Only rows that survived are restored; the terminal row is among them.
        val revivedStore = FakeMessageStore().apply { restoreFrom(store.snapshot()) }
        val revivedCoordinator = SendCoordinator(revivedStore, Pacer(config), clock, config).apply { maySend = true }
        val revivedIntake = MessageIntake(revivedStore, clock, config)

        assertTrue(revivedCoordinator.nextToSend() !is SendDecision.Send)
        assertEquals(AckResult.DUPLICATE_IGNORED, revivedIntake.accept(Fixtures.message(id = "msg_intact")).result)
    }

    @Test
    fun `dedup hits are counted across the session for heartbeat reporting`() {
        val store = FakeMessageStore()
        val intake = MessageIntake(store, clock, config)
        intake.accept(Fixtures.message(id = "msg_count", nowMillis = clock.nowMillis()))
        repeat(4) { intake.accept(Fixtures.message(id = "msg_count", nowMillis = clock.nowMillis())) }
        assertEquals(4, intake.dedupHits)
    }
}
