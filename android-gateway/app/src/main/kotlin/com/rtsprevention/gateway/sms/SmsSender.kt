package com.rtsprevention.gateway.sms

import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.telephony.SmsManager
import com.rtsprevention.gateway.core.outbound.OutboxEntry

/**
 * The only place in the app that talks to the radio.
 *
 * It sends exactly the body it was given, to exactly the number it was given
 * (AG-1.6). It never composes, edits, truncates or re-renders a message —
 * template rendering happened in the cloud, and a device that could alter a
 * message would undermine every control in the cloud send pipeline.
 *
 * Sent and delivered callbacks use the standard `PendingIntent` broadcast
 * pattern. **No assumption is made that a delivery report will ever arrive:**
 * whether the carrier returns them is UNVERIFIED (register V1 — and that item
 * is scoped to SMART, so a result on another network does not close it), and whether Android
 * surfaces them per part for multipart messages is UNVERIFIED (V2). Silence is
 * settled as DELIVERY_UNKNOWN by the core aggregator, never as a failure.
 */
class SmsSender(private val context: Context) {

    fun send(entry: OutboxEntry): Int {
        val manager = smsManager()
        val parts = manager.divideMessage(entry.body)

        val sentIntents = ArrayList<PendingIntent>(parts.size)
        val deliveryIntents = ArrayList<PendingIntent>(parts.size)

        parts.indices.forEach { index ->
            sentIntents += pendingIntent(ACTION_SENT, entry.messageId, index)
            if (entry.requestDeliveryReport) {
                deliveryIntents += pendingIntent(ACTION_DELIVERED, entry.messageId, index)
            }
        }

        return try {
            if (parts.size == 1) {
                manager.sendTextMessage(
                    entry.to, null, entry.body,
                    sentIntents.first(),
                    deliveryIntents.firstOrNull()
                )
            } else {
                manager.sendMultipartTextMessage(
                    entry.to, null, parts,
                    sentIntents,
                    if (entry.requestDeliveryReport) deliveryIntents else null
                )
            }
            parts.size
        } catch (t: Throwable) {
            // A throw here means the message was NOT handed to the radio.
            // Distinct from silence after a successful hand-off, which is the
            // indeterminate case the coordinator resolves separately.
            throw SmsDispatchException(entry.messageId, t)
        }
    }

    /** Segment count for pacing, computed the same way the platform will. */
    fun segmentCount(body: String): Int = smsManager().divideMessage(body).size

    private fun smsManager(): SmsManager =
        if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.S) {
            context.getSystemService(SmsManager::class.java)
        } else {
            @Suppress("DEPRECATION") SmsManager.getDefault()
        }

    private fun pendingIntent(action: String, messageId: String, partIndex: Int): PendingIntent {
        val intent = Intent(action).apply {
            setPackage(context.packageName) // explicit: not broadcast to other apps
            putExtra(EXTRA_MESSAGE_ID, messageId)
            putExtra(EXTRA_PART_INDEX, partIndex)
        }
        return PendingIntent.getBroadcast(
            context,
            (messageId + action + partIndex).hashCode(),
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
    }

    companion object {
        const val ACTION_SENT = "com.rtsprevention.gateway.ACTION_SMS_SENT"
        const val ACTION_DELIVERED = "com.rtsprevention.gateway.ACTION_SMS_DELIVERED"
        const val EXTRA_MESSAGE_ID = "message_id"
        const val EXTRA_PART_INDEX = "part_index"
    }
}

class SmsDispatchException(val messageId: String, cause: Throwable) : Exception(cause)
