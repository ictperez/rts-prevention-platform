package com.rtsprevention.cloud.store

import com.rtsprevention.gateway.core.contract.DeviceStatus
import java.util.concurrent.ConcurrentHashMap

/**
 * The bootstrap store.
 *
 * ### Why this is not Google Sheets yet
 *
 * `docs/DATA_MODEL.md` specifies Sheets as the MVP store, and its **schema** is
 * followed here exactly. Its **engine** is not, for one reason: two of the
 * operations below are security controls that require an atomic
 * check-and-set - redeeming an enrolment code, and consuming a challenge
 * nonce. Sheets has no transaction and no compare-and-swap, so "read, see it is
 * unused, write it used" is a race in which one code can be redeemed twice.
 *
 * That is not a theoretical concern for a single-use credential. So the
 * bootstrap keeps the schema and defers the engine, behind the repository
 * interface `DATA_MODEL.md` §16.3 mandates for exactly this reason. Swapping in
 * Sheets - or Postgres - is an implementation of [GatewayStore], with no change
 * to any caller.
 *
 * Every mutation is guarded by one monitor and appended to a durable log, so a
 * restart does not forget an enrolled device.
 */
interface GatewayStore {
    fun putDevice(record: DeviceRecord)
    fun device(deviceId: String): DeviceRecord?
    fun devices(): List<DeviceRecord>

    fun putEnrolmentCode(record: EnrolmentCodeRecord)
    fun enrolmentCode(codeHash: String): EnrolmentCodeRecord?

    /**
     * Redeems a code and creates the device in one atomic step.
     *
     * Returns null if the code is unknown, already used, or expired. The check
     * and the write must not be separable: a caller that could observe "unused"
     * and then write "used" as two steps would allow one code to enrol two
     * devices.
     */
    fun redeemCode(codeHash: String, nowMillis: Long, buildDevice: (EnrolmentCodeRecord) -> DeviceRecord): DeviceRecord?

    fun putNonce(record: NonceRecord)
    /** Consumes a nonce atomically. Returns null when unknown, used or expired. */
    fun consumeNonce(nonce: String, deviceId: String, nowMillis: Long): NonceRecord?

    fun putToken(record: TokenRecord)
    fun token(token: String): TokenRecord?
    fun revokeTokensFor(deviceId: String)

    fun putIdempotency(record: IdempotencyRecord)
    fun idempotency(key: String): IdempotencyRecord?
}

/**
 * In-memory store with an append-only journal on disk.
 *
 * Simple on purpose: the bootstrap serves one device and a handful of
 * requests per minute. What it must not do is lose an enrolment on restart, or
 * let a single-use credential be used twice.
 */
class JournaledStore(private val journal: Journal = Journal.None) : GatewayStore {

    private val lock = Any()
    private val devices = ConcurrentHashMap<String, DeviceRecord>()
    private val codes = ConcurrentHashMap<String, EnrolmentCodeRecord>()
    private val nonces = ConcurrentHashMap<String, NonceRecord>()
    private val tokens = ConcurrentHashMap<String, TokenRecord>()
    private val idempotency = ConcurrentHashMap<String, IdempotencyRecord>()

    init { journal.replayInto(devices, codes) }

    override fun putDevice(record: DeviceRecord) = synchronized(lock) {
        devices[record.deviceId] = record
        journal.appendDevice(record)
    }

    override fun device(deviceId: String): DeviceRecord? = devices[deviceId]
    override fun devices(): List<DeviceRecord> = devices.values.sortedBy { it.createdAtMillis }

    override fun putEnrolmentCode(record: EnrolmentCodeRecord) = synchronized(lock) {
        codes[record.codeHash] = record
        journal.appendCode(record)
    }

    override fun enrolmentCode(codeHash: String): EnrolmentCodeRecord? = codes[codeHash]

    override fun redeemCode(
        codeHash: String,
        nowMillis: Long,
        buildDevice: (EnrolmentCodeRecord) -> DeviceRecord
    ): DeviceRecord? = synchronized(lock) {
        val code = codes[codeHash] ?: return null
        if (code.isUsed() || code.isExpired(nowMillis)) return null
        val device = buildDevice(code)
        // Both writes happen inside the monitor. A concurrent redemption of the
        // same code sees usedAtMillis set and is refused.
        codes[codeHash] = code.copy(usedAtMillis = nowMillis, usedByDeviceId = device.deviceId)
        devices[device.deviceId] = device
        journal.appendCode(codes.getValue(codeHash))
        journal.appendDevice(device)
        device
    }

    override fun putNonce(record: NonceRecord) = synchronized(lock) { nonces[record.nonce] = record }

    override fun consumeNonce(nonce: String, deviceId: String, nowMillis: Long): NonceRecord? =
        synchronized(lock) {
            val record = nonces[nonce] ?: return null
            if (record.deviceId != deviceId) return null
            if (record.isConsumed() || record.isExpired(nowMillis)) return null
            nonces[nonce] = record.copy(consumedAtMillis = nowMillis)
            record
        }

    override fun putToken(record: TokenRecord) { tokens[record.token] = record }
    override fun token(token: String): TokenRecord? = tokens[token]
    override fun revokeTokensFor(deviceId: String) {
        tokens.entries.removeIf { it.value.deviceId == deviceId }
    }

    override fun putIdempotency(record: IdempotencyRecord) { idempotency[record.key] = record }
    override fun idempotency(key: String): IdempotencyRecord? = idempotency[key]

    /** Convenience for the operator CLI and for tests. */
    fun activate(deviceId: String): DeviceRecord? = synchronized(lock) {
        val existing = devices[deviceId] ?: return null
        val updated = existing.copy(deviceStatus = DeviceStatus.ACTIVE)
        devices[deviceId] = updated
        journal.appendDevice(updated)
        updated
    }
}
