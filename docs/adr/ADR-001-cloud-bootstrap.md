# ADR-001 — Cloud bootstrap: stack, hosting and storage

| | |
| --- | --- |
| **Status** | Accepted for the bootstrap scope |
| **Date** | 2026-08-23 |
| **Resolves** | **D1** (technology stack) and **D5** (backend hosting) — for the gateway bootstrap only |
| **Scope** | Device enrolment, device authentication, heartbeat. Nothing else |

---

## Context

The Android gateway is built, installed and running on an Android 13 handset.
It asks for an enrolment code. Nothing exists to give it one: a repository
audit found the cloud side 0% implemented — no server, no console, no endpoint.

`config.xml` still points at `https://REPLACE_WITH_CLOUD_HOSTNAME`.

What is needed is the smallest thing that lets a real device enrol, prove
possession of its key, and report health — with no shortcuts in the parts that
are security controls.

---

## 1. Backend technology — **Kotlin/JVM, JDK-only HTTP**

`com.sun.net.httpserver` from the JDK, no web framework.

**Why Kotlin/JVM and not Node or Python:** `gateway-core` already holds the
contract types, enums, id rules and error codes the device uses. A JVM server
consumes that module **directly, as a Gradle composite build** — so the cloud
and the device do not have two definitions of `DeviceStatus`, `ApiErrorCode` or
`GatewayConfig` that can drift. The requirement "derived from CloudClient.kt,
not invented independently" becomes structural rather than a matter of
discipline.

Second reason: ECDSA verification is `java.security.Signature`, in the JDK. A
service whose entire job is authenticating a device is a poor place to add a
dependency for its most security-critical operation.

**Total runtime dependencies: one** — `kotlinx-serialization-json`, for JSON.
No framework, no HTTP library, no crypto library.

## 2. Hosting — **a container platform that terminates TLS, recommended Google Cloud Run**

The process listens on plain HTTP on `127.0.0.1` and is fronted by the
platform's TLS termination.

Cloud Run is the recommendation because it issues a publicly trusted
certificate on a `*.run.app` hostname with no configuration, scales to zero
between heartbeats, and — when the Sheets store arrives — service-account auth
to Google APIs is native. Fly.io or Render are equivalent for this purpose;
what matters is the next section.

**This ADR does not provision anything.** Deployment is a separate, owner-run
step.

## 3. HTTPS/TLS — **publicly trusted certificate, non-negotiable**

The device trusts the **system CA store only** and has no debug override
(`network_security_config.xml`). Consequences, already proven on the handset:

- a self-signed certificate **will be rejected** — there is no bypass to enable;
- a plain-HTTP endpoint will be rejected: cleartext is refused in every variant;
- for local testing, use a tunnel that presents a publicly trusted certificate,
  or a real hostname with a real certificate. Do not weaken the device.

Certificate **pinning** stays off until real pins exist: pins live in
`config.xml`, enforced by OkHttp, on in release. Blank pins in a release build
ship unpinned — filling them is a release prerequisite, recorded there.

## 4. Storage — **schema from `DATA_MODEL.md`, engine deferred**

The bootstrap stores records in memory with an append-only JSON-lines journal
on disk, behind a `GatewayStore` interface.

**Sheets is not used yet, and this is a deliberate deviation.** Two operations
here are security controls that need an atomic check-and-set: redeeming a
single-use enrolment code, and consuming a challenge nonce. Sheets has no
transaction and no compare-and-swap, so "read it, see unused, write used" is a
race in which one code can enrol two devices. That is not acceptable for a
single-use credential.

So the bootstrap keeps the **schema** (`GatewayDevices` field names follow
`DATA_MODEL.md` §4.16) and defers the **engine**, behind exactly the repository
layer §16.3 mandates. Swapping in Sheets — or Postgres — is an implementation
of one interface, with no caller changed.

## 5. Enrolment-code storage — **hash only, single-use, short-lived**

- The code is shown **once**, when minted, and never recoverable afterwards.
- Only `SHA-256(code)` is stored, on the same reasoning that keeps review
  tokens hashed (`CLAUDE.md` §17.3): a leaked store must yield no usable
  credential.
- Default TTL 30 minutes, configurable per issue.
- Redemption is atomic and marks the code used with the device it created.
- Unknown, used and expired codes return an **identical** response. A
  distinguishable error tells someone guessing which guesses were close.

## 6. Device-record storage — **`GatewayDevices` schema, no customer data**

`device_id`, `business_id`, `label`, `public_key_spki`, `device_status`,
`device_fingerprint`, `android_version`, `app_version`, `sim_identity_hash`,
`registered_msisdn`, `created_at`, `last_heartbeat_at`, `last_carrier_*`,
`config_version`.

Device and transport state only — no order id, customer id, name, address or
message body reaches the cloud from this path, and the device has none to send.

**Enrolment yields `REGISTERED`, never `ACTIVE`.** An operator activates a
device; enrolling one must not be the same act as trusting it.

## 7. Authentication — **P-256 proof of possession, verified for real**

1. `POST /v1/gateway/auth/challenge` issues a 32-byte random nonce, base64url,
   single-use, TTL 120 s, bound to one device.
2. The device signs the **base64url-decoded nonce bytes** with its Keystore key.
3. `POST /v1/gateway/auth/token` verifies `SHA256withECDSA` against the public
   key bound at enrolment, then issues an opaque random access token with a
   900 s TTL, stored server-side so it can be revoked.

Encodings match `DeviceKeyStore.kt` exactly: base64url unpadded, X.509 SPKI for
the key, DER for the signature.

**No permanent bearer credential exists anywhere.** The device's durable
identity is a key it cannot export; everything else expires. A nonce is spent
whether or not verification succeeds, so a wrong signature cannot be ground
against the same challenge.

## 8. Secrets and configuration — **environment variables, no secrets in the repo**

`PORT` and `GATEWAY_JOURNAL_FILE` are the only settings, and neither is a
secret. There is no API key, no shared secret and no service-account file in
this bootstrap — an outcome of choosing proof-of-possession over bearer
credentials. Names are recorded in `.env.example`; values never are.

## 9. MVP components

| Component | Status |
| --- | --- |
| `GatewayApi` — the four endpoints | Implemented |
| `HttpApi` — JDK HTTP, headers, idempotency replay | Implemented |
| `Crypto` — P-256 parsing, ECDSA verification, hashing | Implemented |
| `GatewayStore` + `JournaledStore` + `FileJournal` | Implemented |
| Operator CLI: `issue-code`, `activate`, `list-devices` | Implemented |
| Outbound lease / ack / status endpoints | **Not built** — out of scope |
| Inbound SMS endpoint | **Not built** — out of scope |
| Operator console UI | **Not built** — deliberately |
| Sheets-backed store | **Not built** — see §4 |

---

## Consequences

**Good.** One shared contract module, so device and cloud cannot disagree about
types. One runtime dependency. Real cryptographic verification from the first
commit. The whole thing runs locally with `./gradlew run` and is testable
without deploying anything.

**Accepted costs.** The JDK HTTP server has no routing, middleware or request
logging beyond what is written here — fine at four endpoints, not at forty.
Storage is single-process: this bootstrap cannot run two instances, which is
acceptable for one handset and must be revisited before it is not.

**Revisit when:** outbound message leasing arrives (needs the queue and
probably a real database), or a second device is added (needs the store to be
shared).

**Already hit:** the Cloud Run audit found that a per-instance store makes
enrolment impossible on Cloud Run as it stands - the operator CLI cannot reach
the serving instance, and an ephemeral filesystem forgets enrolled devices on
every cold start. See
[`CLOUD_BOOTSTRAP_DEPLOYMENT.md`](../CLOUD_BOOTSTRAP_DEPLOYMENT.md) §4 for the
two options. It does not change this ADR's decisions; it dates the point at
which §4's deferral has to end.

## What this ADR does not decide

The platform's own stack — the RTS engine, risk model, Pancake and J&T
integration, the customer-facing form. **D1 is resolved for the gateway
bootstrap only.** A different choice for the RTS platform remains open, and
nothing here forecloses it.
