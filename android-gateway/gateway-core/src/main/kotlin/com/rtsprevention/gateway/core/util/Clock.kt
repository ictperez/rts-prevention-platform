package com.rtsprevention.gateway.core.util

/**
 * Injected time source.
 *
 * Core logic never reads the system clock directly. Every expiry, backoff and
 * pacing decision takes time as an explicit input, so the same inputs always
 * produce the same output and every time-dependent rule is testable without
 * sleeping.
 */
fun interface Clock {
    /** Milliseconds since the Unix epoch. */
    fun nowMillis(): Long
}

/** Test clock. Time only moves when a test moves it. */
class MutableClock(private var now: Long = 0L) : Clock {
    override fun nowMillis(): Long = now
    fun advanceMillis(delta: Long) { now += delta }
    fun advanceSeconds(delta: Long) { now += delta * 1000L }
    fun setMillis(value: Long) { now = value }
}
