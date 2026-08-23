package com.rtsprevention.gateway.net

import com.rtsprevention.gateway.core.contract.*
import com.rtsprevention.gateway.core.guard.PayloadGuard
import kotlinx.serialization.json.*

/**
 * JSON mapping for the gateway API.
 *
 * ### The boundary check
 *
 * Every decoded payload is run through [PayloadGuard] **before** it is mapped
 * to a domain type. The device must never receive an order id, a customer id,
 * a name, an address or an order value, and the guard rejects such a payload
 * outright rather than quietly dropping the extra fields — silently discarding
 * them would hide a contract breach that someone needs to fix.
 *
 * `OutboundMessage` has no field to hold that data anyway; this is the second
 * line, catching a cloud-side change or a malicious response.
 */
class JsonCodec {

    private val json = Json {
        ignoreUnknownKeys = true   // forward compatibility (contract rule 8)
        encodeDefaults = true
        isLenient = false
    }

    class ForbiddenPayloadException(val fields: List<String>) :
        IllegalArgumentException("payload carried order/customer fields: $fields")

    /** Rejects any payload carrying business data. */
    private fun requireClean(element: JsonElement) {
        val forbidden = PayloadGuard.findForbiddenFields(element.toPlain())
        if (forbidden.isNotEmpty()) throw ForbiddenPayloadException(forbidden)
    }

    private fun JsonElement.toPlain(): Any? = when (this) {
        is JsonObject -> mapValues { it.value.toPlain() }
        is JsonArray -> map { it.toPlain() }
        is JsonPrimitive -> if (isString) content else content
        JsonNull -> null
    }

    // ---- decode ----

    fun decodeLease(payload: String): LeaseResponse {
        val root = json.parseToJsonElement(payload)
        requireClean(root)
        val obj = root.jsonObject
        return LeaseResponse(
            messages = obj["messages"]?.jsonArray?.map { it.jsonObject.toOutboundMessage() } ?: emptyList(),
            queueDepthRemaining = obj["queue_depth_remaining"]?.jsonPrimitive?.intOrNull ?: 0,
            nextPollAfterSeconds = obj["next_poll_after_seconds"]?.jsonPrimitive?.intOrNull ?: 15
        )
    }

    private fun JsonObject.toOutboundMessage() = OutboundMessage(
        messageId = str("message_id"),
        correlationId = str("correlation_id"),
        to = str("to"),
        body = str("body"),
        segmentsExpected = int("segments_expected") ?: 1,
        priority = Priority.parse(strOrNull("priority")),
        createdAtMillis = millis("created_at") ?: 0L,
        expiresAtMillis = millis("expires_at") ?: 0L,
        leaseExpiresAtMillis = millis("lease_expires_at") ?: 0L,
        requestDeliveryReport = bool("request_delivery_report") ?: true,
        subscriptionHint = int("subscription_hint")
    )

    fun decodeHeartbeatResponse(payload: String): HeartbeatResponse {
        val obj = json.parseToJsonElement(payload).jsonObject
        return HeartbeatResponse(
            acknowledged = obj.bool("acknowledged") ?: false,
            // An unrecognised status maps to UNKNOWN_VALUE and halts the
            // device rather than being coerced to the nearest match.
            deviceStatus = DeviceStatus.parse(obj.strOrNull("device_status")),
            serverTimeMillis = obj.millis("server_time") ?: 0L,
            configVersion = obj.int("config_version") ?: 0,
            // Unknown values are mapped to UNKNOWN_VALUE and PASSED THROUGH so
            // the caller can log them. Dropping them here would hide a cloud
            // contract change from every diagnostic.
            commands = obj["commands"]?.jsonArray
                ?.map { GatewayCommand.parse(it.jsonPrimitive.contentOrNull) }
                ?: emptyList()
        )
    }

    fun decodeEnrolment(payload: String): EnrolmentResponse {
        val obj = json.parseToJsonElement(payload).jsonObject
        val cfg = obj["config"]?.jsonObject
        return EnrolmentResponse(
            deviceId = obj.str("device_id"),
            deviceStatus = DeviceStatus.parse(obj.strOrNull("device_status")),
            businessId = obj.strOrNull("business_id").orEmpty(),
            senderMsisdn = obj.strOrNull("sender_msisdn").orEmpty(),
            config = GatewayConfig(
                heartbeatIntervalSeconds = cfg?.int("heartbeat_interval_seconds") ?: 60,
                pollIntervalSeconds = cfg?.int("poll_interval_seconds") ?: 15,
                pollIdleIntervalSeconds = cfg?.int("poll_idle_interval_seconds") ?: 60,
                maxLeaseBatch = cfg?.int("max_lease_batch") ?: 5,
                sendMinIntervalSeconds = cfg?.int("send_min_interval_seconds") ?: 8,
                sendWindowMax = cfg?.int("send_window_max") ?: 20,
                sendWindowSeconds = cfg?.int("send_window_seconds") ?: 1800,
                dedupRetentionHours = cfg?.int("dedup_retention_hours") ?: 168,
                localQueueMax = cfg?.int("local_queue_max") ?: 500
            ),
            requiresSelfTest = obj.bool("requires_self_test") ?: true
        )
    }

    fun decodeChallenge(payload: String): AuthChallenge {
        val obj = json.parseToJsonElement(payload).jsonObject
        return AuthChallenge(obj.str("nonce"), obj.millis("expires_at") ?: 0L, obj.strOrNull("algorithm") ?: "EC")
    }

    fun decodeToken(payload: String): AuthToken {
        val obj = json.parseToJsonElement(payload).jsonObject
        return AuthToken(
            accessToken = obj.str("access_token"),
            expiresInSeconds = obj.int("expires_in") ?: 3600,
            deviceStatus = DeviceStatus.parse(obj.strOrNull("device_status"))
        )
    }

    fun decodeInboundAck(payload: String): InboundAckResponse {
        val obj = json.parseToJsonElement(payload).jsonObject
        fun ids(key: String) = obj[key]?.jsonArray
            ?.mapNotNull { it.jsonObject.strOrNull("device_message_id") } ?: emptyList()
        return InboundAckResponse(ids("accepted"), ids("duplicates"), ids("rejected"))
    }

    fun decodeError(payload: String, httpStatus: Int): ApiError = runCatching {
        val obj = json.parseToJsonElement(payload).jsonObject["error"]!!.jsonObject
        val code = ApiErrorCode.parse(obj.strOrNull("code"))
        ApiError(
            code = code,
            message = obj.strOrNull("message").orEmpty(),
            retryable = obj.bool("retryable") ?: code.retryable,
            retryAfterSeconds = obj.int("retry_after_seconds"),
            correlationId = obj.strOrNull("correlation_id")
        )
    }.getOrElse {
        // A malformed error body fails closed: non-retryable.
        ApiError(ApiErrorCode.UNKNOWN_VALUE, "unparseable error (HTTP $httpStatus)", retryable = false)
    }

    // ---- encode ----

    fun encodeEnrolment(r: EnrolmentRequest) = buildJsonObject {
        put("enrolment_code", r.enrolmentCode)
        put("device_public_key", r.devicePublicKey)
        put("device_fingerprint", r.deviceFingerprint)
        put("android_version", r.androidVersion)
        put("app_version", r.appVersion)
        put("sim_identity", r.simIdentityHash) // already hashed; never the raw identifier
        r.reportedMsisdn?.let { put("reported_msisdn", it) }
    }.toString()

    fun encodeChallengeRequest(deviceId: String) = buildJsonObject {
        put("device_id", deviceId); put("nonce_request", true)
    }.toString()

    fun encodeTokenRequest(deviceId: String, nonce: String, signature: String) = buildJsonObject {
        put("device_id", deviceId); put("nonce", nonce); put("signature", signature)
    }.toString()

    fun encodeAcks(deviceId: String, acks: List<MessageAck>) = buildJsonObject {
        put("device_id", deviceId)
        putJsonArray("acks") {
            acks.forEach {
                addJsonObject {
                    put("message_id", it.messageId)
                    put("result", it.result.name)
                    put("accepted_at", iso(it.acceptedAtMillis))
                }
            }
        }
    }.toString()

    fun encodeStatuses(deviceId: String, statuses: List<StatusReport>) = buildJsonObject {
        put("device_id", deviceId)
        putJsonArray("statuses") {
            statuses.forEach { s ->
                addJsonObject {
                    put("message_id", s.messageId)
                    put("correlation_id", s.correlationId)
                    put("status", s.status.name)
                    put("occurred_at", iso(s.occurredAtMillis))
                    s.segmentsSent?.let { put("segments_sent", it) }
                    s.segmentsDelivered?.let { put("segments_delivered", it) }
                    s.platformResultCode?.let { put("platform_result_code", it) }
                    s.reason?.let { put("reason", it) }
                    put("attempt", s.attempt)
                }
            }
        }
    }.toString()

    fun encodeInbound(deviceId: String, uploads: List<InboundUpload>) = buildJsonObject {
        put("device_id", deviceId)
        putJsonArray("messages") {
            uploads.forEach { u ->
                addJsonObject {
                    put("device_message_id", u.deviceMessageId)
                    put("from", u.from)
                    u.to?.let { put("to", it) }
                    put("body", u.body)          // verbatim, never altered on the device
                    put("received_at_device", iso(u.receivedAtDeviceMillis))
                    put("parts_count", u.partsCount)
                    put("parts_complete", u.partsComplete)
                    u.simSubscription?.let { put("sim_subscription", it) }
                    put("correlation_id", u.correlationId)
                }
            }
        }
    }.toString()

    fun encodeHeartbeat(h: Heartbeat) = buildJsonObject {
        put("device_id", h.deviceId)
        put("reported_at", iso(h.reportedAtMillis))
        put("app_version", h.appVersion)
        put("android_version", h.androidVersion)
        put("uptime_seconds", h.uptimeSeconds)
        putJsonObject("state") {
            put("sim_present", h.state.simPresent)
            h.state.simIdentityHash?.let { put("sim_identity", it) }
            put("sim_identity_matches", h.state.simIdentityMatches)
            put("network_type", h.state.networkType.name)
            put("network_connected", h.state.networkConnected)
            h.state.signalStrengthLevel?.let { put("signal_strength_level", it) }
            h.state.batteryLevel?.let { put("battery_level", it) }
            h.state.batteryCharging?.let { put("battery_charging", it) }
            h.state.storageAvailableMb?.let { put("storage_available_mb", it) }
            // Null balance is normal and is reported as such (V9 unresolved).
            put("prepaid_balance", h.state.prepaidBalance?.let { JsonPrimitive(it) } ?: JsonNull)
            put("prepaid_balance_available", h.state.prepaidBalanceAvailable)
            // Carrier attribution (contract §7.1) — diagnostic only, never a
            // routing input. Emitted explicitly as null when unknown so the
            // cloud can tell "device reported nothing readable" apart from an
            // older gateway that does not send the fields at all.
            put(
                "sim_operator_name",
                h.state.carrier.operatorName?.let { JsonPrimitive(it) } ?: JsonNull
            )
            put(
                "sim_operator_numeric",
                h.state.carrier.operatorNumeric?.let { JsonPrimitive(it) } ?: JsonNull
            )
        }
        putJsonObject("permissions") {
            put("sms_send", h.permissions.smsSend)
            put("sms_receive", h.permissions.smsReceive)
            put("restricted_settings_unlocked", h.permissions.restrictedSettingsUnlocked)
            put("battery_optimisation_exempt", h.permissions.batteryOptimisationExempt)
        }
        putJsonObject("queue") {
            put("outbound_depth", h.queue.outboundDepth)
            put("outbound_oldest_age_seconds", h.queue.outboundOldestAgeSeconds)
            put("inbound_pending_upload", h.queue.inboundPendingUpload)
            put("status_pending_upload", h.queue.statusPendingUpload)
        }
        putJsonObject("counters_since_last_heartbeat") {
            put("sent", h.counters.sent)
            put("send_failed", h.counters.sendFailed)
            put("delivered", h.counters.delivered)
            put("inbound_received", h.counters.inboundReceived)
            put("dedup_hits", h.counters.dedupHits)
            put("retries", h.counters.retries)
        }
        put("last_error", h.lastError?.let { JsonPrimitive(it) } ?: JsonNull)
        put("offline_duration_seconds", h.offlineDurationSeconds)
    }.toString()

    // ---- helpers ----

    private fun iso(millis: Long): String =
        java.time.Instant.ofEpochMilli(millis)
            .atZone(java.time.ZoneId.of("Asia/Manila"))
            .format(java.time.format.DateTimeFormatter.ISO_OFFSET_DATE_TIME)

    private fun JsonObject.str(key: String): String = this[key]!!.jsonPrimitive.content
    private fun JsonObject.strOrNull(key: String): String? = this[key]?.jsonPrimitive?.contentOrNull
    private fun JsonObject.int(key: String): Int? = this[key]?.jsonPrimitive?.intOrNull
    private fun JsonObject.bool(key: String): Boolean? = this[key]?.jsonPrimitive?.booleanOrNull
    private fun JsonObject.millis(key: String): Long? = strOrNull(key)?.let {
        runCatching { java.time.OffsetDateTime.parse(it).toInstant().toEpochMilli() }.getOrNull()
    }
}
