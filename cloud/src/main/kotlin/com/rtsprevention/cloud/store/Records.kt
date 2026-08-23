package com.rtsprevention.cloud.store

import com.rtsprevention.gateway.core.contract.DeviceStatus

/**
 * A registered gateway device.
 *
 * Field names follow `docs/DATA_MODEL.md` §4.16 `GatewayDevices`, so the
 * bootstrap store and the eventual sheet describe the same record rather than
 * two similar ones.
 *
 * **No customer or order data appears here, ever.** This is device and
 * transport state only.
 */
data class DeviceRecord(
    val deviceId: String,
    val businessId: String,
    val label: String,
    /** Base64url SPKI of the device's P-256 public key, bound at enrolment. */
    val publicKeySpki: String,
    val deviceStatus: DeviceStatus,
    val deviceFingerprint: String,
    val androidVersion: String,
    val appVersion: String,
    /** A hash. The raw SIM identifier is never transmitted or stored. */
    val simIdentityHash: String,
    /** Authoritative sender number, recorded by an operator - not device-reported. */
    val registeredMsisdn: String,
    val createdAtMillis: Long,
    val lastHeartbeatAtMillis: Long? = null,
    val lastCarrierName: String? = null,
    val lastCarrierNumeric: String? = null,
    val configVersion: Int = 1
)

/**
 * A single-use enrolment code.
 *
 * **Only the hash is stored.** A leaked store must not yield a usable code, on
 * the same reasoning that keeps review tokens hashed (`CLAUDE.md` §17.3).
 */
data class EnrolmentCodeRecord(
    val codeHash: String,
    val businessId: String,
    val label: String,
    val registeredMsisdn: String,
    val expiresAtMillis: Long,
    val issuedAtMillis: Long,
    val usedAtMillis: Long? = null,
    val usedByDeviceId: String? = null
) {
    fun isUsed(): Boolean = usedAtMillis != null
    fun isExpired(nowMillis: Long): Boolean = nowMillis >= expiresAtMillis
}

/** A challenge nonce. Single-use, short-lived, bound to one device. */
data class NonceRecord(
    val nonce: String,
    val deviceId: String,
    val issuedAtMillis: Long,
    val expiresAtMillis: Long,
    val consumedAtMillis: Long? = null
) {
    fun isConsumed(): Boolean = consumedAtMillis != null
    fun isExpired(nowMillis: Long): Boolean = nowMillis >= expiresAtMillis
}

/**
 * An access token.
 *
 * Opaque, random, short-lived and stored server-side so it can be revoked the
 * moment a device is suspended. **There is no permanent bearer credential
 * anywhere in this design** - the device's durable identity is a Keystore key
 * it cannot export, and everything else expires.
 */
data class TokenRecord(
    val token: String,
    val deviceId: String,
    val issuedAtMillis: Long,
    val expiresAtMillis: Long
) {
    fun isExpired(nowMillis: Long): Boolean = nowMillis >= expiresAtMillis
}

/** A replayed request's original outcome (contract §11.5). */
data class IdempotencyRecord(
    val key: String,
    val path: String,
    val statusCode: Int,
    val body: String,
    val storedAtMillis: Long
)
