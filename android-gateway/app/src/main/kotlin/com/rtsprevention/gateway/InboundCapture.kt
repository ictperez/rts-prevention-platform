package com.rtsprevention.gateway

import com.rtsprevention.gateway.core.inbound.InboundNormalizer
import com.rtsprevention.gateway.core.inbound.InboundSpool
import com.rtsprevention.gateway.core.inbound.RawInboundSms
import com.rtsprevention.gateway.platform.LogStore

/**
 * Captures an inbound SMS to durable local storage.
 *
 * Persist first, upload later (AG-2.3). The upload is a separate, retried
 * worker, so a network failure delays a message rather than losing it.
 *
 * Nothing here inspects the content. Classification is a cloud concern.
 */
class InboundCapture(
    private val normalizer: InboundNormalizer,
    private val spool: InboundSpool,
    private val logs: LogStore
) {
    fun capture(raw: RawInboundSms) {
        val upload = normalizer.normalize(raw)
        spool.enqueue(upload)
        logs.appendInbound(raw.from, upload.body)
    }
}
