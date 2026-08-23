package com.rtsprevention.gateway.core.outbound

import com.rtsprevention.gateway.core.contract.GatewayConfig

/**
 * Device-side send pacing.
 *
 * Two limits, both **safety** limits rather than throughput controls:
 *
 *  - a minimum interval between sends;
 *  - a rolling window cap on segments.
 *
 * Both are configured below the Android outgoing-SMS guard and below the
 * assumed carrier fair-use limit. **Segments are counted, not messages**,
 * because the platform guard counts each part of a multipart message
 * separately — a four-segment awareness SMS consumes four units, not one.
 *
 * `Priority.HIGH` orders work within the queue; it never bypasses pacing.
 *
 * The exact platform guard value and the carrier's real fair-use threshold are
 * both **UNVERIFIED** (register V3, V4). These settings are conservative
 * placeholders until measured on the real device and answered by the carrier.
 */
class Pacer(private val config: GatewayConfig) {

    private val sentSegments = ArrayDeque<Pair<Long, Int>>() // (timestamp, segments)
    private var lastSendAtMillis: Long? = null

    /** Records a completed send attempt so it counts against both limits. */
    fun recordSend(atMillis: Long, segments: Int) {
        lastSendAtMillis = atMillis
        sentSegments.addLast(atMillis to segments.coerceAtLeast(1))
        trim(atMillis)
    }

    /** Segments sent inside the rolling window ending at [nowMillis]. */
    fun segmentsInWindow(nowMillis: Long): Int {
        trim(nowMillis)
        return sentSegments.sumOf { it.second }
    }

    /**
     * Earliest time a message of [segments] parts may be sent, or [nowMillis]
     * if it may go immediately.
     */
    fun nextAllowedAt(nowMillis: Long, segments: Int): Long {
        trim(nowMillis)

        val minIntervalAt = lastSendAtMillis?.plus(config.sendMinIntervalSeconds * 1000L) ?: nowMillis

        val windowMillis = config.sendWindowSeconds * 1000L
        val used = sentSegments.sumOf { it.second }
        val needed = segments.coerceAtLeast(1)

        val windowAt = if (used + needed <= config.sendWindowMax) {
            nowMillis
        } else {
            // Wait until enough of the oldest entries age out of the window to
            // make room for this message's segments.
            var freed = 0
            var releaseAt = nowMillis
            for ((ts, seg) in sentSegments) {
                freed += seg
                releaseAt = ts + windowMillis
                if (used - freed + needed <= config.sendWindowMax) break
            }
            releaseAt
        }

        return maxOf(nowMillis, minIntervalAt, windowAt)
    }

    fun maySendNow(nowMillis: Long, segments: Int): Boolean =
        nextAllowedAt(nowMillis, segments) <= nowMillis

    private fun trim(nowMillis: Long) {
        val cutoff = nowMillis - config.sendWindowSeconds * 1000L
        while (sentSegments.isNotEmpty() && sentSegments.first().first < cutoff) {
            sentSegments.removeFirst()
        }
    }
}
