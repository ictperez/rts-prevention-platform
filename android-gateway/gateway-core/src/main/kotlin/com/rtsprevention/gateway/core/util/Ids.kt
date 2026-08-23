package com.rtsprevention.gateway.core.util

/**
 * Identifier helpers.
 *
 * The device generates identifiers only for things it originates: inbound
 * message ids and correlation ids. **Outbound `message_id` is always issued by
 * the cloud** and is carried unchanged (AG-4.1) — the device must never mint
 * one, because it is the deduplication key.
 */
object Ids {

    private const val ALPHABET = "0123456789abcdefghijklmnopqrstuvwxyz"

    /**
     * Device-generated id for an inbound SMS, stable for the life of that
     * message so that re-uploads deduplicate cloud-side.
     */
    fun deviceMessageId(random: () -> Int, length: Int = 20): String =
        "dmsg_" + buildString(length) {
            repeat(length) { append(ALPHABET[Math.floorMod(random(), ALPHABET.length)]) }
        }

    /** Device-generated correlation id for a device-originated interaction. */
    fun correlationId(random: () -> Int, length: Int = 20): String =
        "cor_" + buildString(length) {
            repeat(length) { append(ALPHABET[Math.floorMod(random(), ALPHABET.length)]) }
        }

    /** True when the value looks like a cloud-issued outbound message id. */
    fun isCloudMessageId(value: String?): Boolean =
        value != null && value.startsWith("msg_") && value.length in 5..128
}
