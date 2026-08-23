package com.rtsprevention.cloud.http

import com.rtsprevention.cloud.domain.ApiResult
import com.rtsprevention.cloud.domain.GatewayApi
import com.rtsprevention.cloud.domain.RequestHeaders
import com.rtsprevention.cloud.store.GatewayStore
import com.rtsprevention.cloud.store.IdempotencyRecord
import com.rtsprevention.gateway.core.contract.ApiErrorCode
import com.rtsprevention.gateway.core.util.Clock
import com.sun.net.httpserver.HttpExchange
import com.sun.net.httpserver.HttpServer
import java.net.InetSocketAddress
import java.nio.charset.StandardCharsets
import java.util.concurrent.Executors
import kotlinx.serialization.json.*

/**
 * HTTP transport for the bootstrap.
 *
 * `com.sun.net.httpserver` ships with the JDK, so the service that
 * authenticates devices carries no web framework and no transitive dependency
 * tree.
 *
 * It serves **plain HTTP**. TLS is terminated by the platform in front of it
 * (ADR-001 §3), which is why there is no certificate handling here: a container
 * that terminated its own TLS behind Cloud Run's would be terminating it twice,
 * with the outer one being the certificate the device actually validates.
 *
 * **Bind address matters.** A container platform routes to the container's
 * external interface, so a process bound to `127.0.0.1` is unreachable and the
 * deployment fails its health check. Locally the opposite is true: binding
 * `0.0.0.0` puts a device-enrolment API on the LAN. [resolveBindAddress]
 * chooses per environment rather than making either default wrong.
 */
class HttpApi(
    private val api: GatewayApi,
    private val store: GatewayStore,
    private val clock: Clock,
    private val maxBodyBytes: Int = 64 * 1024
) {

    fun start(port: Int, bindAddress: String = "127.0.0.1"): HttpServer {
        val server = HttpServer.create(InetSocketAddress(bindAddress, port), 0)
        server.executor = Executors.newFixedThreadPool(4)

        route(server, "/v1/devices/enrol") { body, headers -> api.enrol(body, headers) }
        route(server, "/v1/gateway/auth/challenge") { body, headers -> api.challenge(body, headers) }
        route(server, "/v1/gateway/auth/token") { body, headers -> api.token(body, headers) }
        route(server, "/v1/gateway/heartbeat") { body, headers -> api.heartbeat(body, headers) }

        // Liveness only. No device state, no counts - an unauthenticated
        // endpoint should reveal nothing beyond "the process is up".
        server.createContext("/healthz") { exchange ->
            respond(exchange, 200, buildJsonObject { put("status", "ok") })
        }

        server.start()
        return server
    }

    private fun route(
        server: HttpServer,
        path: String,
        handler: (JsonObject?, RequestHeaders) -> ApiResult
    ) {
        server.createContext(path) { exchange ->
            try {
                handle(exchange, path, handler)
            } catch (t: Throwable) {
                // Never leak internals to an unauthenticated caller
                // (CLAUDE.md 19.4). The detail belongs in the log, not the body.
                System.err.println("[cloud] unhandled error on $path: ${t::class.simpleName}: ${t.message}")
                respond(exchange, 500, errorBody(ApiErrorCode.SERVER_ERROR, "internal error", null))
            } finally {
                exchange.close()
            }
        }
    }

    private fun handle(
        exchange: HttpExchange,
        path: String,
        handler: (JsonObject?, RequestHeaders) -> ApiResult
    ) {
        if (exchange.requestMethod != "POST") {
            respond(exchange, 405, errorBody(ApiErrorCode.INVALID_REQUEST, "method not allowed", null))
            return
        }

        val headers = RequestHeaders(
            idempotencyKey = exchange.requestHeaders.getFirst("Idempotency-Key"),
            correlationId = exchange.requestHeaders.getFirst("X-Correlation-Id"),
            deviceId = exchange.requestHeaders.getFirst("X-Device-Id"),
            bearerToken = exchange.requestHeaders.getFirst("Authorization")
                ?.takeIf { it.startsWith("Bearer ") }?.removePrefix("Bearer ")?.trim()
                ?.takeIf { it.isNotEmpty() },
            appVersion = exchange.requestHeaders.getFirst("X-App-Version")
        )

        // Contract 11.5: every non-GET carries an Idempotency-Key. Enforced
        // rather than assumed, so a client that stops sending one is caught
        // here and not by a duplicated side effect later.
        val key = headers.idempotencyKey?.takeIf { it.length in 1..200 }
        if (key == null) {
            respond(exchange, 400, errorBody(ApiErrorCode.INVALID_REQUEST, "Idempotency-Key required", headers.correlationId))
            return
        }

        store.idempotency(key)?.let { previous ->
            if (previous.path != path) {
                // The same key against a different endpoint is a client bug,
                // and replaying the other endpoint's answer would be worse.
                respond(
                    exchange, 409,
                    errorBody(ApiErrorCode.IDEMPOTENCY_CONFLICT, "key already used on another endpoint", headers.correlationId)
                )
                return
            }
            // Replay: the original outcome, with no side effect repeated.
            writeRaw(exchange, previous.statusCode, previous.body)
            return
        }

        val raw = exchange.requestBody.readNBytes(maxBodyBytes + 1)
        if (raw.size > maxBodyBytes) {
            respond(exchange, 413, errorBody(ApiErrorCode.PAYLOAD_TOO_LARGE, "body too large", headers.correlationId))
            return
        }
        val text = String(raw, StandardCharsets.UTF_8)
        val body = runCatching { Json.parseToJsonElement(text) as? JsonObject }.getOrNull()

        val result = handler(body, headers)
        val serialized = result.body.toString()
        store.putIdempotency(IdempotencyRecord(key, path, result.status, serialized, clock.nowMillis()))
        writeRaw(exchange, result.status, serialized)
    }

    private fun errorBody(code: ApiErrorCode, message: String, correlationId: String?): JsonObject =
        buildJsonObject {
            putJsonObject("error") {
                put("code", code.name)
                put("message", message)
                put("retryable", code.retryable)
                correlationId?.let { put("correlation_id", it) }
            }
        }

    private fun respond(exchange: HttpExchange, status: Int, body: JsonObject) =
        writeRaw(exchange, status, body.toString())

    private fun writeRaw(exchange: HttpExchange, status: Int, body: String) {
        val bytes = body.toByteArray(StandardCharsets.UTF_8)
        exchange.responseHeaders.add("Content-Type", "application/json; charset=utf-8")
        exchange.sendResponseHeaders(status, bytes.size.toLong())
        exchange.responseBody.use { it.write(bytes) }
    }

    companion object {
        /**
         * Which interface to listen on.
         *
         * Neither default is safe everywhere, so neither is hard-coded:
         *
         *  - an explicit `BIND_ADDRESS` always wins;
         *  - inside a managed container the process must listen on all
         *    interfaces or the platform cannot reach it. Cloud Run always sets
         *    `K_SERVICE`, so its presence is the signal;
         *  - otherwise `127.0.0.1`, so running this on a laptop does not put a
         *    device-enrolment API on the local network.
         *
         * Pure, so the rule is testable without opening a socket.
         */
        fun resolveBindAddress(
            explicit: String? = System.getenv("BIND_ADDRESS"),
            containerMarker: String? = System.getenv("K_SERVICE")
        ): String = when {
            !explicit.isNullOrBlank() -> explicit
            !containerMarker.isNullOrBlank() -> "0.0.0.0"
            else -> "127.0.0.1"
        }
    }
}
