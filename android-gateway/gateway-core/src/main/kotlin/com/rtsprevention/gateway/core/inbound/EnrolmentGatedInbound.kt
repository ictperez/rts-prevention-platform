package com.rtsprevention.gateway.core.inbound

import com.rtsprevention.gateway.core.contract.InboundUpload

/**
 * Inbound capture that only runs on an enrolled device.
 *
 * ### Why an unenrolled device keeps nothing
 *
 * Before enrolment the gateway is just an app on a phone: it has no cloud to
 * upload to, no business it serves, and no way to know whether the texts it
 * sees belong to the business at all. The SIM may still be someone's personal
 * line. Spooling those texts would mean holding other people's messages, in
 * full, indefinitely, for a purpose that does not yet exist - the opposite of
 * data minimisation (CLAUDE.md §13.3.4). So an unenrolled device stores
 * nothing, and anything stored by an earlier version that did is purged.
 *
 * ### Why an enrolled device keeps everything
 *
 * Once enrolled, the device's job is to get every customer reply to the cloud.
 * The connection will drop - mobile data, Doze, a dead router - and a reply
 * received while offline is exactly as valuable as one received online. So
 * the enrolled path is unchanged: persist first, upload when the cloud is
 * reachable, delete only on acknowledgement. Nothing here time-limits or
 * discards an enrolled device's spool.
 */
class EnrolmentGatedInbound(
    private val normalizer: InboundNormalizer,
    private val spool: InboundSpool,
    private val isEnrolled: () -> Boolean
) {
    /** The stored upload, or null when the device is not enrolled and nothing was kept. */
    fun capture(raw: RawInboundSms): InboundUpload? {
        if (!isEnrolled()) return null
        val upload = normalizer.normalize(raw)
        spool.enqueue(upload)
        return upload
    }

    /**
     * Run at startup. On an unenrolled device, removes anything an earlier
     * version spooled before enrolment and returns the count. On an enrolled
     * device does nothing and returns 0 - offline replies waiting for upload
     * are never touched.
     */
    fun purgeIfUnenrolled(): Int = if (isEnrolled()) 0 else spool.purgeAll()
}
