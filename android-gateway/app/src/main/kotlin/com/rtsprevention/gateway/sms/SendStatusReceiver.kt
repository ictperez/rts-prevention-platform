package com.rtsprevention.gateway.sms

import android.app.Activity
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import com.rtsprevention.gateway.GatewayApplication
import com.rtsprevention.gateway.core.delivery.PartDeliveryResult

/**
 * Receives the platform's sent and delivered callbacks.
 *
 * Not exported: only this app's own `PendingIntent`s target it, so no external
 * component can forge a send result and make the cloud believe a message went
 * out.
 *
 * A `DELIVERED` result here is the **only** basis on which the platform ever
 * claims delivery. Absence of one is not failure — the core aggregator settles
 * silence as `DELIVERY_UNKNOWN`, because carrier delivery-report support is
 * unverified (V1) and treating silence as failure would mark the whole
 * customer base unreachable.
 */
class SendStatusReceiver : BroadcastReceiver() {

    override fun onReceive(context: Context, intent: Intent) {
        val app = context.applicationContext as? GatewayApplication ?: return
        val messageId = intent.getStringExtra(SmsSender.EXTRA_MESSAGE_ID) ?: return
        val partIndex = intent.getIntExtra(SmsSender.EXTRA_PART_INDEX, 0)
        val code = resultCode

        val pending = goAsync()
        app.backgroundExecutor.execute {
            try {
                when (intent.action) {
                    SmsSender.ACTION_SENT ->
                        if (code == Activity.RESULT_OK) {
                            app.sendPipeline.onPartSent(messageId, partIndex)
                        } else {
                            app.sendPipeline.onSendFailed(messageId, code)
                        }

                    SmsSender.ACTION_DELIVERED ->
                        app.sendPipeline.onDeliveryResult(
                            messageId,
                            PartDeliveryResult(
                                partIndex = partIndex,
                                delivered = code == Activity.RESULT_OK,
                                resultCode = code
                            )
                        )
                }
            } finally {
                pending.finish()
            }
        }
    }
}
