package com.rtsprevention.gateway

import android.app.Application
import androidx.room.Room
import com.rtsprevention.gateway.core.auth.AuthState
import com.rtsprevention.gateway.core.contract.DeviceStatus
import com.rtsprevention.gateway.core.contract.GatewayCommand
import com.rtsprevention.gateway.core.delivery.DeliveryAggregator
import com.rtsprevention.gateway.core.health.HealthAssessment
import com.rtsprevention.gateway.core.health.HealthEvaluator
import com.rtsprevention.gateway.core.inbound.EnrolmentGatedInbound
import com.rtsprevention.gateway.core.inbound.InboundNormalizer
import com.rtsprevention.gateway.core.outbound.MessageIntake
import com.rtsprevention.gateway.core.outbound.Pacer
import com.rtsprevention.gateway.core.outbound.SendCoordinator
import com.rtsprevention.gateway.core.outbound.SendGate
import com.rtsprevention.gateway.core.util.Clock
import com.rtsprevention.gateway.data.*
import com.rtsprevention.gateway.net.CloudClient
import com.rtsprevention.gateway.net.DeviceKeyStore
import com.rtsprevention.gateway.net.JsonCodec
import com.rtsprevention.gateway.platform.DeviceRegistry
import com.rtsprevention.gateway.platform.LogStore
import com.rtsprevention.gateway.platform.PlatformState
import com.rtsprevention.gateway.service.GatewayForegroundService
import com.rtsprevention.gateway.sms.SmsSender
import com.rtsprevention.gateway.work.GatewayWork
import java.io.File
import java.util.concurrent.Executors
import java.util.concurrent.ScheduledFuture
import java.util.concurrent.TimeUnit
import kotlin.random.Random

/**
 * Composition root.
 *
 * Constructor injection by hand rather than a DI framework: the object graph
 * is small, and keeping it explicit makes it obvious that the Android layer
 * only supplies adapters to a core that knows nothing about Android.
 */
class GatewayApplication : Application() {

    val backgroundExecutor = Executors.newSingleThreadExecutor()
    private val scheduler = Executors.newSingleThreadScheduledExecutor()
    private var pollTask: ScheduledFuture<*>? = null

    lateinit var deviceRegistry: DeviceRegistry; private set
    lateinit var logStore: LogStore; private set
    lateinit var sendPipeline: SendPipeline; private set
    lateinit var inboundCapture: InboundCapture; private set
    lateinit var syncCoordinator: SyncCoordinator; private set

    private lateinit var database: GatewayDatabase
    private lateinit var messageStore: RoomMessageStore
    private lateinit var inboundSpool: RoomInboundSpool
    private lateinit var platformState: PlatformState

    private val clock = Clock { System.currentTimeMillis() }

    override fun onCreate() {
        super.onCreate()

        logStore = LogStore(File(filesDir, "logs/gateway.log"))
        deviceRegistry = DeviceRegistry(this)
        platformState = PlatformState(this)

        database = Room.databaseBuilder(this, GatewayDatabase::class.java, "gateway.db")
            // No destructive migration: losing the ledger would make already-
            // sent messages sendable again on redelivery.
            .build()

        messageStore = RoomMessageStore(database.outboxDao())
        inboundSpool = RoomInboundSpool(database.inboundDao())

        val config = deviceRegistry.config()
        val intake = MessageIntake(messageStore, clock, config)

        // Device-side preconditions, re-evaluated on every send selection.
        // Permissions can be revoked and a SIM ejected at any moment; checking
        // once at startup would let the gateway keep feeding a radio that
        // cannot deliver.
        val sendGate = SendGate {
            val assessment = HealthEvaluator.evaluate(
                state = platformState.deviceState(
                    deviceRegistry.simMatches(platformState.simDiscriminator()),
                    deviceRegistry.simIdentityHash()
                ),
                permissions = platformState.permissions(),
                queueDepth = messageStore.sendableCount(),
                queueMax = config.localQueueMax,
                oldestQueuedAgeSeconds = 0,
                enrolled = deviceRegistry.isEnrolled()
            )
            assessment.blockingIssues.firstOrNull()?.let { "${it.code}: ${it.detail}" }
        }

        val coordinator = SendCoordinator(messageStore, Pacer(config), clock, config, sendGate)
        val aggregator = DeliveryAggregator(messageStore, clock)

        sendPipeline = SendPipeline(
            coordinator = coordinator,
            aggregator = aggregator,
            store = messageStore,
            sender = SmsSender(this),
            logs = logStore,
            config = config,
            onStatus = { GatewayWork.requestStatusReport(this) }
        )

        inboundCapture = InboundCapture(
            gated = EnrolmentGatedInbound(
                normalizer = InboundNormalizer { Random.nextInt() },
                spool = inboundSpool,
                isEnrolled = deviceRegistry::isEnrolled
            ),
            logs = logStore
        )
        // An earlier version spooled texts before enrolment. On a device that
        // is still unenrolled, those are deleted now; an enrolled device's
        // waiting replies are never touched.
        backgroundExecutor.execute { inboundCapture.purgeIfUnenrolled() }

        val baseUrl = BuildConfigBridge.cloudBaseUrl(this)
        syncCoordinator = SyncCoordinator(
            client = CloudClient(
                baseUrl = baseUrl,
                pinnedHost = BuildConfigBridge.pinnedHost(this),
                currentPin = BuildConfigBridge.currentPin(this),
                backupPin = BuildConfigBridge.backupPin(this),
                json = JsonCodec()
            ),
            auth = AuthState(clock),
            keyStore = DeviceKeyStore(),
            registry = deviceRegistry,
            intake = intake,
            store = messageStore,
            spool = inboundSpool,
            pipeline = sendPipeline,
            platform = platformState,
            logs = logStore,
            onCommands = ::applyCommands,
            onDeviceStatus = { status ->
                deviceRegistry.saveStatus(status)
                sendPipeline.setMaySend(status.maySend)
            }
        )

        if (deviceRegistry.isEnrolled()) {
            GatewayForegroundService.start(this)
            GatewayWork.scheduleAll(this, config.heartbeatIntervalSeconds.toLong())
            backgroundExecutor.execute {
                // Restore the pacing window before anything can be sent, or a
                // reboot would allow an immediate full-window burst.
                sendPipeline.rehydratePacing()
                sendPipeline.recoverInterrupted()
            }
        }
        // NOTE: sending stays disabled (SendCoordinator.maySend defaults to
        // false) until the cloud confirms ACTIVE status in THIS session. A
        // device that rebooted while suspended must not resume from its local
        // queue on an optimistic default.
    }

    /**
     * Applies control commands.
     *
     * The command set is a bounded, content-free enum — no command can carry a
     * recipient or a body, so no cloud response can cause a transmission.
     * Unrecognised commands are logged and ignored rather than guessed at.
     */
    private fun applyCommands(commands: List<GatewayCommand>) {
        commands.forEach { command ->
            when (command) {
                GatewayCommand.PAUSE_SENDING -> sendPipeline.setPaused(true)
                GatewayCommand.RESUME_SENDING -> sendPipeline.setPaused(false)
                GatewayCommand.CLEAR_EXPIRED -> backgroundExecutor.execute { sendPipeline.recoverInterrupted() }
                GatewayCommand.FLUSH_QUEUE -> GatewayWork.requestSend(this)
                GatewayCommand.RUN_SELF_TEST -> logStore.append("self-test requested by cloud")
                GatewayCommand.ROTATE_CREDENTIAL -> logStore.append("credential rotation requested by cloud")
                GatewayCommand.UNKNOWN_VALUE -> logStore.append("ignored unrecognised command from cloud")
            }
        }
    }

    // ---- poll loop (driven by the foreground service) ----

    fun startPollLoop() {
        if (pollTask != null) return
        val interval = deviceRegistry.config().pollIntervalSeconds.toLong().coerceAtLeast(5)
        pollTask = scheduler.scheduleWithFixedDelay({
            runCatching {
                syncCoordinator.pollOnce()
                sendPipeline.drainDue()
                syncCoordinator.reportStatuses()
                syncCoordinator.uploadInbound()
            }.onFailure { logStore.append("poll loop error: ${it.javaClass.simpleName}") }
        }, 0, interval, TimeUnit.SECONDS)
    }

    fun stopPollLoop() { pollTask?.cancel(false); pollTask = null }

    fun scheduleInboundUpload() = GatewayWork.requestInboundUpload(this)

    fun flushForShutdown() = backgroundExecutor.execute { runCatching { syncCoordinator.reportStatuses() } }

    fun config() = deviceRegistry.config()
    fun currentHealth(): HealthAssessment = syncCoordinator.localHealth()
    fun pendingOutboundCount(): Int = sendPipeline.pendingCount()
    fun lastInboundAtMillis(): Long? = inboundSpool.lastReceivedAtMillis()
    fun platform(): PlatformState = platformState
    fun deviceStatus(): DeviceStatus = deviceRegistry.deviceStatus()
}

/**
 * Cloud endpoint and pin configuration.
 *
 * Read from resources so a development build can point at a development cloud
 * without a code change, and so pin rotation is a config-and-release step
 * rather than a code edit.
 */
object BuildConfigBridge {
    fun cloudBaseUrl(app: Application): String = app.getString(R.string.cloud_base_url)
    fun pinnedHost(app: Application): String = app.getString(R.string.cloud_pinned_host)
    fun currentPin(app: Application): String? = app.getString(R.string.cloud_pin_current).takeIf { it.isNotBlank() }
    fun backupPin(app: Application): String? = app.getString(R.string.cloud_pin_backup).takeIf { it.isNotBlank() }
}
