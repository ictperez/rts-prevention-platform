package com.rtsprevention.gateway.platform

import android.content.Context
import android.content.SharedPreferences
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey
import com.rtsprevention.gateway.core.contract.DeviceStatus
import com.rtsprevention.gateway.core.contract.GatewayConfig
import java.security.MessageDigest

/**
 * Device identity and configuration, held in encrypted preferences.
 *
 * Note what is stored and what is not: a device id, a business id, the
 * registered sender number, a **hash** of the SIM identity, and pacing config.
 * No access token is persisted — tokens are short-lived and held in memory, so
 * a stolen device yields nothing replayable even before revocation lands.
 */
class DeviceRegistry(context: Context) {

    private val prefs: SharedPreferences = EncryptedSharedPreferences.create(
        context,
        "gateway_registry",
        MasterKey.Builder(context).setKeyScheme(MasterKey.KeyScheme.AES256_GCM).build(),
        EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
        EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM
    )

    fun isEnrolled(): Boolean = deviceId() != null
    fun deviceId(): String? = prefs.getString(KEY_DEVICE_ID, null)
    fun businessId(): String? = prefs.getString(KEY_BUSINESS_ID, null)

    /**
     * The authoritative sender number is the one recorded at provisioning and
     * confirmed by the self-test SMS — **not** what the device reports about
     * itself, since Android cannot reliably read its own MSISDN (V10).
     */
    fun senderMsisdn(): String? = prefs.getString(KEY_SENDER_MSISDN, null)

    fun deviceStatus(): DeviceStatus = DeviceStatus.parse(prefs.getString(KEY_STATUS, null))

    fun saveEnrolment(deviceId: String, businessId: String, senderMsisdn: String, status: DeviceStatus) =
        prefs.edit()
            .putString(KEY_DEVICE_ID, deviceId)
            .putString(KEY_BUSINESS_ID, businessId)
            .putString(KEY_SENDER_MSISDN, senderMsisdn)
            .putString(KEY_STATUS, status.name)
            .apply()

    fun saveStatus(status: DeviceStatus) = prefs.edit().putString(KEY_STATUS, status.name).apply()

    // ---- SIM identity ----

    /**
     * Only a hash is ever stored or transmitted (security model §6). Enough to
     * detect a change; never the identifier itself.
     */
    fun recordSimIdentity(rawIdentity: String?) {
        val hash = rawIdentity?.let { hash(it) }
        prefs.edit().putString(KEY_SIM_HASH, hash).apply()
    }

    fun simIdentityHash(): String? = prefs.getString(KEY_SIM_HASH, null)

    /**
     * A changed SIM means the number customers see has changed, replies would
     * route to a stranger, and the device may have been stolen. Sending stops
     * and does **not** auto-recover — an operator must re-activate.
     */
    fun simMatches(currentRawIdentity: String?): Boolean {
        val known = simIdentityHash() ?: return currentRawIdentity != null
        return currentRawIdentity != null && hash(currentRawIdentity) == known
    }

    // ---- config ----

    fun saveConfig(config: GatewayConfig) = prefs.edit()
        .putInt(K_HEARTBEAT, config.heartbeatIntervalSeconds)
        .putInt(K_POLL, config.pollIntervalSeconds)
        .putInt(K_POLL_IDLE, config.pollIdleIntervalSeconds)
        .putInt(K_BATCH, config.maxLeaseBatch)
        .putInt(K_MIN_INTERVAL, config.sendMinIntervalSeconds)
        .putInt(K_WINDOW_MAX, config.sendWindowMax)
        .putInt(K_WINDOW_SECONDS, config.sendWindowSeconds)
        .putInt(K_DEDUP_HOURS, config.dedupRetentionHours)
        .putInt(K_QUEUE_MAX, config.localQueueMax)
        .apply()

    fun config(): GatewayConfig {
        val defaults = GatewayConfig()
        return GatewayConfig(
            heartbeatIntervalSeconds = prefs.getInt(K_HEARTBEAT, defaults.heartbeatIntervalSeconds),
            pollIntervalSeconds = prefs.getInt(K_POLL, defaults.pollIntervalSeconds),
            pollIdleIntervalSeconds = prefs.getInt(K_POLL_IDLE, defaults.pollIdleIntervalSeconds),
            maxLeaseBatch = prefs.getInt(K_BATCH, defaults.maxLeaseBatch),
            sendMinIntervalSeconds = prefs.getInt(K_MIN_INTERVAL, defaults.sendMinIntervalSeconds),
            sendWindowMax = prefs.getInt(K_WINDOW_MAX, defaults.sendWindowMax),
            sendWindowSeconds = prefs.getInt(K_WINDOW_SECONDS, defaults.sendWindowSeconds),
            dedupRetentionHours = prefs.getInt(K_DEDUP_HOURS, defaults.dedupRetentionHours),
            localQueueMax = prefs.getInt(K_QUEUE_MAX, defaults.localQueueMax)
        )
    }

    /** Clears everything on revocation or decommission. */
    fun wipe() = prefs.edit().clear().apply()

    private fun hash(value: String): String =
        MessageDigest.getInstance("SHA-256").digest(value.toByteArray())
            .joinToString("") { "%02x".format(it) }

    private companion object {
        const val KEY_DEVICE_ID = "device_id"
        const val KEY_BUSINESS_ID = "business_id"
        const val KEY_SENDER_MSISDN = "sender_msisdn"
        const val KEY_STATUS = "device_status"
        const val KEY_SIM_HASH = "sim_identity_hash"
        const val K_HEARTBEAT = "cfg_heartbeat"
        const val K_POLL = "cfg_poll"
        const val K_POLL_IDLE = "cfg_poll_idle"
        const val K_BATCH = "cfg_batch"
        const val K_MIN_INTERVAL = "cfg_min_interval"
        const val K_WINDOW_MAX = "cfg_window_max"
        const val K_WINDOW_SECONDS = "cfg_window_seconds"
        const val K_DEDUP_HOURS = "cfg_dedup_hours"
        const val K_QUEUE_MAX = "cfg_queue_max"
    }
}
