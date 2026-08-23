package com.rtsprevention.gateway.service

import android.app.*
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.os.Build
import android.os.IBinder
import androidx.core.app.NotificationCompat
import com.rtsprevention.gateway.GatewayApplication
import com.rtsprevention.gateway.R
import com.rtsprevention.gateway.ui.DiagnosticActivity

/**
 * The single foreground service.
 *
 * One service, typed `dataSync` — Android 14+ requires a declared type, and a
 * pull-only design needs exactly one. (One reference project runs four: SSE,
 * ping, a local HTTP server and WorkManager's own.)
 *
 * Its job is only to keep a tight poll cadence alive and to make the gateway's
 * state visible in the notification shade. All durable work runs in
 * WorkManager, so nothing is lost if the OS stops this service.
 *
 * **NEEDS VERIFICATION (V7, H-17):** whether a `dataSync` foreground service
 * survives multi-day operation under Doze, App Standby and the target OEM's
 * battery management. This must be established by soak test, not assumed.
 */
class GatewayForegroundService : Service() {

    private val app: GatewayApplication get() = application as GatewayApplication

    override fun onCreate() {
        super.onCreate()
        createChannel()
        startForegroundCompat()
        app.startPollLoop()
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        startForegroundCompat()
        // START_STICKY: if the OS kills the service under memory pressure, it
        // is recreated. Durable state lives in Room, so nothing is lost.
        return START_STICKY
    }

    override fun onDestroy() {
        app.stopPollLoop()
        super.onDestroy()
    }

    override fun onBind(intent: Intent?): IBinder? = null

    /** Re-renders the notification so the shade reflects current health. */
    fun refreshNotification() = startForegroundCompat()

    private fun startForegroundCompat() {
        val assessment = app.currentHealth()
        val notification = buildNotification(
            safe = assessment.safeToOperate,
            detail = assessment.blockingIssues.firstOrNull()?.detail
                ?: "Queued: ${app.pendingOutboundCount()}"
        )
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
            startForeground(NOTIFICATION_ID, notification, ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC)
        } else {
            startForeground(NOTIFICATION_ID, notification)
        }
    }

    private fun buildNotification(safe: Boolean, detail: String): Notification {
        val open = PendingIntent.getActivity(
            this, 0,
            Intent(this, DiagnosticActivity::class.java),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
        return NotificationCompat.Builder(this, CHANNEL_ID)
            .setContentTitle(
                getString(if (safe) R.string.notification_running else R.string.notification_unsafe)
            )
            // Never any message content or customer number in the shade.
            .setContentText(detail)
            .setSmallIcon(android.R.drawable.stat_sys_upload)
            .setOngoing(true)
            .setSilent(safe)
            .setPriority(if (safe) NotificationCompat.PRIORITY_LOW else NotificationCompat.PRIORITY_HIGH)
            .setContentIntent(open)
            .build()
    }

    private fun createChannel() {
        val channel = NotificationChannel(
            CHANNEL_ID,
            getString(R.string.channel_name_gateway),
            NotificationManager.IMPORTANCE_LOW
        ).apply { description = getString(R.string.channel_desc_gateway) }
        getSystemService(NotificationManager::class.java).createNotificationChannel(channel)
    }

    companion object {
        private const val CHANNEL_ID = "gateway_status"
        private const val NOTIFICATION_ID = 1001

        fun start(context: Context) {
            val intent = Intent(context, GatewayForegroundService::class.java)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                context.startForegroundService(intent)
            } else {
                context.startService(intent)
            }
        }
    }
}
