package com.rtsprevention.gateway.core.contract

import com.rtsprevention.gateway.core.platform.CarrierMetadata

/**
 * Wire types for `docs/SMS_GATEWAY_API_CONTRACT.md`.
 *
 * These are plain data classes with no serialization annotations: the core
 * module stays free of any JSON library, and :app maps them at the edge.
 *
 * Note what is **absent** from [OutboundMessage]: there is no `order_id`, no
 * `customer_id`, no name, address or value. The device is given a destination
 * and a rendered body, nothing more (AG-4.4). The boundary is enforced by the
 * shape of this type, not by convention.
 */

/** Contract §6.1 — a message leased to this device. */
data class OutboundMessage(
    val messageId: String,
    val correlationId: String,
    val to: String,
    val body: String,
    val segmentsExpected: Int = 1,
    val priority: Priority = Priority.NORMAL,
    val createdAtMillis: Long,
    val expiresAtMillis: Long,
    val leaseExpiresAtMillis: Long,
    val requestDeliveryReport: Boolean = true,
    /** Optional SIM subscription hint. Unused in the single-SIM MVP. */
    val subscriptionHint: Int? = null
)

/** Contract §6.1 — the lease response envelope. */
data class LeaseResponse(
    val messages: List<OutboundMessage>,
    val queueDepthRemaining: Int = 0,
    val nextPollAfterSeconds: Int = 15
)

/** Contract §6.2 — one acknowledgement of receipt. */
data class MessageAck(
    val messageId: String,
    val result: AckResult,
    val acceptedAtMillis: Long
)

/** Contract §9 — one status report for a message. */
data class StatusReport(
    val messageId: String,
    val correlationId: String,
    val status: MessageStatus,
    val occurredAtMillis: Long,
    val segmentsSent: Int? = null,
    val segmentsDelivered: Int? = null,
    val platformResultCode: Int? = null,
    val reason: String? = null,
    val attempt: Int = 1
)

/** Contract §8 — one captured inbound SMS, normalized for upload. */
data class InboundUpload(
    val deviceMessageId: String,
    val from: String,
    val to: String?,
    val body: String,
    val receivedAtDeviceMillis: Long,
    val partsCount: Int,
    val partsComplete: Boolean,
    val simSubscription: Int?,
    val correlationId: String
)

/** Contract §7 — the device health report. */
data class Heartbeat(
    val deviceId: String,
    val reportedAtMillis: Long,
    val appVersion: String,
    val androidVersion: String,
    val uptimeSeconds: Long,
    val state: DeviceState,
    val permissions: PermissionState,
    val queue: QueueState,
    val counters: Counters,
    val lastError: String? = null,
    val offlineDurationSeconds: Long = 0
)

data class DeviceState(
    val simPresent: Boolean,
    val simIdentityHash: String?,
    val simIdentityMatches: Boolean,
    val networkType: NetworkType,
    val networkConnected: Boolean,
    val signalStrengthLevel: Int?,
    val batteryLevel: Int?,
    val batteryCharging: Boolean?,
    val storageAvailableMb: Long?,
    /** Null is normal — see V9. Not an error state. */
    val prepaidBalance: String? = null,
    val prepaidBalanceAvailable: Boolean = false,
    /**
     * Carrier the SIM is attached to — **diagnostic metadata only**.
     *
     * Present so a physical test result can be attributed to the network it
     * was observed on (contract §7.1). Never an input to routing, channel
     * selection, pacing or retry: see [CarrierMetadata].
     *
     * [CarrierMetadata.UNKNOWN] (both fields null) is a normal value, not an
     * error — no SIM, an unreadable operator, or a malformed one all report it.
     * Older gateways omit both JSON fields entirely; the cloud treats absent
     * exactly as null.
     */
    val carrier: CarrierMetadata = CarrierMetadata.UNKNOWN
)

data class PermissionState(
    val smsSend: Boolean,
    val smsReceive: Boolean,
    /** Android 15+ restricted-settings unlock. False blocks operation. */
    val restrictedSettingsUnlocked: Boolean,
    val batteryOptimisationExempt: Boolean,
    val notificationsAllowed: Boolean
) {
    /** Every permission the gateway cannot operate without. */
    val allGranted: Boolean get() = smsSend && smsReceive && restrictedSettingsUnlocked
}

data class QueueState(
    val outboundDepth: Int,
    val outboundOldestAgeSeconds: Long,
    val inboundPendingUpload: Int,
    val statusPendingUpload: Int
)

data class Counters(
    val sent: Int = 0,
    val sendFailed: Int = 0,
    val delivered: Int = 0,
    val inboundReceived: Int = 0,
    /** Number of redelivered instructions refused. A metric, never an alarm. */
    val dedupHits: Int = 0,
    val retries: Int = 0
)

/** Contract §7 — the cloud's reply to a heartbeat. */
data class HeartbeatResponse(
    val acknowledged: Boolean,
    val deviceStatus: DeviceStatus,
    val serverTimeMillis: Long,
    val configVersion: Int,
    val commands: List<GatewayCommand> = emptyList()
)

/** Contract §5.1 — enrolment request. */
data class EnrolmentRequest(
    val enrolmentCode: String,
    val devicePublicKey: String,
    val deviceFingerprint: String,
    val androidVersion: String,
    val appVersion: String,
    /** A hash, never the raw SIM identifier (security model §6). */
    val simIdentityHash: String,
    /** Advisory only — Android may not report it reliably (V10). */
    val reportedMsisdn: String?
)

/** Contract §5.1 — enrolment response, including device pacing configuration. */
data class EnrolmentResponse(
    val deviceId: String,
    val deviceStatus: DeviceStatus,
    val businessId: String,
    val senderMsisdn: String,
    val config: GatewayConfig,
    val requiresSelfTest: Boolean
)

/**
 * Device configuration issued by the cloud.
 *
 * The pacing values are **safety limits**, set below the Android
 * outgoing-SMS guard and the assumed carrier fair-use limit. They are not a
 * throughput control to be tuned upward.
 */
data class GatewayConfig(
    val heartbeatIntervalSeconds: Int = 60,
    val pollIntervalSeconds: Int = 15,
    val pollIdleIntervalSeconds: Int = 60,
    val maxLeaseBatch: Int = 5,
    val sendMinIntervalSeconds: Int = 8,
    val sendWindowMax: Int = 20,
    val sendWindowSeconds: Int = 1800,
    val dedupRetentionHours: Int = 168,
    val localQueueMax: Int = 500,
    /** How long a SENDING row may sit before it is declared indeterminate. */
    val sendingStaleSeconds: Int = 120
)

/** Contract §3 — error envelope. */
data class ApiError(
    val code: ApiErrorCode,
    val message: String,
    val retryable: Boolean,
    val retryAfterSeconds: Int? = null,
    val correlationId: String? = null
)
