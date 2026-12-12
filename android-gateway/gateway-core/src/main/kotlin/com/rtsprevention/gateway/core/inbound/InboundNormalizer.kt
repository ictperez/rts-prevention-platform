package com.rtsprevention.gateway.core.inbound

import com.rtsprevention.gateway.core.contract.InboundUpload
import com.rtsprevention.gateway.core.util.Ids

/** A raw inbound SMS as captured from the platform, before normalization. */
data class RawInboundSms(
    val from: String,
    val to: String?,
    val bodyParts: List<String>,
    val receivedAtDeviceMillis: Long,
    val expectedParts: Int?,
    val simSubscription: Int?
)

/**
 * Normalizes a captured inbound SMS into the cloud contract (§8).
 *
 * ### What this deliberately does NOT do
 *
 * **No classification of any kind happens on the device.** No intent matching,
 * no keyword lookup, no language detection, no filtering by content. The
 * gateway's job is to capture the message faithfully and hand it over; the
 * meaning of "wala ako bukas" is decided in the cloud, where the conversation
 * context, order state and intent catalogue live.
 *
 * The body is uploaded **byte-for-byte as received**. Normalization here means
 * assembling multipart fragments and attaching transport identifiers — never
 * altering, trimming, translating or truncating the customer's words.
 */
class InboundNormalizer(private val random: () -> Int) {

    fun normalize(raw: RawInboundSms): InboundUpload {
        val expected = raw.expectedParts ?: raw.bodyParts.size
        val complete = raw.bodyParts.size >= expected && raw.bodyParts.none { it.isEmpty() }

        return InboundUpload(
            deviceMessageId = Ids.deviceMessageId(random),
            from = raw.from.trim(),
            to = raw.to?.trim(),
            // Concatenated in arrival order. No trimming: leading and trailing
            // whitespace can be meaningful, and the cloud owns normalization.
            body = raw.bodyParts.joinToString(separator = ""),
            receivedAtDeviceMillis = raw.receivedAtDeviceMillis,
            partsCount = raw.bodyParts.size,
            // Flagged rather than guessed at. The cloud routes an incomplete
            // message to human review instead of classifying a fragment.
            partsComplete = complete,
            simSubscription = raw.simSubscription,
            correlationId = Ids.correlationId(random)
        )
    }
}

/**
 * Local spool of inbound messages awaiting upload.
 *
 * Messages are persisted **before** any upload is attempted (AG-2.3) and
 * removed only once the cloud acknowledges them. Inbound is the platform's
 * highest-value signal; losing one to a transient network failure is not
 * acceptable.
 */
interface InboundSpool {
    fun enqueue(upload: InboundUpload)
    fun pending(limit: Int): List<InboundUpload>
    /** Called only after the cloud reports the id accepted or duplicate. */
    fun acknowledge(deviceMessageIds: Collection<String>)
    fun pendingCount(): Int
    fun lastReceivedAtMillis(): Long?
    /**
     * Deletes every spooled message and returns how many. Used **only** by
     * [EnrolmentGatedInbound.purgeIfUnenrolled]; an enrolled device never
     * discards an unacknowledged inbound message.
     */
    fun purgeAll(): Int
}
