package com.rtsprevention.gateway.boot

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import com.rtsprevention.gateway.GatewayApplication
import com.rtsprevention.gateway.service.GatewayForegroundService
import com.rtsprevention.gateway.work.GatewayWork

/**
 * Restart recovery.
 *
 * Listens for the standard boot broadcast **and OEM variants** — several
 * manufacturers historically did not deliver `BOOT_COMPLETED` reliably in all
 * conditions, and a gateway that silently fails to restart after a reboot is
 * an outage nobody notices. `MY_PACKAGE_REPLACED` covers app updates.
 *
 * Queued work survives in Room, so recovery is a matter of restarting the
 * service; nothing is replayed and nothing is re-sent.
 */
class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        when (intent.action) {
            Intent.ACTION_BOOT_COMPLETED,
            "android.intent.action.QUICKBOOT_POWERON",
            "com.htc.intent.action.QUICKBOOT_POWERON",
            Intent.ACTION_MY_PACKAGE_REPLACED -> {
                val app = context.applicationContext as? GatewayApplication ?: return
                if (!app.deviceRegistry.isEnrolled()) return

                GatewayForegroundService.start(context)
                GatewayWork.scheduleAll(context, app.config().heartbeatIntervalSeconds.toLong())

                // Resolve anything the restart interrupted. Interrupted sends
                // become INDETERMINATE and are reported — never re-sent.
                app.backgroundExecutor.execute { app.sendPipeline.recoverInterrupted() }
            }
        }
    }
}
