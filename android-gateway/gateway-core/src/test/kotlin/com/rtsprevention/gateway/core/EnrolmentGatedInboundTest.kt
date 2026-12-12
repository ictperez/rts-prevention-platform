package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.inbound.EnrolmentGatedInbound
import com.rtsprevention.gateway.core.inbound.InboundNormalizer
import com.rtsprevention.gateway.core.inbound.RawInboundSms
import com.rtsprevention.gateway.core.support.FakeInboundSpool
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

@DisplayName("Inbound capture is gated on enrolment, and offline capture after enrolment is kept")
class EnrolmentGatedInboundTest {

    private var seq = 0
    private val normalizer = InboundNormalizer { ++seq }
    private fun raw(body: String) = RawInboundSms("+63900000009", null, listOf(body), 1L, 1, null)

    @Test
    fun `an unenrolled device stores nothing`() {
        val spool = FakeInboundSpool()
        val capture = EnrolmentGatedInbound(normalizer, spool) { false }

        assertNull(capture.capture(raw("personal message")))
        assertEquals(0, spool.pendingCount())
    }

    @Test
    fun `an enrolled device stores every message, connected or not`() {
        val spool = FakeInboundSpool()
        val capture = EnrolmentGatedInbound(normalizer, spool) { true }

        assertNotNull(capture.capture(raw("wala ako bukas")))
        assertNotNull(capture.capture(raw("ok po")))
        // Nothing is uploaded or acknowledged here - as if offline. Both wait.
        assertEquals(2, spool.pendingCount())
    }

    @Test
    fun `startup purge removes pre-enrolment texts from an unenrolled device`() {
        val spool = FakeInboundSpool()
        EnrolmentGatedInbound(normalizer, spool) { true }.capture(raw("left by an older version"))

        val removed = EnrolmentGatedInbound(normalizer, spool) { false }.purgeIfUnenrolled()

        assertEquals(1, removed)
        assertEquals(0, spool.pendingCount())
    }

    @Test
    fun `startup purge never touches an enrolled device's waiting replies`() {
        val spool = FakeInboundSpool()
        val capture = EnrolmentGatedInbound(normalizer, spool) { true }
        capture.capture(raw("received while offline"))

        assertEquals(0, capture.purgeIfUnenrolled())
        assertEquals(1, spool.pendingCount(), "an offline reply must survive until the cloud acknowledges it")
    }

    @Test
    fun `enrolment is read at capture time, not at construction`() {
        var enrolled = false
        val spool = FakeInboundSpool()
        val capture = EnrolmentGatedInbound(normalizer, spool) { enrolled }

        assertNull(capture.capture(raw("before")))
        enrolled = true
        assertNotNull(capture.capture(raw("after")))
        assertEquals(1, spool.pendingCount())
    }
}
