package com.rtsprevention.gateway

import com.rtsprevention.gateway.core.inbound.EnrolmentGatedInbound
import com.rtsprevention.gateway.core.inbound.RawInboundSms
import com.rtsprevention.gateway.platform.LogStore

/**
 * Captures an inbound SMS to durable local storage - **on an enrolled device**.
 *
 * Persist first, upload later (AG-2.3). The upload is a separate, retried
 * worker, so a network failure delays a message rather than losing it. Once
 * enrolled, a reply received while the phone is offline is kept until the
 * cloud acknowledges it, however long that takes.
 *
 * Before enrolment nothing is kept: see [EnrolmentGatedInbound].
 *
 * Nothing here inspects the content. Classification is a cloud concern.
 */
class InboundCapture(
    private val gated: EnrolmentGatedInbound,
    private val logs: LogStore
) {
    /** True when the message was stored and an upload should be scheduled. */
    fun capture(raw: RawInboundSms): Boolean {
        val upload = gated.capture(raw)
        if (upload == null) {
            // Content-free on purpose: not even the masked sender.
            logs.append("inbound not stored: device not enrolled")
            return false
        }
        logs.appendInbound(raw.from, upload.body)
        return true
    }

    /** Startup housekeeping; see [EnrolmentGatedInbound.purgeIfUnenrolled]. */
    fun purgeIfUnenrolled() {
        val removed = gated.purgeIfUnenrolled()
        if (removed > 0) logs.append("purged $removed inbound message(s) stored before enrolment")
    }
}
