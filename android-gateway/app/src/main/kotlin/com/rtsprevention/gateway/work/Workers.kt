package com.rtsprevention.gateway.work

import android.content.Context
import androidx.work.*
import com.rtsprevention.gateway.GatewayApplication
import java.util.concurrent.TimeUnit

/**
 * Background work.
 *
 * WorkManager is used for everything durable: it survives process death and
 * reboot, applies constraints, and provides OS-managed backoff. The single
 * foreground service exists only to keep the poll loop alive while work is
 * pending — it is not where the work happens.
 *
 * **Pull is the primary and guaranteed path.** FCM may later provide a wake
 * hint, but the gateway must operate correctly with FCM entirely unavailable,
 * because FCM delivery is not guaranteed.
 */

/** Leases work from the cloud, accepts it into the local store, acknowledges. */
class PollWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result {
        val app = applicationContext as GatewayApplication
        return when (app.syncCoordinator.pollOnce()) {
            SyncOutcome.OK -> Result.success()
            SyncOutcome.RETRY -> Result.retry()
            // A halted device keeps heartbeating but stops requesting work.
            SyncOutcome.STOP -> Result.success()
        }
    }
}

/** Sends what is due, respecting pacing and expiry. */
class SendWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result {
        val app = applicationContext as GatewayApplication
        // Resolve anything left in flight by a process death first. These are
        // reported as indeterminate and never re-sent.
        app.sendPipeline.recoverInterrupted()
        return if (app.sendPipeline.drainDue()) Result.success() else Result.retry()
    }
}

/** Uploads captured inbound messages; retries until the cloud acknowledges. */
class InboundUploadWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result {
        val app = applicationContext as GatewayApplication
        return if (app.syncCoordinator.uploadInbound()) Result.success() else Result.retry()
    }
}

/** Reports terminal message statuses the cloud has not acknowledged. */
class StatusReportWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result {
        val app = applicationContext as GatewayApplication
        return if (app.syncCoordinator.reportStatuses()) Result.success() else Result.retry()
    }
}

/** Periodic health report. Continues even while the device is unhealthy. */
class HeartbeatWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result {
        val app = applicationContext as GatewayApplication
        return if (app.syncCoordinator.heartbeat()) Result.success() else Result.retry()
    }
}

/**
 * Housekeeping: settles unreported deliveries to DELIVERY_UNKNOWN, prunes
 * terminal rows past the dedup retention window, and truncates local logs.
 *
 * Pruning is the one job that could reintroduce duplicate sends if it were
 * wrong, so it only ever removes terminal rows older than the retention
 * window.
 */
class MaintenanceWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result {
        val app = applicationContext as GatewayApplication
        app.sendPipeline.settleUnreportedDeliveries()
        app.sendPipeline.pruneExpiredLedgerRows()
        app.logStore.truncate()
        return Result.success()
    }
}

enum class SyncOutcome { OK, RETRY, STOP }

object GatewayWork {

    private const val POLL = "rts-gateway-poll"
    private const val SEND = "rts-gateway-send"
    private const val INBOUND = "rts-gateway-inbound"
    private const val STATUS = "rts-gateway-status"
    private const val HEARTBEAT = "rts-gateway-heartbeat"
    private const val MAINTENANCE = "rts-gateway-maintenance"

    private val networked = Constraints.Builder()
        .setRequiredNetworkType(NetworkType.CONNECTED)
        .build()

    /** Called on boot, on app start, and after enrolment completes. */
    fun scheduleAll(context: Context, heartbeatSeconds: Long) {
        val wm = WorkManager.getInstance(context)

        // WorkManager's minimum periodic interval is 15 minutes, so the tight
        // poll cadence is driven by the foreground service; this periodic job
        // is the floor that guarantees recovery even if the service is killed.
        wm.enqueueUniquePeriodicWork(
            POLL, ExistingPeriodicWorkPolicy.KEEP,
            PeriodicWorkRequestBuilder<PollWorker>(15, TimeUnit.MINUTES)
                .setConstraints(networked)
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS)
                .build()
        )

        wm.enqueueUniquePeriodicWork(
            HEARTBEAT, ExistingPeriodicWorkPolicy.UPDATE,
            PeriodicWorkRequestBuilder<HeartbeatWorker>(
                maxOf(15, heartbeatSeconds / 60), TimeUnit.MINUTES
            ).setConstraints(networked).build()
        )

        wm.enqueueUniquePeriodicWork(
            MAINTENANCE, ExistingPeriodicWorkPolicy.KEEP,
            PeriodicWorkRequestBuilder<MaintenanceWorker>(6, TimeUnit.HOURS).build()
        )
    }

    fun requestSend(context: Context) = enqueueOnce<SendWorker>(context, SEND, requiresNetwork = false)
    fun requestPoll(context: Context) = enqueueOnce<PollWorker>(context, POLL + "-now")
    fun requestInboundUpload(context: Context) = enqueueOnce<InboundUploadWorker>(context, INBOUND)
    fun requestStatusReport(context: Context) = enqueueOnce<StatusReportWorker>(context, STATUS)

    private inline fun <reified W : ListenableWorker> enqueueOnce(
        context: Context,
        name: String,
        requiresNetwork: Boolean = true
    ) {
        val builder = OneTimeWorkRequestBuilder<W>()
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS)
        if (requiresNetwork) builder.setConstraints(networked)
        WorkManager.getInstance(context)
            .enqueueUniqueWork(name, ExistingWorkPolicy.APPEND_OR_REPLACE, builder.build())
    }
}
