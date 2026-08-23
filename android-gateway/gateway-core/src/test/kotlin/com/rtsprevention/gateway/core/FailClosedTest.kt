package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.contract.MessageStatus
import com.rtsprevention.gateway.core.delivery.DeliveryAggregator
import com.rtsprevention.gateway.core.outbound.*
import com.rtsprevention.gateway.core.support.*
import com.rtsprevention.gateway.core.util.MutableClock
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

/**
 * Fail-closed behaviour on the send path.
 *
 * Each test here corresponds to a gap found in the validation audit. They exist
 * so that a future change which reintroduces a fail-open default is caught
 * immediately rather than discovered by a customer receiving a message the
 * gateway should never have sent.
 */
@DisplayName("Device-side safety: the send path must fail closed")
class FailClosedTest {

    private val clock = MutableClock(1_000_000L)
    private val store = FakeMessageStore()
    private val config = Fixtures.config()
    private val intake = MessageIntake(store, clock, config)

    private fun queueOne(id: String = "msg_safety") {
        intake.accept(Fixtures.message(id = id, nowMillis = clock.nowMillis()))
    }

    // --- F-1: sending is disabled until the cloud says otherwise ---

    @Test
    fun `a freshly constructed coordinator will not send`() {
        val coordinator = SendCoordinator(store, Pacer(config), clock, config)
        queueOne()

        val decision = coordinator.nextToSend()

        assertIs<SendDecision.Halted>(decision)
        assertTrue(
            decision.reason.contains("not permitted"),
            "maySend must default to false: a device that rebooted while suspended " +
                "must not resume sending on an optimistic default"
        )
    }

    @Test
    fun `sending begins only after the cloud confirms the device is active`() {
        val coordinator = SendCoordinator(store, Pacer(config), clock, config)
        queueOne()
        assertIs<SendDecision.Halted>(coordinator.nextToSend())

        coordinator.maySend = true
        assertIs<SendDecision.Send>(coordinator.nextToSend())
    }

    @Test
    fun `a device deactivated mid-session stops sending immediately`() {
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }
        queueOne("msg_a")
        intake.accept(Fixtures.message(id = "msg_b", nowMillis = clock.nowMillis()))

        assertIs<SendDecision.Send>(coordinator.nextToSend())
        coordinator.maySend = false
        assertIs<SendDecision.Halted>(coordinator.nextToSend())
    }

    // --- F-2: device-side preconditions are checked on every selection ---

    @Test
    fun `a blocking precondition halts sending even when the cloud permits it`() {
        var blocked: String? = "SMS_SEND_PERMISSION: SEND_SMS permission not granted"
        val coordinator = SendCoordinator(
            store, Pacer(config), clock, config, SendGate { blocked }
        ).apply { maySend = true }
        queueOne()

        val halted = coordinator.nextToSend()
        assertIs<SendDecision.Halted>(halted)
        assertTrue(halted.reason.contains("SMS_SEND_PERMISSION"))

        // Once the operator re-grants the permission, sending resumes without
        // any other intervention.
        blocked = null
        assertIs<SendDecision.Send>(coordinator.nextToSend())
    }

    @Test
    fun `the gate is re-evaluated on every selection, not cached`() {
        var calls = 0
        val coordinator = SendCoordinator(
            store, Pacer(config), clock, config,
            SendGate { calls++; if (calls > 2) "SIM_CHANGED: SIM identity differs" else null }
        ).apply { maySend = true }

        repeat(3) { intake.accept(Fixtures.message(id = "msg_gate_$it", nowMillis = clock.nowMillis())) }

        assertIs<SendDecision.Send>(coordinator.nextToSend())
        assertIs<SendDecision.Send>(coordinator.nextToSend())
        // Permission revoked / SIM ejected between sends.
        assertIs<SendDecision.Halted>(coordinator.nextToSend())
        assertEquals(3, calls, "the gate must be consulted for every send, not once at startup")
    }

    // --- F-4: SENT rows are settled from storage, so a restart cannot strand them ---

    @Test
    fun `SENT rows awaiting delivery are settled after a restart`() {
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }
        queueOne("msg_orphan")
        val d = coordinator.nextToSend() as SendDecision.Send
        coordinator.recordSent(d.entry.messageId, 1)
        assertEquals(OutboxState.SENT, store.find("msg_orphan")?.state)

        // Process dies. Every in-memory tracking structure is gone; only the
        // persisted rows survive.
        val revivedStore = FakeMessageStore().apply { restoreFrom(store.snapshot()) }
        val revivedAggregator = DeliveryAggregator(revivedStore, clock, deliveryWindowSeconds = 300)

        clock.advanceSeconds(400)
        val reports = revivedAggregator.settleUnreported()

        assertEquals(1, reports.size, "a SENT row from before the restart must still be settled")
        assertEquals(MessageStatus.DELIVERY_UNKNOWN, reports.first().status)
        assertEquals(OutboxState.DELIVERY_UNKNOWN, revivedStore.find("msg_orphan")?.state)
    }

    @Test
    fun `settlement leaves rows still inside the delivery window alone`() {
        val coordinator = SendCoordinator(store, Pacer(config), clock, config).apply { maySend = true }
        queueOne("msg_recent")
        val d = coordinator.nextToSend() as SendDecision.Send
        coordinator.recordSent(d.entry.messageId, 1)

        val aggregator = DeliveryAggregator(store, clock, deliveryWindowSeconds = 300)
        clock.advanceSeconds(60)
        assertTrue(aggregator.settleUnreported().isEmpty())
    }

    // --- F-5: pacing survives a restart ---

    @Test
    fun `the pacing window is rehydrated from persisted send history`() {
        val paced = Fixtures.config(sendMinIntervalSeconds = 0, sendWindowMax = 4, sendWindowSeconds = 1800)
        val pacedIntake = MessageIntake(store, clock, paced)
        val coordinator = SendCoordinator(store, Pacer(paced), clock, paced).apply { maySend = true }

        // Consume the whole window before the restart.
        repeat(4) {
            pacedIntake.accept(Fixtures.message(id = "msg_pace_$it", nowMillis = clock.nowMillis()))
            val d = coordinator.nextToSend()
            if (d is SendDecision.Send) coordinator.recordSent(d.entry.messageId, 1)
        }

        // Reboot. A fresh Pacer starts empty and would happily burst again.
        val revivedStore = FakeMessageStore().apply { restoreFrom(store.snapshot()) }
        val revivedCoordinator = SendCoordinator(revivedStore, Pacer(paced), clock, paced).apply { maySend = true }
        MessageIntake(revivedStore, clock, paced)
            .accept(Fixtures.message(id = "msg_pace_after", nowMillis = clock.nowMillis()))

        revivedCoordinator.rehydratePacer()

        assertIs<SendDecision.Wait>(
            revivedCoordinator.nextToSend(),
            "after a reboot the pacer must remember the window, or the device could " +
                "immediately burst a full window and trip the Android outgoing-SMS guard"
        )
    }

    @Test
    fun `rehydration ignores sends older than the window`() {
        val paced = Fixtures.config(sendMinIntervalSeconds = 0, sendWindowMax = 2, sendWindowSeconds = 60)
        val pacedIntake = MessageIntake(store, clock, paced)
        val coordinator = SendCoordinator(store, Pacer(paced), clock, paced).apply { maySend = true }

        repeat(2) {
            pacedIntake.accept(Fixtures.message(id = "msg_old_$it", nowMillis = clock.nowMillis()))
            val d = coordinator.nextToSend()
            if (d is SendDecision.Send) coordinator.recordSent(d.entry.messageId, 1)
        }

        clock.advanceSeconds(600) // long past the window
        val revived = SendCoordinator(store, Pacer(paced), clock, paced).apply { maySend = true }
        revived.rehydratePacer()
        MessageIntake(store, clock, paced)
            .accept(Fixtures.message(id = "msg_new", nowMillis = clock.nowMillis(), ttlMillis = 3_600_000))

        assertIs<SendDecision.Send>(revived.nextToSend(), "stale sends must not hold the window shut forever")
    }

    // --- combined: nothing sends while any guard is closed ---

    @Test
    fun `every guard independently prevents a send`() {
        queueOne("msg_guards")
        val guards = listOf<Pair<String, SendCoordinator>>(
            "cloud deactivated" to SendCoordinator(store, Pacer(config), clock, config)
                .apply { maySend = false },
            "paused by command" to SendCoordinator(store, Pacer(config), clock, config)
                .apply { maySend = true; paused = true },
            "device precondition" to SendCoordinator(
                store, Pacer(config), clock, config, SendGate { "NO_SIM: No SIM detected" }
            ).apply { maySend = true }
        )
        guards.forEach { (name, coordinator) ->
            assertIs<SendDecision.Halted>(coordinator.nextToSend(), "$name must halt sending")
        }
    }
}
