package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.outbound.Backoff
import com.rtsprevention.gateway.core.outbound.Pacer
import com.rtsprevention.gateway.core.support.Fixtures
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

@DisplayName("Send pacing as a safety limit")
class PacingTest {

    @Test
    fun `the minimum interval between sends is enforced`() {
        val config = Fixtures.config(sendMinIntervalSeconds = 10)
        val pacer = Pacer(config)
        val t0 = 1_000_000L

        assertTrue(pacer.maySendNow(t0, 1))
        pacer.recordSend(t0, 1)

        assertFalse(pacer.maySendNow(t0 + 5_000, 1))
        assertTrue(pacer.maySendNow(t0 + 10_000, 1))
    }

    @Test
    fun `segments are counted, not messages`() {
        // The Android outgoing-SMS guard counts each part of a multipart
        // message separately, so a four-segment awareness SMS consumes four
        // units of the window, not one.
        val config = Fixtures.config(sendMinIntervalSeconds = 0, sendWindowMax = 10, sendWindowSeconds = 1800)
        val pacer = Pacer(config)
        val t0 = 1_000_000L

        pacer.recordSend(t0, 4)
        pacer.recordSend(t0 + 1000, 4)
        assertEquals(8, pacer.segmentsInWindow(t0 + 2000))

        assertTrue(pacer.maySendNow(t0 + 2000, 2), "2 more segments fit within the cap of 10")
        assertFalse(pacer.maySendNow(t0 + 2000, 4), "4 more would exceed the cap")
    }

    @Test
    fun `the window rolls so capacity returns as old sends age out`() {
        val config = Fixtures.config(sendMinIntervalSeconds = 0, sendWindowMax = 4, sendWindowSeconds = 60)
        val pacer = Pacer(config)
        val t0 = 1_000_000L

        pacer.recordSend(t0, 4)
        assertFalse(pacer.maySendNow(t0 + 1000, 1))

        // Past the window, the earlier send no longer counts.
        assertTrue(pacer.maySendNow(t0 + 61_000, 4))
        assertEquals(0, pacer.segmentsInWindow(t0 + 61_000))
    }

    @Test
    fun `backoff grows exponentially and is capped`() {
        val d1 = Backoff.delayMillis(1, baseSeconds = 30)
        val d2 = Backoff.delayMillis(2, baseSeconds = 30)
        val d3 = Backoff.delayMillis(3, baseSeconds = 30)
        assertTrue(d2 > d1 && d3 > d2)
        assertTrue(Backoff.delayMillis(20, baseSeconds = 30, maxSeconds = 3600) <= 3600L * 1000 * 2)
    }

    @Test
    fun `backoff is deterministic for a given attempt and seed`() {
        assertEquals(Backoff.delayMillis(3, jitterSeed = 7), Backoff.delayMillis(3, jitterSeed = 7))
    }
}
