# The PHP gateway backend

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-27 |
| **Status** | Four endpoints implemented in `web/`. Not deployed. No hosting purchased |
| **Authority** | [`SMS_GATEWAY_API_CONTRACT.md`](SMS_GATEWAY_API_CONTRACT.md), and the Android client itself |

---

## 1. What changed, architecturally

The RTS web application **is** the backend the Android gateway talks to.

```
   ┌──────────────────────────────────────────────┐
   │  RTS WEB APPLICATION / BACKEND      web/     │
   │                                              │
   │  Operator screens   ·   Customer form        │
   │  /v1/devices/enrol                           │
   │  /v1/gateway/auth/challenge                  │
   │  /v1/gateway/auth/token                      │
   │  /v1/gateway/heartbeat                       │
   │  /v1/gateway/messages          (lease)       │
   │  /v1/gateway/messages/ack                    │
   │  /v1/gateway/messages/status                 │
   │  /v1/gateway/inbound                         │
   └───────────────────────┬──────────────────────┘
                           │ HTTPS, device-initiated
                           ▼
                    Android Gateway
                           │
                       SMART SIM
                           │
                           ▼
                       Customer
```

There is **no separate cloud product**. Gateway state lives in the same
database, behind the same repository layer, created by the same migration
mechanism as orders, interventions and change requests. Two stores would mean
two places that could disagree about whether a device is suspended, and the
device would obey whichever one it happened to reach.

### What `cloud/` is now

The Kotlin bootstrap remains as the **executable specification**. It was not
deleted and should not be: it is the reference the PHP was ported from, its
tests encode the behaviour the PHP must reproduce, and it still runs on a
developer machine if a second opinion is ever needed. It is not the product.

---

## 2. The contract, read from the device

Every field name below was taken from `JsonCodec.kt` and `CloudClient.kt` in
this repository — **not from prose**. Where the contract document and the device
could drift, the device wins: it is the code that has to interoperate.

### 2.1 Headers (§1.1)

`CloudClient.headers()` sets these on every call:

| Header | Notes |
| --- | --- |
| `Idempotency-Key` | **Required on every POST.** A UUID per request |
| `X-Correlation-Id` | Echoed into the error envelope when present |
| `X-App-Version` | Semver |
| `X-Device-Id` | On authenticated calls |
| `Authorization` | `Bearer <access_token>` on authenticated calls |

### 2.2 Timestamps

**ISO-8601 with an explicit offset, Asia/Manila. Never epoch millis.**

`JsonCodec.millis()` parses every timestamp with
`java.time.OffsetDateTime.parse` and returns `null` on failure, which the
decoder then defaults to `0L`. A numeric `expires_at` would therefore become
"already expired" and a numeric `server_time` would become 1970 — silently, with
no error anywhere.

### 2.3 The four identity endpoints

**`POST /v1/devices/enrol`** — no authentication.

Request: `enrolment_code`, `device_public_key`, `device_fingerprint`,
`android_version`, `app_version`, `sim_identity` (already hashed on the device),
optional `reported_msisdn`.

Response `200`: `device_id`, `device_status`, `business_id`, `sender_msisdn`,
`config` (nine integers), `requires_self_test`.

**`POST /v1/gateway/auth/challenge`** — no authentication.

Request: `device_id`, `nonce_request`. Response `200`: `nonce`, `expires_at`,
`algorithm` (`"EC"`).

**`POST /v1/gateway/auth/token`** — no authentication; the proof *is* the
authentication.

Request: `device_id`, `nonce`, `signature`. Response `200`: `access_token`,
`expires_in` (seconds), `device_status`.

**`POST /v1/gateway/heartbeat`** — `Authorization: Bearer`.

Request: `device_id`, `reported_at`, `app_version`, `android_version`,
`uptime_seconds`, and the objects `state`, `permissions`, `queue`,
`counters_since_last_heartbeat`, plus `last_error` and
`offline_duration_seconds`.

Response `200`: `acknowledged`, `device_status`, `server_time`,
`config_version`, `config`, `commands`.

`commands` is always present and always empty for now. The device parses each
entry through `GatewayCommand.parse`, which maps anything it does not recognise
to `UNKNOWN_VALUE` and ignores it — so inventing a command would achieve
nothing except a diagnostic no one asked for.

### 2.3b The four traffic endpoints

**`GET /v1/gateway/messages?max=N&wait=S`** — `Authorization: Bearer`.

The one GET in the contract. `max` is clamped into `1..max_lease_batch`;
`wait` is read and **deliberately not honoured** — long-polling would hold a PHP
worker open for its duration, and returning immediately is what `wait=0` asks
for anyway. The device paces itself with `next_poll_after_seconds`.

Response `200`: `messages[]`, `queue_depth_remaining`, `next_poll_after_seconds`
— the three keys `JsonCodec.decodeLease` reads, and no others. Each message
carries `message_id`, `correlation_id`, `to`, `body`, `segments_expected`,
`priority`, `created_at`, `expires_at`, `lease_expires_at`,
`request_delivery_report`, `subscription_hint`.

The first four have **no fallback** in `JsonCodec` — `str()` is `this[key]!!`,
so an absent key is a crash on the handset rather than a default.

**`POST /v1/gateway/messages/ack`** — `device_id`, `acks[]` of
`{message_id, result, accepted_at}`.

**`POST /v1/gateway/messages/status`** — `device_id`, `statuses[]` of
`{message_id, correlation_id, status, occurred_at, segments_sent?,
segments_delivered?, platform_result_code?, reason?, attempt}`.

**`POST /v1/gateway/inbound`** — `device_id`, `messages[]` of
`{device_message_id, from, to?, body, received_at_device, parts_count,
parts_complete, sim_subscription?, correlation_id}`.

All three answer in §8's batch shape:

```json
{"accepted": [...], "duplicates": [...], "rejected": [{"...": "...", "reason": "…"}]}
```

§8 defines that shape for inbound. §6.2 and §9 define **no** response body, and
`CloudClient` reads none — `acknowledge` and `reportStatus` both parse to
`Unit`. Reusing §8's idiom rather than inventing a third one costs the device
nothing (it ignores the body) and lets an operator, a test and a curl session
tell the per-item outcomes apart, which a bare `200` cannot.

Inbound entries carry `device_message_id` in **every** bucket, because
`decodeInboundAck` maps all three by that key; an entry without one is invisible
to the device, which would then keep re-uploading a message already answered.

### 2.3c Why `message_id` is not the platform's outbox id

The platform mints its outbox id as `msg_<template category>_<order id>` —
e.g. `msg_ORDER_CONFIRMATION_ord_10432`. Handing that to the device would put an
order id **and** a template category on the wire in the first field of the first
message, and `templatecategory` is in `PayloadGuard.FORBIDDEN_FIELDS` by name.

So the queue mints a second, opaque id (`msg_` + 12 random bytes, base64url)
which is what crosses the wire, and stores the one-to-one mapping. Identity is
**preserved, not disclosed**: a status report still lands on the right outbox
row, and contract §11.4 — "`message_id` is the dedup key and is carried
unchanged everywhere" — holds for the id the device was actually given.

The decisive argument is retention. `dedup_retention_hours` defaults to 168, so
the device keeps every `message_id` for a week; it does not keep bodies. An
order-shaped id would sit in a handset's ledger long after the message it named
was gone.

**The rendered body is a different matter and does contain the order number**,
because §6.3 requires the customer to recognise their own order without clicking
anything. That is the message, sent once and not retained — not a field the
device parses, stores or correlates on.

### 2.4 Errors (§3)

```json
{"error":{"code":"INVALID_TOKEN","message":"…","retryable":true,"correlation_id":"…"}}
```

| HTTP | Code | Retryable |
| --- | --- | --- |
| 400 | `INVALID_REQUEST` | No |
| 401 | `INVALID_TOKEN` | Yes |
| 403 | `DEVICE_SUSPENDED` / `DEVICE_REVOKED` | **No** — device stops, heartbeats only |
| 404 | `NOT_FOUND` | No |
| 405 | `INVALID_REQUEST` | No |
| 409 | `IDEMPOTENCY_CONFLICT` | No |
| 413 | `PAYLOAD_TOO_LARGE` | No |

`retryable` travels on the wire because the device reads it. An unrecognised
code is treated as non-retryable by the device, so a code invented here would
silently stop a gateway rather than being politely ignored.

---

## 3. Authentication, exactly

```
  enrol      device generates a P-256 keypair inside the Android Keystore;
             the private key is non-exportable and never leaves the handset.
             The public key is bound to the device record.

  challenge  server issues a 32-byte random nonce, base64url, TTL 120 s,
             bound to one device, single-use.

  token      device base64url-DECODES the nonce, signs the raw bytes with
             SHA256withECDSA, base64url-encodes the DER signature.
             Server verifies, then issues an opaque token, TTL 900 s.
```

Three encodings, all dictated by `DeviceKeyStore.kt`:

| Value | Encoding |
| --- | --- |
| Public key | base64url **unpadded** of the X.509 SPKI DER |
| Signature | base64url unpadded of the **DER** ECDSA signature — not a raw r‖s pair |
| Signed bytes | the base64url-**decoded** nonce, not its text |

The third is the sharpest trap. `SyncCoordinator.kt` calls
`Base64.getUrlDecoder().decode(challenge.nonce)` before signing, so a server
verifying over the nonce *string* would reject every genuine device — and the
failure would look like a hardware problem rather than an encoding one.

### 3.1 The nonce is spent before it is checked

A nonce that fails verification is consumed anyway. Otherwise a wrong signature
could be retried against the same challenge until a guess landed.

### 3.2 Suspended is not revoked

A **revoked** device is refused at challenge, token and heartbeat. A
**suspended** device still authenticates and heartbeats, because §5 requires it
to be able to *hear* that it is suspended — a device cut off entirely would
retry forever with no way to learn why.

---

## 4. Enrolment codes

Issued by an operator, typed into the app, and then gone:

- **stored only as SHA-256.** There is no column for a plaintext code and no
  code path that has one to write;
- **single-use**, claimed inside a transaction whose `UPDATE` carries its own
  `used_at IS NULL` guard, so two devices racing on one code produce one device;
- **short-lived**, 30 minutes by default;
- **printed once**, by the CLI, to a terminal. There is no command to show it
  again because there is nothing to show;
- **unknown, used and expired are indistinguishable** to the caller — one status,
  one message. Telling them apart tells someone guessing codes which guesses
  were close.

A device that enrols is `REGISTERED`, never `ACTIVE`. An operator activates it.
Enrolling a device is not the same act as trusting it to carry traffic, and only
`ACTIVE` may send.

---

## 5. Idempotency (§11.5)

Every POST carries an `Idempotency-Key`, and the requirement is **enforced**
rather than assumed — a client that stops sending one is caught here, not by a
duplicated side effect later.

- a replay returns the original outcome **byte for byte**, with no effect
  repeated;
- the same key on a different endpoint is `409 IDEMPOTENCY_CONFLICT`;
- failures are replayed too. §11.5 makes no exception for them: the device asked
  once and gets one answer.

The lease is exempt, and twice over: §11.5 requires the key on every **non-GET**,
and leasing the same message twice is already safe by design — the device's
dedup ledger exists for exactly that, and a lease that is never acknowledged is
*meant* to be offered again.

---

## 5b. Queue and lease semantics

One table, `gateway_outbound_queue`, and six states:

| State | Meaning |
| --- | --- |
| `QUEUED` | Waiting for a device to lease it |
| `LEASED` | Held by a device; leasable again once `lease_expires_at` passes |
| `ACKED` | The device confirmed it holds it. Never offered again |
| `DONE` | A terminal status report arrived |
| `EXPIRED` | Past `expires_at` before it could be sent |
| `ABANDONED` | The device refused it as malformed |

**A lease is a timestamp, not a hand-off.** A row whose `lease_expires_at` has
passed is leasable again with no write of any kind, so recovery from a dead
handset, a dropped network or a lost acknowledgement needs nothing to run. That
is the whole answer to "a message must not become permanently lost because
Android crashed": it was never given away in the first place.

Lease TTL is 300 seconds, read off the contract's own §6.1 example (created
14:28, `lease_expires_at` 14:33) rather than picked.

Acknowledgement outcomes:

| `result` | Queue state | Outbox |
| --- | --- | --- |
| `ACCEPTED` | `ACKED` | unchanged — the device holds it, it has **not** sent it |
| `DUPLICATE_IGNORED` | `ACKED` | unchanged. A success, not an error |
| `REJECTED_EXPIRED` | `EXPIRED` | `EXPIRED` |
| `REJECTED_QUEUE_FULL` | `QUEUED` | unchanged — backpressure, re-offered later |
| `REJECTED_INVALID` | `ABANDONED` | `SEND_FAILED` |

Per-item refusals: `UNKNOWN_MESSAGE`, `NOT_LEASED_TO_DEVICE`, `LEASE_EXPIRED`
(the row returns to the queue), `NOT_LEASED`, `UNKNOWN_ACK_RESULT`, `MALFORMED`.
One bad item never discards a good one beside it.

### The outbox tells the truth about what has been sent

`SendOutcome::QUEUED_FOR_DEVICE` was added for this. `ACCEPTED` maps to an outbox
status of `SENT`, which would be a plain untruth for a pull transport — and one
the operator screen would repeat. The real `SENT` arrives as a status report
from the handset that actually sent it.

## 5c. Delivery reports and inbound

**Status reports** are deduplicated on `(message_id, status)`, which is contract
§9's rule expressed as a primary key: the same status may arrive repeatedly and
must be applied once. A terminal state is never overwritten by an earlier one
arriving late.

`SEND_FAILED` is deliberately **not** terminal — `Enums.kt` does not list it
either. The device retries after a failed send, so a later `SENT` is a normal
progression; marking it terminal would silently discard the outcome of every
successful retry.

`RETRYING` is recorded and applied to nothing. It means "no terminal state yet",
and overwriting the outbox with an in-progress marker would erase what the
previous attempt established.

> **`DELIVERY_UNKNOWN` is never failure.** Whether SMART returns delivery
> reports at all is unverified (V1), so silence is the expected case. Only
> `DELIVERY_FAILED` — the carrier reporting non-delivery — feeds `INVALID_PHONE`.

**Inbound uploads** are deduplicated on `device_message_id`, claimed per device
(another device's id is a collision, `rejected`, never a `duplicate`), and then
handed straight to the existing `InboundPipeline`. Normalization, classification,
intent, intervention and risk all stay where they were. The endpoint decides
nothing about meaning.

`rejected` is reserved for malformed payloads. An unmatchable sender and an
unreadable body are both stored and quarantined — nothing is refused for being
unrecognisable.

Server receipt time is authoritative for ordering; `received_at_device` is kept
beside it as reported. A message whose multipart reassembly did not complete is
recorded as partial and raises a staff task: half a sentence can invert its
meaning, and `wala akong order` truncated to `wala ako` reads as unavailability
rather than a denial that the order exists.

## 5d. Routing

`DeviceRouter` selects on `business_id`, `ACTIVE` status, outstanding load, then
`device_id` for determinism. **It has no input representing carrier block or
throttle state and must never have one** (CLAUDE.md §12.4). If a number is
throttled the platform stops and an operator contacts the carrier; a router that
cannot see the block cannot route around it.

No active device for a brand means the message stays `QUEUED` in the outbox and
is retried. It is never sent from another brand's SIM.

---

## 6. Local development, and the HTTPS problem

The Android app requires **HTTPS with a publicly trusted certificate** and pins
it. `CloudClient` fails closed on a pinning failure: the work stays queued and
is retried, and there is no unpinned or cleartext fallback path.

**Nothing in this slice weakens that**, and nothing should. Specifically: do not
add a debug `network_security_config`, do not disable pinning for a build
variant, and do not ship a trust-all `HostnameVerifier`.

That leaves a genuine gap, stated rather than papered over:

> **A handset cannot talk to `php -S localhost:8000`.** Plain HTTP is refused
> before the request is made.

The options, none of which are in scope here:

| Option | What it costs |
| --- | --- |
| **A tunnel** (`cloudflared`, `ngrok`, `tailscale funnel`) giving a public HTTPS hostname with a real certificate | Nothing to buy for a trial tier; the hostname changes between sessions, and the pins must match it |
| **Deploy to the eventual host** and point the device at it | Requires the hosting decision (D2) to be made |
| **A build variant that pins the tunnel's certificate** | Legitimate — it *pins*, it does not bypass — but it is a real build-config change and belongs with the device work |

The pins themselves remain a build prerequisite, as
[`ANDROID_GATEWAY_BUILD_PREREQUISITES.md`](ANDROID_GATEWAY_BUILD_PREREQUISITES.md)
records. Until a hostname exists there is nothing to pin, which is why physical
enrolment is still blocked on the hosting decision and not on this code.

---

## 7. Operator commands

```
php bin/console gateway:issue-code --business B --label L --msisdn +63... [--ttl-minutes 30]
php bin/console gateway:devices
php bin/console gateway:queue
php bin/console gateway:activate <device_id> [operator]
php bin/console gateway:suspend  <device_id> [reason]
php bin/console gateway:revoke   <device_id> [reason]
```

`--msisdn` is the SIM's registered number in E.164. It is the **authoritative**
sender identity, recorded by an operator and confirmed by a test SMS — Android
cannot reliably read its own number (V10), so the device-reported value is
advisory only.

Suspending or revoking also deletes the device's access tokens. A status change
whose credential outlives it is not a status change.

---

## 8. What was verified, and how

| Check | Method |
| --- | --- |
| Signature verification interoperates with the real crypto stack | **Golden vectors generated by the JDK** (`tests/Fixtures/device_auth_vectors.php`), not by PHP |
| The signed bytes are the decoded nonce | A JDK signature over the nonce *text* is refused |
| The signature is DER, not raw r‖s | Asserted on the JDK vector's bytes |
| Wrong curve / wrong algorithm refused | JDK-generated P-384 and RSA keys |
| Behaviour matches the Kotlin bootstrap | `GatewayApiTest` reproduces every guarantee `cloud/src/test/.../GatewayApiTest.kt` encodes |
| HTTP behaviour matches | `GatewayHttpTest` reproduces `HttpEndToEndTest.kt` |
| The whole flow over real HTTP | `php -S`, a real P-256 key, curl |
| A leased message passes the **device's own** admission rules | `tests/Support/AndroidPayloadGuard.php` — a transcription of `PayloadGuard.kt` and `Ids.kt`, run over real PHP responses |
| No order or customer field reaches the device | The same guard, over the whole lease payload |
| The whole traffic loop, device side included | `FakeAndroidGatewayTest` — enrol, sign, lease, ack, report, upload, then assert the RTS state |

> `tests/Support/AndroidPayloadGuard.php` is a **copy**, and a copy that has
> drifted is worse than none. If `PayloadGuard.kt` changes, that file changes
> with it.

### Deferred, deliberately

| Deferred | Why |
| --- | --- |
| Retry engine (exponential backoff, jitter, attempt caps) | `expires_at` already bounds how long a message keeps being offered. A second bound would only give the two a chance to disagree |
| Rate limiter and circuit breaker | Later work. The only bound here is `max_batch_items` (200), which exists because the 256 KB body cap does not stop a request full of tiny repeated objects |
| Long-polling (`wait`) | Would hold a PHP worker open. Returning immediately is contract-legal and the device paces itself |
| Device commands | The enum defines six and nothing in the specification says when the platform issues one. `commands` stays `[]` |
| Staff authentication for the operator screens | Slice scope; the console is the operator interface for now |
| `POST /v1/gateway/self-test` (§5.2) | Defined in the contract, not called by `CloudClient`, and not needed to carry traffic |
| A background expiry sweep | Expiry settles lazily, when a device next leases. With **no** device polling at all, an expired message's outbox row stays `QUEUED` until one does. Belongs with the scheduler, which does not exist yet |

One fix landed outside the endpoints, on a latent bug this slice would otherwise
have made visible: `SmsDispatcher` mapped `DUPLICATE_IGNORED` to an outbox status
of `SENT`. A duplicate dispatch establishes no new fact about a message - the
first one already set the status, and delivery reports may have advanced it - so
a redelivered instruction could reset a `DELIVERED` message to `SENT`, destroying
the one risk-reducing fact it had produced. It now records the duplicate and
leaves the status alone.

**What has *not* been verified:** nothing has run against a real handset. The
device-side half of the exchange is exercised by the JDK vectors and by the
Android module's own tests, which is as close as this environment reaches. A
physical enrolment remains **NEEDS VERIFICATION** and is blocked on §6.
