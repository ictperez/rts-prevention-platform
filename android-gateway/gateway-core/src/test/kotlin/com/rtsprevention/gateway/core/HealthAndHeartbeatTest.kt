package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.contract.*
import com.rtsprevention.gateway.core.health.HealthEvaluator
import com.rtsprevention.gateway.core.health.LocalHealth
import com.rtsprevention.gateway.core.support.Fixtures
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

@DisplayName("Permission monitoring, health evaluation and heartbeat")
class HealthAndHeartbeatTest {

    private fun evaluate(
        state: DeviceState = Fixtures.deviceState(),
        perms: PermissionState = Fixtures.permissions(),
        depth: Int = 0,
        max: Int = 500,
        oldestAge: Long = 0,
        failures: Int = 0,
        enrolled: Boolean = true
    ) = HealthEvaluator.evaluate(state, perms, depth, max, oldestAge, failures, enrolled = enrolled)

    // --- 15. Heartbeat ---

    @Test
    fun `a fully provisioned device is healthy and safe to operate`() {
        val assessment = evaluate()
        assertEquals(LocalHealth.HEALTHY, assessment.health)
        assertTrue(assessment.safeToOperate)
        assertTrue(assessment.issues.isEmpty())
    }

    @Test
    fun `the heartbeat carries device state, permissions, queue and counters`() {
        val hb = Heartbeat(
            deviceId = "dev_test",
            reportedAtMillis = 1_000_000L,
            appVersion = "0.1.0",
            androidVersion = "15",
            uptimeSeconds = 3600,
            state = Fixtures.deviceState(),
            permissions = Fixtures.permissions(),
            queue = QueueState(2, 45, 0, 0),
            counters = Counters(sent = 4, delivered = 3, dedupHits = 1)
        )
        assertEquals(1, hb.counters.dedupHits, "dedup hits are reported as a metric, not an alarm")
        assertNull(hb.state.prepaidBalance)
        assertFalse(hb.state.prepaidBalanceAvailable, "a null balance is expected until V9 is closed")
    }

    @Test
    fun `a null prepaid balance is not treated as an issue`() {
        val assessment = evaluate(state = Fixtures.deviceState())
        assertFalse(assessment.issues.any { it.code.contains("BALANCE") })
    }

    // --- 14. Permission failure detection ---

    @Test
    fun `a missing SMS send permission blocks operation`() {
        val assessment = evaluate(perms = Fixtures.permissions(send = false))
        assertEquals(LocalHealth.UNHEALTHY, assessment.health)
        assertFalse(assessment.safeToOperate)
        assertTrue(assessment.blockingIssues.any { it.code == "SMS_SEND_PERMISSION" })
    }

    @Test
    fun `a locked Android restricted-settings state blocks operation and explains the fix`() {
        val assessment = evaluate(perms = Fixtures.permissions(restrictedUnlocked = false))
        assertFalse(assessment.safeToOperate)
        val issue = assessment.blockingIssues.single { it.code == "RESTRICTED_SETTINGS_LOCKED" }
        assertTrue(
            issue.detail.contains("Allow restricted settings"),
            "the diagnostic must tell the operator exactly what to do"
        )
    }

    @Test
    fun `a changed SIM blocks sending`() {
        val assessment = evaluate(state = Fixtures.deviceState(simMatches = false))
        assertFalse(assessment.safeToOperate)
        assertTrue(assessment.blockingIssues.any { it.code == "SIM_CHANGED" })
    }

    @Test
    fun `a missing SIM blocks sending`() {
        assertFalse(evaluate(state = Fixtures.deviceState(simPresent = false)).safeToOperate)
    }

    // --- 12. Offline / reconnect ---

    @Test
    fun `loss of connectivity degrades but does not block — messages queue locally`() {
        val assessment = evaluate(state = Fixtures.deviceState(connected = false))
        assertEquals(LocalHealth.DEGRADED, assessment.health)
        assertTrue(assessment.safeToOperate, "offline is a warning; inbound capture and queueing continue")
        assertTrue(assessment.issues.any { it.code == "NO_NETWORK" })
    }

    @Test
    fun `battery optimisation and blocked notifications are warnings, not blockers`() {
        val assessment = evaluate(perms = Fixtures.permissions(batteryExempt = false, notifications = false))
        assertEquals(LocalHealth.DEGRADED, assessment.health)
        assertTrue(assessment.safeToOperate)
        assertEquals(2, assessment.issues.size)
    }

    @Test
    fun `queue backpressure and a stalled queue are surfaced`() {
        val assessment = evaluate(depth = 450, max = 500, oldestAge = 1200)
        assertTrue(assessment.issues.any { it.code == "QUEUE_BACKPRESSURE" })
        assertTrue(assessment.issues.any { it.code == "QUEUE_STALLED" })
    }

    @Test
    fun `repeated send failures are surfaced for operator attention`() {
        val assessment = evaluate(failures = 6)
        assertTrue(assessment.issues.any { it.code == "REPEATED_SEND_FAILURES" })
    }

    @Test
    fun `the evaluation is pure so the phone screen and the cloud cannot disagree`() {
        val a = evaluate(perms = Fixtures.permissions(send = false))
        val b = evaluate(perms = Fixtures.permissions(send = false))
        assertEquals(a, b)
    }

    @Test
    fun `an unenrolled device is never shown as operating`() {
        val assessment = evaluate(enrolled = false)
        assertFalse(assessment.safeToOperate, "a green banner on an unenrolled device misleads the operator")
        assertEquals(LocalHealth.UNHEALTHY, assessment.health)
        assertEquals("NOT_ENROLLED", assessment.blockingIssues.first().code)
    }
}
