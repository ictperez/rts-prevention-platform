package com.rtsprevention.gateway

import com.rtsprevention.gateway.core.auth.AuthAction
import com.rtsprevention.gateway.core.auth.AuthState
import com.rtsprevention.gateway.core.contract.*
import com.rtsprevention.gateway.core.health.HealthEvaluator
import com.rtsprevention.gateway.core.inbound.InboundSpool
import com.rtsprevention.gateway.core.outbound.MessageIntake
import com.rtsprevention.gateway.core.outbound.MessageStore
import com.rtsprevention.gateway.net.*
import com.rtsprevention.gateway.platform.DeviceRegistry
import com.rtsprevention.gateway.platform.LogStore
import com.rtsprevention.gateway.platform.PlatformState
import com.rtsprevention.gateway.work.SyncOutcome
import java.util.Base64

/**
 * All cloud interaction, following `SMS_GATEWAY_API_CONTRACT.md`.
 *
 * **Pull-primary.** The device initiates every connection; it never listens.
 * FCM may later provide a wake hint, but polling must always be sufficient on
 * its own, because FCM delivery is not guaranteed.
 */
class SyncCoordinator(
    private val client: CloudClient,
    private val auth: AuthState,
    private val keyStore: DeviceKeyStore,
    private val registry: DeviceRegistry,
    private val intake: MessageIntake,
    private val store: MessageStore,
    private val spool: InboundSpool,
    private val pipeline: SendPipeline,
    private val platform: PlatformState,
    private val logs: LogStore,
    private val onCommands: (List<GatewayCommand>) -> Unit,
    private val onDeviceStatus: (DeviceStatus) -> Unit
) {

    private var counters = Counters()
    private var lastError: String? = null
    var lastSuccessfulPullAtMillis: Long? = null; private set
    var lastHeartbeatAtMillis: Long? = null; private set

    // ---- enrolment (contract §5) ----

    fun enrol(enrolmentCode: String): Boolean {
        // Re-enrolment would overwrite this device's identity and rebind it to
        // a different record, orphaning the queue and the dedup ledger. An
        // enrolled device must be explicitly reset by an operator first.
        if (registry.isEnrolled()) {
            logs.append("enrolment refused: device is already enrolled as ${registry.deviceId()}")
            return false
        }
        val publicKey = if (keyStore.hasKey()) keyStore.publicKeyBase64()!! else keyStore.createKeyPair()
        val simRaw = platform.simDiscriminator()
        registry.recordSimIdentity(simRaw)

        val request = EnrolmentRequest(
            enrolmentCode = enrolmentCode,
            devicePublicKey = publicKey,
            deviceFingerprint = platform.fingerprint(),
            androidVersion = platform.androidVersion(),
            appVersion = BuildConfig.VERSION_NAME,
            simIdentityHash = registry.simIdentityHash().orEmpty(),
            reportedMsisdn = null // Android cannot read this reliably (V10)
        )

        return when (val result = client.enrol(request)) {
            is CallResult.Ok -> {
                val r = result.value
                registry.saveEnrolment(r.deviceId, r.businessId, r.senderMsisdn, r.deviceStatus)
                registry.saveConfig(r.config)
                logs.append("enrolled as ${r.deviceId}; status=${r.deviceStatus}; self-test required=${r.requiresSelfTest}")
                true
            }
            is CallResult.Failed -> { lastError = "enrolment refused: ${result.error.code}"; logs.append(lastError!!); false }
            is CallResult.Unreachable -> { lastError = "enrolment unreachable"; logs.append(lastError!!); false }
        }
    }

    // ---- authentication (contract §2) ----

    /** Runs the nonce → sign → token exchange when required. */
    private fun token(): String? {
        val deviceId = registry.deviceId() ?: return null
        return when (val action = auth.next()) {
            is AuthAction.UseToken -> action.token
            is AuthAction.Stop -> {
                // A halted device must stop SENDING, not merely stop polling.
                // Without this, queued messages would continue going out from
                // a device the cloud has suspended or revoked.
                pipeline.setMaySend(false)
                logs.append("device halted: ${action.reason} — sending disabled")
                null
            }
            AuthAction.AcquireToken -> acquire(deviceId)
        }
    }

    private fun acquire(deviceId: String): String? {
        val challenge = when (val r = client.authChallenge(deviceId)) {
            is CallResult.Ok -> r.value
            is CallResult.Failed -> {
                auth.onApiError(r.error.code)
                if (auth.isStopped()) pipeline.setMaySend(false)
                return null
            }
            is CallResult.Unreachable -> return null
        }
        val signature = runCatching {
            keyStore.signNonce(Base64.getUrlDecoder().decode(challenge.nonce))
        }.getOrElse {
            logs.append("signing failed — device key missing; re-enrolment required")
            return null
        }
        return when (val r = client.authToken(deviceId, challenge.nonce, signature)) {
            is CallResult.Ok -> {
                auth.onTokenIssued(r.value.accessToken, r.value.expiresInSeconds, r.value.deviceStatus)
                onDeviceStatus(r.value.deviceStatus)
                r.value.accessToken
            }
            is CallResult.Failed -> { auth.onApiError(r.error.code); null }
            is CallResult.Unreachable -> null
        }
    }

    // ---- pull (contract §6) ----

    fun pollOnce(): SyncOutcome {
        if (auth.isStopped()) return SyncOutcome.STOP
        val deviceId = registry.deviceId() ?: return SyncOutcome.STOP
        val token = token() ?: return if (auth.isStopped()) SyncOutcome.STOP else SyncOutcome.RETRY
        val config = registry.config()

        val lease = when (val r = client.leaseMessages(token, deviceId, config.maxLeaseBatch, waitSeconds = 20)) {
            is CallResult.Ok -> r.value
            is CallResult.Failed -> {
                val retry = auth.onApiError(r.error.code)
                lastError = "lease failed: ${r.error.code}"
                return if (auth.isStopped()) SyncOutcome.STOP else if (retry) SyncOutcome.RETRY else SyncOutcome.OK
            }
            is CallResult.Unreachable -> { lastError = "cloud unreachable"; return SyncOutcome.RETRY }
        }

        lastSuccessfulPullAtMillis = System.currentTimeMillis()
        if (lease.messages.isEmpty()) return SyncOutcome.OK

        // Accept into the local store. This is where duplicate prevention
        // happens — a redelivered id is refused here and never reaches the
        // radio a second time.
        val acks = intake.acceptAll(lease.messages)
        acks.filter { it.result == AckResult.DUPLICATE_IGNORED }
            .forEach { logs.appendDedupHit(it.messageId) }

        when (val r = client.acknowledge(token, deviceId, acks)) {
            is CallResult.Failed -> auth.onApiError(r.error.code)
            is CallResult.Unreachable ->
                // The ACK was lost. This is precisely the window the dedup
                // ledger exists for: the cloud will redeliver, and the device
                // will refuse without sending again.
                logs.append("ack upload failed; cloud will redeliver and dedup will refuse")
            is CallResult.Ok -> Unit
        }
        return SyncOutcome.OK
    }

    // ---- inbound upload (contract §8) ----

    fun uploadInbound(): Boolean {
        val deviceId = registry.deviceId() ?: return true
        val pending = spool.pending(limit = 25)
        if (pending.isEmpty()) return true
        val token = token() ?: return false

        return when (val r = client.uploadInbound(token, deviceId, pending)) {
            is CallResult.Ok -> {
                // Removed only once the cloud confirms. Duplicates count as
                // confirmed — the cloud deduplicates on device_message_id.
                spool.acknowledge(r.value.accepted + r.value.duplicates)
                counters = counters.copy(inboundReceived = counters.inboundReceived + r.value.accepted.size)
                true
            }
            is CallResult.Failed -> { auth.onApiError(r.error.code); false }
            is CallResult.Unreachable -> false
        }
    }

    // ---- status reports (contract §9) ----

    fun reportStatuses(): Boolean {
        val deviceId = registry.deviceId() ?: return true
        val pending = pipeline.pendingStatuses()
        if (pending.isEmpty()) return true
        val token = token() ?: return false

        return when (val r = client.reportStatus(token, deviceId, pending)) {
            is CallResult.Ok -> { pending.forEach { pipeline.markReported(it.messageId) }; true }
            is CallResult.Failed -> { auth.onApiError(r.error.code); false }
            is CallResult.Unreachable -> false
        }
    }

    // ---- heartbeat (contract §7) ----

    fun heartbeat(): Boolean {
        val deviceId = registry.deviceId() ?: return true
        val token = token() ?: return false

        val simRaw = platform.simDiscriminator()
        val simMatches = registry.simMatches(simRaw)
        // A changed SIM stops sending immediately and does not auto-recover.
        if (!simMatches) {
            pipeline.setMaySend(false)
            logs.append("SIM identity mismatch — sending halted pending operator review")
        }

        val perms = platform.permissions()
        val state = platform.deviceState(simMatches, registry.simIdentityHash())
        val oldest = store.oldestSendableAcceptedAt()

        val hb = Heartbeat(
            deviceId = deviceId,
            reportedAtMillis = System.currentTimeMillis(),
            appVersion = BuildConfig.VERSION_NAME,
            androidVersion = platform.androidVersion(),
            uptimeSeconds = android.os.SystemClock.elapsedRealtime() / 1000,
            state = state,
            permissions = perms,
            queue = QueueState(
                outboundDepth = store.sendableCount(),
                outboundOldestAgeSeconds = oldest?.let { (System.currentTimeMillis() - it) / 1000 } ?: 0,
                inboundPendingUpload = spool.pendingCount(),
                statusPendingUpload = pipeline.pendingStatuses().size
            ),
            counters = counters.copy(dedupHits = intake.dedupHits),
            lastError = lastError,
            offlineDurationSeconds = 0
        )

        return when (val r = client.heartbeat(token, hb)) {
            is CallResult.Ok -> {
                lastHeartbeatAtMillis = System.currentTimeMillis()
                counters = Counters() // reset the per-interval counters
                lastError = null
                auth.onDeviceStatus(r.value.deviceStatus)
                onDeviceStatus(r.value.deviceStatus)
                pipeline.setMaySend(r.value.deviceStatus.maySend && simMatches)
                onCommands(r.value.commands)
                true
            }
            is CallResult.Failed -> { auth.onApiError(r.error.code); false }
            is CallResult.Unreachable -> false
        }
    }

    fun localHealth() = HealthEvaluator.evaluate(
        state = platform.deviceState(
            registry.simMatches(platform.simDiscriminator()), registry.simIdentityHash()
        ),
        permissions = platform.permissions(),
        queueDepth = store.sendableCount(),
        queueMax = registry.config().localQueueMax,
        oldestQueuedAgeSeconds = store.oldestSendableAcceptedAt()
            ?.let { (System.currentTimeMillis() - it) / 1000 } ?: 0,
        enrolled = registry.isEnrolled()
    )
}
