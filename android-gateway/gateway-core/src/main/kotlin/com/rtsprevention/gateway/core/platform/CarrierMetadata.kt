package com.rtsprevention.gateway.core.platform

/**
 * The carrier the gateway SIM is attached to, as diagnostic metadata.
 *
 * ### Why this exists
 *
 * Physical validation of the gateway runs in two stages: stage 1 on any
 * Philippine SIM (Globe or DITO are acceptable), stage 2 on the SMART SIM that
 * production will use. A result from one network says nothing about another,
 * so every observation has to be attributable to the carrier it came from.
 *
 * Leaving that attribution to a human filling in a form is the weak link — the
 * failure mode is a Globe observation later being read as a SMART one, which
 * quietly corrupts the evidence base the whole verification register rests on.
 * Reporting the carrier alongside the health data makes attribution a fact the
 * cloud records rather than a thing someone remembers.
 *
 * ### What this is not
 *
 * **Diagnostic metadata only.** These values must never influence routing,
 * channel selection, pacing, retry behaviour, or anything else the device or
 * the cloud decides. The platform does not move traffic between networks in
 * response to carrier state — that is the structural guarantee behind
 * `CLAUDE.md` §12.4, and it holds precisely because no send-path component
 * takes carrier as an input. Adding a field here does not change that; the
 * field is written to the health record and read by humans.
 *
 * ### What is never carried here
 *
 * The **MSISDN**. A carrier label is a network identity, not a subscriber
 * identity. [of] rejects any name containing a long digit run for that reason:
 * an operator name that looks like a phone number is malformed input, not a
 * carrier, and the safe response is to report nothing.
 *
 * Reading these values needs **no** additional permission. `simOperatorName`
 * and `simOperator` are readable without `READ_PHONE_STATE`, and this MVP does
 * not request that permission — obtaining richer carrier data is not a good
 * enough reason to widen the device's access.
 */
data class CarrierMetadata(
    /** Operator name as the SIM reports it, e.g. `Globe Telecom`. Null when unknown. */
    val operatorName: String?,
    /** MCC+MNC, 5 or 6 digits, e.g. `51502`. Null when unknown or malformed. */
    val operatorNumeric: String?
) {
    /** True when neither value could be established. Normal, never an error. */
    val isUnknown: Boolean get() = operatorName == null && operatorNumeric == null

    /** For an operator's eye — never parsed, never used for a decision. */
    fun describe(): String = when {
        operatorName != null && operatorNumeric != null -> "$operatorName ($operatorNumeric)"
        operatorName != null -> operatorName
        operatorNumeric != null -> "unnamed ($operatorNumeric)"
        else -> UNKNOWN_LABEL
    }

    companion object {
        /** Nothing could be read. Both fields serialize as JSON null. */
        val UNKNOWN = CarrierMetadata(null, null)

        const val UNKNOWN_LABEL = "UNKNOWN"

        /** Real operator names are short. Anything longer is not a carrier name. */
        const val MAX_NAME_LENGTH = 40

        /** A digit run this long in a "carrier name" means the value is wrong. */
        private const val SUSPICIOUS_DIGIT_RUN = 7

        /**
         * Normalizes raw platform values into reportable metadata.
         *
         * Every path that cannot produce a trustworthy value produces **null**,
         * never a guess and never a partial repair:
         *
         *  - no SIM ready → [UNKNOWN], both fields null;
         *  - blank, whitespace-only or control-character-only name → null;
         *  - name longer than [MAX_NAME_LENGTH] → null (malformed, not truncated
         *    — a truncated string is a fabricated carrier name);
         *  - name containing a digit run of [SUSPICIOUS_DIGIT_RUN] or more →
         *    null (looks like a number, and possibly an MSISDN);
         *  - numeric that is not 5 or 6 ASCII digits → null.
         *
         * The two fields are independent: a readable name with a malformed
         * numeric reports the name and a null numeric. Partial knowledge is
         * still knowledge; invented knowledge is not.
         *
         * Pure — no I/O, no clock, no platform calls. All Android access happens
         * in the caller, which is what makes this testable without a device.
         */
        fun of(rawName: String?, rawNumeric: String?, simReady: Boolean): CarrierMetadata {
            if (!simReady) return UNKNOWN
            return CarrierMetadata(
                operatorName = sanitizeName(rawName),
                operatorNumeric = sanitizeNumeric(rawNumeric)
            )
        }

        private fun sanitizeName(raw: String?): String? {
            if (raw == null) return null
            // Strip control characters, collapse internal whitespace, trim.
            val cleaned = raw
                .filter { !it.isISOControl() }
                .replace(Regex("\\s+"), " ")
                .trim()
            if (cleaned.isEmpty()) return null
            if (cleaned.length > MAX_NAME_LENGTH) return null
            if (hasLongDigitRun(cleaned)) return null
            return cleaned
        }

        private fun hasLongDigitRun(value: String): Boolean {
            var run = 0
            for (c in value) {
                run = if (c.isDigit()) run + 1 else 0
                if (run >= SUSPICIOUS_DIGIT_RUN) return true
            }
            return false
        }

        private fun sanitizeNumeric(raw: String?): String? {
            val cleaned = raw?.trim().orEmpty()
            if (cleaned.length !in 5..6) return null
            if (!cleaned.all { it in '0'..'9' }) return null
            return cleaned
        }
    }
}
