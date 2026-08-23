package com.rtsprevention.cloud

import com.rtsprevention.cloud.crypto.Crypto
import com.rtsprevention.cloud.domain.GatewayApi
import com.rtsprevention.cloud.domain.ServerConfig
import com.rtsprevention.cloud.http.HttpApi
import com.rtsprevention.cloud.store.EnrolmentCodeRecord
import com.rtsprevention.cloud.store.FileJournal
import com.rtsprevention.cloud.store.JournaledStore
import com.rtsprevention.gateway.core.util.Clock
import java.io.File

/**
 * Entry point: a server, plus the few operator actions the bootstrap needs.
 *
 * These operator actions are a **CLI, not a console**. No admin UI is being
 * built here; but a device cannot enrol without an enrolment code, and a code
 * cannot exist without something that mints one.
 */
fun main(args: Array<String>) {
    val store = JournaledStore(FileJournal(File(env("GATEWAY_JOURNAL_FILE", "./data/gateway-journal.jsonl"))))
    val clock = Clock { System.currentTimeMillis() }
    val config = ServerConfig()

    when (args.firstOrNull()) {
        null, "serve" -> serve(store, clock, config)
        "issue-code" -> issueCode(store, clock, args)
        "activate" -> activate(store, args)
        "list-devices" -> listDevices(store)
        else -> {
            println(USAGE)
            kotlin.system.exitProcess(2)
        }
    }
}

private fun serve(store: JournaledStore, clock: Clock, config: ServerConfig) {
    // PORT is assigned by the platform on Cloud Run and must be honoured
    // exactly; 8080 is only the local default.
    val port = env("PORT", "8080").toInt()
    val bindAddress = HttpApi.resolveBindAddress()
    val api = GatewayApi(store, clock, config)
    val server = HttpApi(api, store, clock).start(port, bindAddress)

    // Cloud Run sends SIGTERM before reclaiming an instance. Draining in-flight
    // requests costs one line and avoids a device seeing a truncated response
    // it would have to retry.
    Runtime.getRuntime().addShutdownHook(Thread {
        println("[cloud] shutting down")
        server.stop(3)
    })

    println("[cloud] listening on http://$bindAddress:$port")
    println("[cloud] endpoints: /v1/devices/enrol /v1/gateway/auth/challenge /v1/gateway/auth/token /v1/gateway/heartbeat")
    println("[cloud] TLS terminates in front of this process - it serves plain HTTP and must not be exposed directly")
    if (bindAddress == "0.0.0.0") {
        println("[cloud] bound to all interfaces (container mode)")
    }
    Thread.currentThread().join()
}

/**
 * Mints one single-use enrolment code and prints it **once**.
 *
 * Only its hash is stored, so this output cannot be recovered later. If it is
 * lost, issue another - that is cheaper than a store that can hand back live
 * credentials.
 */
private fun issueCode(store: JournaledStore, clock: Clock, args: Array<String>) {
    val businessId = argOf(args, "--business") ?: fail("--business is required")
    val label = argOf(args, "--label") ?: fail("--label is required")
    val msisdn = argOf(args, "--msisdn") ?: fail("--msisdn is required (the SIM's registered number, E.164)")
    val ttlMinutes = (argOf(args, "--ttl-minutes") ?: "30").toLong()

    val now = clock.nowMillis()
    val code = Crypto.randomToken(15)
    store.putEnrolmentCode(
        EnrolmentCodeRecord(
            codeHash = Crypto.sha256Hex(code),
            businessId = businessId,
            label = label,
            registeredMsisdn = msisdn,
            issuedAtMillis = now,
            expiresAtMillis = now + ttlMinutes * 60_000
        )
    )
    println("enrolment code: $code")
    println("valid for:      $ttlMinutes minutes, single use")
    println("business:       $businessId    label: $label    sender: $msisdn")
    println()
    println("Type it into the gateway app. It is shown once and stored only as a hash.")
}

/** An operator activates a device. Enrolment alone never does. */
private fun activate(store: JournaledStore, args: Array<String>) {
    val deviceId = args.getOrNull(1) ?: fail("usage: activate <device_id>")
    val updated = store.activate(deviceId) ?: fail("unknown device: $deviceId")
    println("${updated.deviceId} is now ${updated.deviceStatus}")
}

private fun listDevices(store: JournaledStore) {
    val devices = store.devices()
    if (devices.isEmpty()) {
        println("no devices enrolled")
        return
    }
    devices.forEach {
        println(
            "${it.deviceId}  ${it.deviceStatus}  ${it.label}  ${it.deviceFingerprint}  " +
                "android=${it.androidVersion}  carrier=${it.lastCarrierName ?: "unknown"}"
        )
    }
}

private fun env(name: String, fallback: String): String =
    System.getenv(name)?.takeIf { it.isNotBlank() } ?: fallback

private fun argOf(args: Array<String>, flag: String): String? {
    val index = args.indexOf(flag)
    return if (index >= 0 && index + 1 < args.size) args[index + 1] else null
}

private fun fail(message: String): Nothing {
    System.err.println("error: $message")
    System.err.println(USAGE)
    kotlin.system.exitProcess(2)
}

private val USAGE = """
    usage:
      serve                                            start the API (default)
      issue-code --business B --label L --msisdn +63.. [--ttl-minutes 30]
      activate <device_id>
      list-devices
""".trimIndent()
