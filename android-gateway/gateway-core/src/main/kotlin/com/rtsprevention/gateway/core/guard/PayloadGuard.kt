package com.rtsprevention.gateway.core.guard

import com.rtsprevention.gateway.core.contract.OutboundMessage
import com.rtsprevention.gateway.core.util.Ids

/**
 * Enforces the cloud/device boundary at the wire.
 *
 * The Android gateway is **only an SMS transport**. It must never receive or
 * store an order id, a customer id, a customer name, an address, an order
 * value, a risk score, or any other order/customer record.
 *
 * That boundary is already implied by the shape of [OutboundMessage] — it has
 * no field to put such data in. This guard is the second line: it inspects the
 * **raw decoded payload** before mapping, so that a cloud change, a
 * misconfiguration, or a malicious response cannot smuggle business data onto
 * the device unnoticed.
 *
 * A payload carrying forbidden fields is **rejected outright**, not stripped.
 * Silently discarding them would hide a contract breach that someone needs to
 * fix.
 */
object PayloadGuard {

    /**
     * Field names that must never appear in a payload sent to the device.
     *
     * Matching is case-insensitive and ignores `_`, `-` and `.` separators, so
     * `order_id`, `orderId` and `Order.Id` are all caught.
     */
    val FORBIDDEN_FIELDS: Set<String> = setOf(
        // order identity and content
        "orderid", "ordernumber", "orderreference", "orderref", "orderitems",
        "ordervalue", "ordertotal", "ordersummary", "itemsummary", "lineitems",
        "sku", "quantity", "codamount", "totalamount", "currency", "paymentmethod",
        // customer identity
        "customerid", "customername", "customer", "recipientname", "fullname",
        "firstname", "lastname", "contactname", "pancakecustomerid", "pancakeorderid",
        // location
        "address", "addressline1", "addressline2", "barangay", "city",
        "municipality", "province", "postcode", "zipcode", "deliveryaddress",
        // platform-domain data that belongs only in the cloud
        "lifecyclestate", "rtsrisklevel", "rtsriskscore", "riskscore", "riskreasons",
        "intent", "intents", "classification", "confidence",
        "interventionid", "conversationid", "shipmentid", "waybillno", "trackingnumber",
        "templateid", "templatecategory", "templateversion", "messageclass",
        "expectedreplycontext", "consentstatus", "suppressionstatus"
    )

    private fun canonical(key: String): String =
        key.lowercase().filter { it.isLetterOrDigit() }

    /**
     * Scans a decoded payload (including nested maps and lists) for forbidden
     * field names.
     *
     * @return the forbidden keys found, in encounter order. Empty means clean.
     */
    fun findForbiddenFields(payload: Any?, path: String = ""): List<String> {
        val found = mutableListOf<String>()
        when (payload) {
            is Map<*, *> -> payload.forEach { (k, v) ->
                val key = k?.toString().orEmpty()
                val here = if (path.isEmpty()) key else "$path.$key"
                if (canonical(key) in FORBIDDEN_FIELDS) found += here
                found += findForbiddenFields(v, here)
            }
            is Iterable<*> -> payload.forEachIndexed { i, v ->
                found += findForbiddenFields(v, "$path[$i]")
            }
            else -> Unit
        }
        return found
    }

    /** True when the payload carries no order or customer data. */
    fun isClean(payload: Any?): Boolean = findForbiddenFields(payload).isEmpty()

    /**
     * Structural validation of a leased message.
     *
     * Rejects anything the device cannot safely act on. Note the message id
     * check: the device must never accept an id it could have generated itself,
     * because the id is the deduplication key and must come from the cloud.
     */
    fun isAcceptableOutbound(message: OutboundMessage): Boolean {
        if (!Ids.isCloudMessageId(message.messageId)) return false
        if (message.correlationId.isBlank()) return false
        if (message.to.isBlank() || message.to.length > 32) return false
        // E.164-ish: optional +, then digits only. The cloud is authoritative
        // for normalization; this only rejects the obviously unusable.
        val digits = message.to.removePrefix("+")
        if (digits.isEmpty() || !digits.all { it.isDigit() }) return false
        if (message.body.isEmpty()) return false
        if (message.body.length > MAX_BODY_CHARS) return false
        if (message.segmentsExpected !in 1..MAX_SEGMENTS) return false
        if (message.expiresAtMillis <= 0) return false
        return true
    }

    /** Generous but bounded: ~10 concatenated GSM-7 segments. */
    const val MAX_BODY_CHARS = 1600
    const val MAX_SEGMENTS = 10
}
