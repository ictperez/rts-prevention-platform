package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.inbound.InboundNormalizer
import com.rtsprevention.gateway.core.inbound.RawInboundSms
import com.rtsprevention.gateway.core.support.FakeInboundSpool
import com.rtsprevention.gateway.core.support.SeededRandom
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

@DisplayName("Inbound SMS capture and normalization")
class InboundNormalizationTest {

    private val random = SeededRandom()
    private val normalizer = InboundNormalizer { random.next() }

    @Test
    fun `a captured SMS maps onto the cloud contract fields`() {
        val raw = RawInboundSms(
            from = "+63900000009",
            to = "+63900000001",
            bodyParts = listOf("wala ako bukas, pwede ba sabado?"),
            receivedAtDeviceMillis = 1_700_000_000_000L,
            expectedParts = 1,
            simSubscription = 0
        )

        val upload = normalizer.normalize(raw)

        assertTrue(upload.deviceMessageId.startsWith("dmsg_"))
        assertTrue(upload.correlationId.startsWith("cor_"))
        assertEquals("+63900000009", upload.from)
        assertEquals("+63900000001", upload.to)
        assertEquals("wala ako bukas, pwede ba sabado?", upload.body)
        assertEquals(1_700_000_000_000L, upload.receivedAtDeviceMillis)
        assertEquals(1, upload.partsCount)
        assertTrue(upload.partsComplete)
        assertEquals(0, upload.simSubscription)
    }

    @Test
    fun `the body is uploaded byte for byte with no device-side alteration`() {
        val exact = "  TAMA PO!!  \n mali ang address ko  "
        val upload = normalizer.normalize(
            RawInboundSms("+63900000009", null, listOf(exact), 1L, 1, null)
        )
        assertEquals(exact, upload.body, "the device must not trim, translate or reformat customer text")
    }

    @Test
    fun `multipart fragments are concatenated in arrival order`() {
        val upload = normalizer.normalize(
            RawInboundSms("+63900000009", null, listOf("part one ", "part two ", "part three"), 1L, 3, null)
        )
        assertEquals("part one part two part three", upload.body)
        assertEquals(3, upload.partsCount)
        assertTrue(upload.partsComplete)
    }

    @Test
    fun `an incomplete multipart message is flagged rather than guessed at`() {
        val upload = normalizer.normalize(
            RawInboundSms("+63900000009", null, listOf("only the first "), 1L, expectedParts = 3, simSubscription = null)
        )
        assertFalse(
            upload.partsComplete,
            "an incomplete message is flagged so the cloud routes it to human review instead of classifying a fragment"
        )
    }

    @Test
    fun `no classification happens on the device`() {
        // An obviously classifiable message. The upload carries the text and
        // nothing else — no intent, no confidence, no keyword match.
        val upload = normalizer.normalize(
            RawInboundSms("+63900000009", null, listOf("CANCEL"), 1L, 1, null)
        )
        val fields = upload.javaClass.declaredFields.map { it.name }.toSet()
        listOf("intent", "intents", "confidence", "classification", "matchedKeywords").forEach {
            assertFalse(it in fields, "InboundUpload must not carry '$it' — classification belongs in the cloud")
        }
        assertEquals("CANCEL", upload.body)
    }

    @Test
    fun `device message ids are unique per capture so cloud dedup works`() {
        val a = normalizer.normalize(RawInboundSms("+63900000009", null, listOf("x"), 1L, 1, null))
        val b = normalizer.normalize(RawInboundSms("+63900000009", null, listOf("x"), 1L, 1, null))
        assertNotEquals(a.deviceMessageId, b.deviceMessageId)
    }

    @Test
    fun `spooled inbound survives restart and is only removed once acknowledged`() {
        val spool = FakeInboundSpool()
        val upload = normalizer.normalize(RawInboundSms("+63900000009", null, listOf("hello"), 1L, 1, null))
        spool.enqueue(upload)

        val persisted = spool.snapshot()
        val revived = FakeInboundSpool().apply { restoreFrom(persisted) }
        assertEquals(1, revived.pendingCount(), "inbound must survive process death — it is the highest-value signal")

        revived.acknowledge(listOf(upload.deviceMessageId))
        assertEquals(0, revived.pendingCount())
    }
}
