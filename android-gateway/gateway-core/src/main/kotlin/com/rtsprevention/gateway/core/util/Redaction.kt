package com.rtsprevention.gateway.core.util

/**
 * Masking for anything that may reach a log.
 *
 * `CLAUDE.md` §19.6 and AG-14.3: never log full phone numbers, message bodies
 * or credentials. These helpers are the only sanctioned way to render such
 * values for diagnostics.
 */
object Redaction {

    /**
     * Masks a phone number to the platform convention: country prefix, dots,
     * last four digits — e.g. `+63••••••1234`.
     *
     * Short or malformed input is fully masked rather than partially revealed.
     */
    fun maskPhone(raw: String?): String {
        if (raw.isNullOrBlank()) return "•"
        val trimmed = raw.trim()
        val digits = trimmed.filter { it.isDigit() }
        if (digits.length < 6) return "•".repeat(trimmed.length.coerceAtMost(12))
        val plus = if (trimmed.startsWith("+")) "+" else ""
        val prefix = digits.take(2)
        val last4 = digits.takeLast(4)
        val hidden = (digits.length - 6).coerceAtLeast(1)
        return "$plus$prefix${"•".repeat(hidden)}$last4"
    }

    /**
     * Message bodies are never logged verbatim. Only a length and a coarse
     * shape indicator are safe.
     */
    fun describeBody(body: String?): String =
        if (body == null) "body(null)" else "body(len=${body.length})"

    /** Credentials and tokens are never rendered at all. */
    fun maskSecret(): String = "«redacted»"
}
