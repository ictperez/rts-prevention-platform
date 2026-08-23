package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.contract.AckResult
import com.rtsprevention.gateway.core.contract.OutboundMessage
import com.rtsprevention.gateway.core.guard.PayloadGuard
import com.rtsprevention.gateway.core.outbound.MessageIntake
import com.rtsprevention.gateway.core.outbound.OutboxEntry
import com.rtsprevention.gateway.core.support.*
import com.rtsprevention.gateway.core.util.MutableClock
import com.rtsprevention.gateway.core.util.Redaction
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

/**
 * The cloud/device boundary and the security invariants that protect it.
 *
 * These tests exist to fail loudly if someone later adds an order field, a
 * customer record, or a business rule to the transport gateway.
 */
@DisplayName("Cloud/device boundary and security invariants")
class BoundaryAndSecurityTest {

    private val clock = MutableClock(1_000_000L)
    private val store = FakeMessageStore()
    private val intake = MessageIntake(store, clock, Fixtures.config())

    // --- 19. No customer/order fields accepted by the device API ---

    @Test
    fun `a payload carrying order or customer fields is rejected, not stripped`() {
        val payload = mapOf(
            "message_id" to "msg_1",
            "to" to "+63900000001",
            "body" to "hello",
            "order_id" to "ord_123"
        )
        val found = PayloadGuard.findForbiddenFields(payload)
        assertEquals(listOf("order_id"), found)
        assertFalse(PayloadGuard.isClean(payload))
    }

    @Test
    fun `forbidden fields are detected however they are spelled`() {
        listOf("order_id", "orderId", "Order.Id", "ORDER_ID", "order-id").forEach { key ->
            assertFalse(PayloadGuard.isClean(mapOf(key to "x")), "'$key' must be rejected")
        }
    }

    @Test
    fun `forbidden fields are detected when nested inside objects and arrays`() {
        val payload = mapOf(
            "messages" to listOf(
                mapOf("message_id" to "msg_1", "meta" to mapOf("customer_name" to "Someone"))
            )
        )
        val found = PayloadGuard.findForbiddenFields(payload)
        assertEquals(1, found.size)
        assertTrue(found.single().endsWith("customer_name"))
    }

    @Test
    fun `every forbidden category is covered`() {
        val samples = listOf(
            "order_id", "customer_id", "customer_name", "address", "order_value",
            "cod_amount", "barangay", "province", "rts_risk_score", "lifecycle_state",
            "intent", "confidence", "template_id", "waybill_no", "conversation_id",
            "consent_status", "suppression_status"
        )
        samples.forEach { field ->
            assertFalse(PayloadGuard.isClean(mapOf(field to "x")), "'$field' must never reach the device")
        }
    }

    @Test
    fun `a clean transport payload passes the guard`() {
        val payload = mapOf(
            "message_id" to "msg_1",
            "correlation_id" to "cor_1",
            "to" to "+63900000001",
            "body" to "text",
            "segments_expected" to 1,
            "expires_at" to "2026-08-22T16:00:00+08:00"
        )
        assertTrue(PayloadGuard.isClean(payload))
    }

    @Test
    fun `the OutboundMessage type has nowhere to put order or customer data`() {
        val fields = OutboundMessage::class.java.declaredFields.map { it.name.lowercase() }.toSet()
        listOf("orderid", "customerid", "customername", "address", "ordervalue", "codamount")
            .forEach { assertFalse(it in fields, "OutboundMessage must not declare '$it'") }
    }

    @Test
    fun `the persisted row has nowhere to put order or customer data`() {
        val fields = OutboxEntry::class.java.declaredFields.map { it.name.lowercase() }.toSet()
        listOf("orderid", "customerid", "customername", "address", "ordervalue", "riskscore")
            .forEach { assertFalse(it in fields, "OutboxEntry must not declare '$it'") }
    }

    // --- 20. Security boundary tests ---

    @Test
    fun `a message id the device could have minted itself is rejected`() {
        // message_id is the dedup key and must be cloud-issued (AG-4.1).
        val forged = Fixtures.message(id = "dmsg_device_generated")
        assertFalse(PayloadGuard.isAcceptableOutbound(forged))
        assertEquals(AckResult.REJECTED_INVALID, intake.accept(forged).result)
    }

    @Test
    fun `structurally invalid instructions are refused and never stored`() {
        val bad = listOf(
            Fixtures.message(id = "not_a_valid_prefix"),
            Fixtures.message(id = "msg_ok_1", to = ""),
            Fixtures.message(id = "msg_ok_2", to = "not-a-number"),
            Fixtures.message(id = "msg_ok_3", body = ""),
            Fixtures.message(id = "msg_ok_4", body = "x".repeat(PayloadGuard.MAX_BODY_CHARS + 1)),
            Fixtures.message(id = "msg_ok_5", segments = 0),
            Fixtures.message(id = "msg_ok_6", segments = PayloadGuard.MAX_SEGMENTS + 1)
        )
        bad.forEach {
            assertEquals(AckResult.REJECTED_INVALID, intake.accept(it).result, "should reject ${it.messageId}")
            assertFalse(store.has(it.messageId))
        }
    }

    @Test
    fun `phone numbers are masked for logging`() {
        // Synthetic number in the reserved test range; never a real subscriber.
        val masked = Redaction.maskPhone("+639000004567")
        assertTrue(masked.startsWith("+63"))
        assertTrue(masked.endsWith("4567"))
        assertFalse(masked.contains("90000045"), "the middle digits must not survive masking")
    }

    @Test
    fun `short or malformed numbers are fully masked rather than partly revealed`() {
        assertFalse(Redaction.maskPhone("12345").any { it.isDigit() })
        assertEquals("•", Redaction.maskPhone(null))
        assertEquals("•", Redaction.maskPhone("   "))
    }

    @Test
    fun `message bodies are never rendered verbatim for logs`() {
        val described = Redaction.describeBody("mali ang address ko, 123 Real Street")
        assertFalse(described.contains("Real Street"))
        assertTrue(described.contains("len="))
    }

    @Test
    fun `secrets have no renderable form`() {
        assertEquals("«redacted»", Redaction.maskSecret())
    }
}
