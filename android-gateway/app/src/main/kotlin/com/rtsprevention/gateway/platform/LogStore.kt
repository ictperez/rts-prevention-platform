package com.rtsprevention.gateway.platform

import com.rtsprevention.gateway.core.util.Redaction
import java.io.File
import java.time.Instant

/**
 * Bounded, masked local diagnostic log.
 *
 * Rules (AG-14):
 *  - **phone numbers are masked** — `+63••••••1234`;
 *  - **message bodies are never written verbatim**, only a length;
 *  - credentials and tokens are never rendered at all;
 *  - the file is a ring buffer with a hard size cap, truncated by the
 *    maintenance worker.
 *
 * The cloud audit trail is authoritative. This exists so an operator standing
 * next to the phone can diagnose it, not as a second record of what happened.
 */
class LogStore(private val file: File, private val maxBytes: Long = 512 * 1024) {

    @Synchronized
    fun append(message: String) {
        runCatching {
            file.parentFile?.mkdirs()
            file.appendText("${Instant.now()} $message\n")
            if (file.length() > maxBytes) truncate()
        }
    }

    fun appendSend(messageId: String, to: String, body: String, outcome: String) =
        append("send $messageId to=${Redaction.maskPhone(to)} ${Redaction.describeBody(body)} → $outcome")

    fun appendInbound(from: String, body: String) =
        append("inbound from=${Redaction.maskPhone(from)} ${Redaction.describeBody(body)}")

    fun appendDedupHit(messageId: String) =
        append("dedup $messageId already accepted — re-acknowledged, NOT re-sent")

    /** Keeps the newest half. Called on overflow and by maintenance. */
    @Synchronized
    fun truncate() {
        runCatching {
            if (!file.exists() || file.length() <= maxBytes) return
            val lines = file.readLines()
            file.writeText(lines.takeLast(lines.size / 2).joinToString("\n", postfix = "\n"))
        }
    }

    fun tail(lines: Int = 200): List<String> =
        runCatching { file.readLines().takeLast(lines) }.getOrDefault(emptyList())
}
