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

### 2.3 The four endpoints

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

**What has *not* been verified:** nothing has run against a real handset. The
device-side half of the exchange is exercised by the JDK vectors and by the
Android module's own tests, which is as close as this environment reaches. A
physical enrolment remains **NEEDS VERIFICATION** and is blocked on §6.
