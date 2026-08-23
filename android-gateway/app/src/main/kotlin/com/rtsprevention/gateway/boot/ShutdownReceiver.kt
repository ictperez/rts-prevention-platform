package com.rtsprevention.gateway.boot

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import com.rtsprevention.gateway.GatewayApplication

/**
 * Clean shutdown.
 *
 * Gives the gateway a chance to flush state before the device powers off, so
 * a planned reboot does not leave rows stranded in SENDING. The window is
 * short and not guaranteed, so this is an optimisation — the authoritative
 * recovery path remains [com.rtsprevention.gateway.work.SendWorker]'s
 * interrupted-send handling.
 */
class ShutdownReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Intent.ACTION_SHUTDOWN) return
        val app = context.applicationContext as? GatewayApplication ?: return
        app.logStore.append("device shutdown requested; flushing state")
        app.flushForShutdown()
    }
}
