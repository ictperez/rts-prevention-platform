package com.rtsprevention.gateway.sms

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony
import com.rtsprevention.gateway.GatewayApplication
import com.rtsprevention.gateway.core.inbound.RawInboundSms

/**
 * Captures inbound SMS.
 *
 * ### What this deliberately does not do
 *
 * **No classification of any kind.** No keyword matching, no intent detection,
 * no filtering by content, no decision about whether a message is interesting.
 * The gateway captures the customer's words faithfully and hands them over;
 * what "wala ako bukas" means is decided in the cloud, where the conversation
 * context and intent catalogue live.
 *
 * ### Persist before upload - once enrolled
 *
 * The message is written to the local spool **before** any network call is
 * attempted (AG-2.3). Inbound is the platform's highest-value RTS signal, and
 * losing one to a transient network failure is not acceptable.
 */
class SmsReceivedReceiver : BroadcastReceiver() {

    override fun onReceive(context: Context, intent: Intent) {
        // Every field of an incoming broadcast is untrusted input.
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return

        val messages = runCatching { Telephony.Sms.Intents.getMessagesFromIntent(intent) }
            .getOrNull() ?: return
        if (messages.isEmpty()) return

        val app = context.applicationContext as? GatewayApplication ?: return

        // Fragments of one concatenated message arrive in a single broadcast
        // and share an originating address.
        val sender = messages.first().displayOriginatingAddress ?: return
        val parts = messages.mapNotNull { it.displayMessageBody }
        if (parts.isEmpty()) return

        val raw = RawInboundSms(
            from = sender,
            to = app.deviceRegistry.senderMsisdn(),
            bodyParts = parts,
            receivedAtDeviceMillis = messages.first().timestampMillis,
            // Multipart reassembly behaviour varies across devices
            // (UNVERIFIED, register V11). If fewer parts arrive than expected
            // the upload is flagged incomplete rather than guessed at.
            expectedParts = parts.size,
            simSubscription = null // single-SIM MVP; no READ_PHONE_STATE requested
        )

        val pending = goAsync()
        app.backgroundExecutor.execute {
            try {
                // Persists first, then schedules the upload. On an unenrolled
                // device nothing is persisted and there is nothing to upload.
                if (app.inboundCapture.capture(raw)) app.scheduleInboundUpload()
            } finally {
                pending.finish()
            }
        }
    }
}
