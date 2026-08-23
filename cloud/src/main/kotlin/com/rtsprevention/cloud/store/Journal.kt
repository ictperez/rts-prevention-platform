package com.rtsprevention.cloud.store

import com.rtsprevention.gateway.core.contract.DeviceStatus
import java.io.File
import kotlinx.serialization.json.*

/**
 * Append-only durability for the bootstrap store.
 *
 * One JSON object per line, last write wins on replay. Append-only because
 * `DATA_MODEL.md` §16.3 requires it of every audit-bearing dataset, and because
 * an enrolment that vanishes on restart would send an operator hunting for a
 * device fault that does not exist.
 */
interface Journal {
    fun appendDevice(record: DeviceRecord)
    fun appendCode(record: EnrolmentCodeRecord)
    fun replayInto(
        devices: MutableMap<String, DeviceRecord>,
        codes: MutableMap<String, EnrolmentCodeRecord>
    )

    /** Used by tests, which must never touch the operator's data. */
    object None : Journal {
        override fun appendDevice(record: DeviceRecord) = Unit
        override fun appendCode(record: EnrolmentCodeRecord) = Unit
        override fun replayInto(
            devices: MutableMap<String, DeviceRecord>,
            codes: MutableMap<String, EnrolmentCodeRecord>
        ) = Unit
    }
}

class FileJournal(private val file: File) : Journal {

    override fun appendDevice(record: DeviceRecord) = append(
        buildJsonObject {
            put("kind", "device")
            put("device_id", record.deviceId)
            put("business_id", record.businessId)
            put("label", record.label)
            put("public_key_spki", record.publicKeySpki)
            put("device_status", record.deviceStatus.name)
            put("device_fingerprint", record.deviceFingerprint)
            put("android_version", record.androidVersion)
            put("app_version", record.appVersion)
            put("sim_identity_hash", record.simIdentityHash)
            put("registered_msisdn", record.registeredMsisdn)
            put("created_at", record.createdAtMillis)
            record.lastHeartbeatAtMillis?.let { put("last_heartbeat_at", it) }
            record.lastCarrierName?.let { put("last_carrier_name", it) }
            record.lastCarrierNumeric?.let { put("last_carrier_numeric", it) }
            put("config_version", record.configVersion)
        }
    )

    override fun appendCode(record: EnrolmentCodeRecord) = append(
        buildJsonObject {
            put("kind", "code")
            // The hash only. A journal that leaked would hand over no usable code.
            put("code_hash", record.codeHash)
            put("business_id", record.businessId)
            put("label", record.label)
            put("registered_msisdn", record.registeredMsisdn)
            put("issued_at", record.issuedAtMillis)
            put("expires_at", record.expiresAtMillis)
            record.usedAtMillis?.let { put("used_at", it) }
            record.usedByDeviceId?.let { put("used_by_device_id", it) }
        }
    )

    override fun replayInto(
        devices: MutableMap<String, DeviceRecord>,
        codes: MutableMap<String, EnrolmentCodeRecord>
    ) {
        if (!file.exists()) return
        file.forEachLine { line ->
            if (line.isBlank()) return@forEachLine
            val obj = runCatching { Json.parseToJsonElement(line).jsonObject }.getOrNull()
                ?: return@forEachLine
            when (obj["kind"]?.jsonPrimitive?.content) {
                "device" -> {
                    val record = DeviceRecord(
                        deviceId = obj.text("device_id"),
                        businessId = obj.text("business_id"),
                        label = obj.text("label"),
                        publicKeySpki = obj.text("public_key_spki"),
                        deviceStatus = DeviceStatus.parse(obj.textOrNull("device_status")),
                        deviceFingerprint = obj.text("device_fingerprint"),
                        androidVersion = obj.text("android_version"),
                        appVersion = obj.text("app_version"),
                        simIdentityHash = obj.text("sim_identity_hash"),
                        registeredMsisdn = obj.text("registered_msisdn"),
                        createdAtMillis = obj.number("created_at"),
                        lastHeartbeatAtMillis = obj.numberOrNull("last_heartbeat_at"),
                        lastCarrierName = obj.textOrNull("last_carrier_name"),
                        lastCarrierNumeric = obj.textOrNull("last_carrier_numeric"),
                        configVersion = obj.numberOrNull("config_version")?.toInt() ?: 1
                    )
                    devices[record.deviceId] = record
                }
                "code" -> {
                    val record = EnrolmentCodeRecord(
                        codeHash = obj.text("code_hash"),
                        businessId = obj.text("business_id"),
                        label = obj.text("label"),
                        registeredMsisdn = obj.text("registered_msisdn"),
                        issuedAtMillis = obj.number("issued_at"),
                        expiresAtMillis = obj.number("expires_at"),
                        usedAtMillis = obj.numberOrNull("used_at"),
                        usedByDeviceId = obj.textOrNull("used_by_device_id")
                    )
                    codes[record.codeHash] = record
                }
            }
        }
    }

    private fun append(obj: JsonObject) {
        file.parentFile?.mkdirs()
        file.appendText(obj.toString() + "\n")
    }

    private fun JsonObject.text(key: String) = this[key]!!.jsonPrimitive.content
    private fun JsonObject.textOrNull(key: String) = this[key]?.jsonPrimitive?.contentOrNull
    private fun JsonObject.number(key: String) = this[key]!!.jsonPrimitive.long
    private fun JsonObject.numberOrNull(key: String) = this[key]?.jsonPrimitive?.longOrNull
}
