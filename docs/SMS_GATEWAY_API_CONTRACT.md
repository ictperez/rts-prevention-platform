# SMS Gateway API Contract

**RTS Prevention & Customer Communication Platform** — cloud ↔ device interface

| | |
| --- | --- |
| **Document version** | 1.1 |
| **Change in 1.1** | §7.1 adds `sim_operator_name` and `sim_operator_numeric` to the heartbeat device state — additive, non-breaking, diagnostic only (approved 2026-08-23) |
| **Last updated** | 2026-08-22 |
| **Status** | Contract design. No implementation. No device connected. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md). Parent: [`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md) |

---

## Contents

1. [Transport and conventions](#1-transport-and-conventions)
2. [Authentication](#2-authentication)
3. [Errors](#3-errors)
4. [Endpoint summary](#4-endpoint-summary)
5. [Device registration](#5-device-registration)
6. [Outbound message contract](#6-outbound-message-contract)
7. [Heartbeat contract](#7-heartbeat-contract)
8. [Inbound message contract](#8-inbound-message-contract)
9. [Delivery status contract](#9-delivery-status-contract)
10. [Enumerations](#10-enumerations)
11. [Contract rules](#11-contract-rules)

---

## 1. Transport and conventions

| Property | Value |
| --- | --- |
| Transport | **HTTPS only.** TLS with certificate validation; cleartext refused |
| Direction | **Device always initiates.** No inbound reachability to the device is assumed |
| Format | `application/json; charset=utf-8` |
| Versioning | Path prefix `/v1/`. Breaking changes take a new prefix |
| Timestamps | ISO-8601 with explicit offset. **Server time is authoritative for ordering**; device-reported time is recorded as observed |
| Phone numbers | E.164 (`+63…`) in every field |
| IDs | Platform-generated, opaque, prefixed (`msg_`, `dev_`, `inm_`) |
| Idempotency | `Idempotency-Key` header required on every non-GET request |
| Max body | 256 KB |
| Clock skew | Requests older than 5 minutes by device clock are still accepted; skew is recorded and alerted on, never used to reject |

### 1.1 Standard headers

```
Authorization:    Bearer <access_token>
Idempotency-Key:  <uuid>            # required on POST
X-Device-Id:      dev_<id>
X-App-Version:    <semver>
X-Correlation-Id: <uuid>            # echoed into cloud audit
Content-Type:     application/json; charset=utf-8
```

---

## 2. Authentication

### 2.1 Model

Proof-of-possession of a device-held private key, exchanged for short-lived
access tokens. **No long-lived shared secret is stored on the phone.**

```
  enrolment    →  device generates keypair; private key never leaves the device
                  cloud binds the public key to the device record
  token grant  →  device requests a nonce, signs it, receives a short-lived
                  access token (default TTL 60 min)
  API calls    →  Bearer access token
  revocation   →  cloud marks the public key revoked; next token grant fails
```

Full rationale and threat model:
[`SMS_GATEWAY_SECURITY_MODEL.md`](SMS_GATEWAY_SECURITY_MODEL.md).

### 2.2 `POST /v1/gateway/auth/challenge`

**Request**
```json
{ "device_id": "dev_01H8X2", "nonce_request": true }
```

**Response `200`**
```json
{
  "nonce": "b64url-random-32-bytes",
  "expires_at": "2026-08-22T14:35:00+08:00",
  "algorithm": "Ed25519"
}
```

### 2.3 `POST /v1/gateway/auth/token`

**Request**
```json
{
  "device_id": "dev_01H8X2",
  "nonce": "b64url-random-32-bytes",
  "signature": "b64url-signature-over-nonce"
}
```

**Response `200`**
```json
{
  "access_token": "<opaque>",
  "token_type": "Bearer",
  "expires_in": 3600,
  "device_status": "ACTIVE"
}
```

`device_status` of `SUSPENDED`, `REVOKED` or `PENDING_ENROLMENT` returns `403`
with no token. **The device must stop sending and stop requesting work.**

---

## 3. Errors

Uniform envelope. Generic to unauthenticated callers; never leaks internal state.

```json
{
  "error": {
    "code": "DEVICE_SUSPENDED",
    "message": "Device is not permitted to operate.",
    "retryable": false,
    "retry_after_seconds": null,
    "correlation_id": "..."
  }
}
```

| HTTP | Code | Retryable | Device action |
| --- | --- | --- | --- |
| 400 | `INVALID_REQUEST` | No | Log, drop, alert via heartbeat |
| 401 | `INVALID_TOKEN` | Yes | Re-run token grant once, then back off |
| 403 | `DEVICE_SUSPENDED` / `DEVICE_REVOKED` | **No** | **Stop all operation.** Continue heartbeats only |
| 404 | `NOT_FOUND` | No | Drop |
| 409 | `IDEMPOTENCY_CONFLICT` | No | Treat as already-accepted |
| 410 | `MESSAGE_EXPIRED` | No | Discard locally, do not send |
| 413 | `PAYLOAD_TOO_LARGE` | No | Split or drop; alert |
| 429 | `RATE_LIMITED` | Yes | Honour `retry_after_seconds` |
| 5xx | `SERVER_ERROR` | Yes | Exponential backoff with jitter |

**Rule:** an unrecognised error code is treated as **non-retryable**, logged, and
surfaced in the heartbeat. Fail closed.

---

## 4. Endpoint summary

| Method | Path | Purpose |
| --- | --- | --- |
| `POST` | `/v1/devices/enrol` | One-time enrolment with an operator code |
| `POST` | `/v1/gateway/auth/challenge` | Request a signing nonce |
| `POST` | `/v1/gateway/auth/token` | Exchange a signed nonce for an access token |
| `POST` | `/v1/gateway/self-test` | Report self-test results |
| `POST` | `/v1/gateway/heartbeat` | Periodic health report |
| `GET` | `/v1/gateway/messages` | Lease queued outbound messages |
| `POST` | `/v1/gateway/messages/ack` | Acknowledge receipt (accepted or deduplicated) |
| `POST` | `/v1/gateway/messages/status` | Report send / delivery outcome |
| `POST` | `/v1/gateway/inbound` | Upload received SMS |

---

## 5. Device registration

### 5.1 `POST /v1/devices/enrol`

Unauthenticated except for the single-use enrolment code. Rate-limited per IP
and per code; failures are constant-time and generically worded.

**Request**
```json
{
  "enrolment_code": "XXXX-XXXX-XXXX",
  "device_public_key": "b64url-Ed25519-public-key",
  "device_fingerprint": "manufacturer/model/build-id",
  "android_version": "15",
  "app_version": "0.1.0",
  "sim_identity": "sha256-of-sim-identifier",
  "reported_msisdn": "+63XXXXXXXXXX"
}
```

| Field | Notes |
| --- | --- |
| `enrolment_code` | Single-use, short TTL, operator-issued |
| `device_public_key` | Generated on-device. **The private key never leaves the device** |
| `sim_identity` | **A hash, not the raw SIM identifier.** Sufficient to detect change without storing the identifier itself |
| `reported_msisdn` | **Advisory only.** Android may not report it reliably (V10); the registry value is authoritative |

**Response `201`**
```json
{
  "device_id": "dev_01H8X2",
  "device_status": "REGISTERED",
  "business_id": "biz_main",
  "sender_msisdn": "+63XXXXXXXXXX",
  "config": {
    "heartbeat_interval_seconds": 60,
    "poll_interval_seconds": 15,
    "poll_idle_interval_seconds": 60,
    "max_lease_batch": 5,
    "send_min_interval_seconds": 8,
    "send_window_max": 20,
    "send_window_seconds": 1800,
    "dedup_retention_hours": 168,
    "local_queue_max": 500
  },
  "requires_self_test": true
}
```

> `send_window_max` / `send_window_seconds` are the **local pacing** settings.
> They are set **below** both the Android outgoing-SMS guard and the assumed
> carrier fair-use limit, and the defaults above are conservative placeholders
> pending V3 and V4. They are safety limits, not throughput tuning.

### 5.2 `POST /v1/gateway/self-test`

**Request**
```json
{
  "device_id": "dev_01H8X2",
  "results": {
    "sms_send_permission": true,
    "sms_receive_permission": true,
    "restricted_settings_unlocked": true,
    "battery_optimisation_exempt": true,
    "foreground_service_running": true,
    "sim_present": true,
    "sim_identity_matches": true,
    "network_connected": true,
    "signal_strength_level": 3,
    "local_queue_empty": true,
    "storage_available_mb": 4096,
    "test_sms_sent_to_staff": true
  },
  "reported_at": "2026-08-22T14:30:00+08:00"
}
```

**Response `200`**
```json
{ "accepted": true, "device_status": "REGISTERED", "awaiting_operator_activation": true }
```

> **The device is never auto-activated.** An operator confirms the staff test
> SMS was actually received, then activates in the console. A device that
> reports its own success is not evidence that a customer would receive a
> message.

---

## 6. Outbound message contract

### 6.1 `GET /v1/gateway/messages`

Leases up to `max_lease_batch` queued messages for **this device only**.

`GET /v1/gateway/messages?max=5&wait=25`

`wait` requests long-polling seconds (0 = immediate return).

**Response `200`**
```json
{
  "messages": [
    {
      "message_id": "msg_01H8X2ABC",
      "correlation_id": "cor_01H8X2",
      "to": "+63XXXXXXXXXX",
      "body": "Kitchen Co: Hi Maria, your order 10432 is confirmed. ...",
      "segments_expected": 4,
      "priority": "NORMAL",
      "created_at": "2026-08-22T14:28:00+08:00",
      "expires_at": "2026-08-22T16:28:00+08:00",
      "lease_expires_at": "2026-08-22T14:33:00+08:00",
      "request_delivery_report": true,
      "subscription_hint": null
    }
  ],
  "queue_depth_remaining": 3,
  "next_poll_after_seconds": 15
}
```

| Field | Contract |
| --- | --- |
| `message_id` | **Cloud-generated.** The dedup key. Carried unchanged through status and audit |
| `body` | **Fully rendered.** The device sends it byte-for-byte and never modifies it |
| `expires_at` | Past this, the device **must not send**; it reports `EXPIRED` |
| `lease_expires_at` | If the device does not acknowledge by then, the cloud may redeliver — the device dedup ledger makes that safe |
| `priority` | `HIGH` \| `NORMAL` \| `LOW`. Ordering hint only; **not** a pacing bypass |
| `subscription_hint` | Optional SIM subscription on dual-SIM hardware (**NEEDS VERIFICATION** V13) |

**What is deliberately absent:** `order_id`, customer name, and every other
order field. The device needs a destination and a body; correlation happens in
the cloud by `message_id` (AG-4.4).

### 6.2 `POST /v1/gateway/messages/ack`

```json
{
  "device_id": "dev_01H8X2",
  "acks": [
    { "message_id": "msg_01H8X2ABC", "result": "ACCEPTED",     "accepted_at": "2026-08-22T14:29:10+08:00" },
    { "message_id": "msg_01H8X2ABD", "result": "DUPLICATE_IGNORED", "accepted_at": "2026-08-22T14:29:10+08:00" },
    { "message_id": "msg_01H8X2ABE", "result": "REJECTED_EXPIRED", "accepted_at": "2026-08-22T14:29:10+08:00" }
  ]
}
```

| `result` | Meaning |
| --- | --- |
| `ACCEPTED` | Persisted to the local queue; will be sent |
| `DUPLICATE_IGNORED` | **Already in the dedup ledger. Not sent again** |
| `REJECTED_EXPIRED` | Past `expires_at` on arrival |
| `REJECTED_QUEUE_FULL` | Local queue at capacity — backpressure |
| `REJECTED_INVALID` | Malformed; will not be sent |

> `DUPLICATE_IGNORED` is a **success**, not an error. It is the mechanism that
> prevents double-messaging a customer after a lost acknowledgement, and its
> rate is a monitored metric rather than an alarm.

---

## 7. Heartbeat contract

### `POST /v1/gateway/heartbeat`

**Request**
```json
{
  "device_id": "dev_01H8X2",
  "reported_at": "2026-08-22T14:30:00+08:00",
  "app_version": "0.1.0",
  "android_version": "15",
  "uptime_seconds": 86400,
  "state": {
    "sim_present": true,
    "sim_identity": "sha256-of-sim-identifier",
    "sim_identity_matches": true,
    "network_type": "WIFI",
    "network_connected": true,
    "signal_strength_level": 3,
    "battery_level": 100,
    "battery_charging": true,
    "storage_available_mb": 4096,
    "prepaid_balance": null,
    "prepaid_balance_available": false,
    "sim_operator_name": "Globe Telecom",
    "sim_operator_numeric": "51502"
  },
  "permissions": {
    "sms_send": true,
    "sms_receive": true,
    "restricted_settings_unlocked": true,
    "battery_optimisation_exempt": true
  },
  "queue": {
    "outbound_depth": 2,
    "outbound_oldest_age_seconds": 45,
    "inbound_pending_upload": 0,
    "status_pending_upload": 0
  },
  "counters_since_last_heartbeat": {
    "sent": 4, "send_failed": 0, "delivered": 3,
    "inbound_received": 1, "dedup_hits": 0, "retries": 0
  },
  "last_error": null,
  "offline_duration_seconds": 0
}
```

**Response `200`**
```json
{
  "acknowledged": true,
  "device_status": "ACTIVE",
  "server_time": "2026-08-22T14:30:01+08:00",
  "config_version": 3,
  "config": null,
  "commands": []
}
```

| Field | Purpose |
| --- | --- |
| `device_status` | `ACTIVE` \| `SUSPENDED` \| `REVOKED`. Anything but `ACTIVE` → **stop sending** |
| `config_version` | Device compares; requests fresh config on mismatch |
| `commands` | Bounded control set only: `PAUSE_SENDING`, `RESUME_SENDING`, `FLUSH_QUEUE`, `RUN_SELF_TEST`, `ROTATE_CREDENTIAL`, `CLEAR_EXPIRED` |

> **`commands` is deliberately a fixed, tiny enumeration.** It cannot carry a
> message, a recipient, or arbitrary instructions. A compromised cloud response
> must not be able to make the device send anything — the only path to sending
> is a leased message that passed the full send pipeline.

`prepaid_balance_available: false` is the expected MVP value until V9 is
resolved; a null balance is **not** an error state.

### 7.1 Carrier attribution — `sim_operator_name`, `sim_operator_numeric`

Two **diagnostic-only** fields naming the network the gateway SIM is attached
to, so a health record and any physical test result taken alongside it can be
attributed to the carrier it actually came from.

| Field | Type | Contract |
| --- | --- | --- |
| `sim_operator_name` | `string \| null` | Operator name as the SIM reports it, e.g. `Globe Telecom`. Sanitized and length-bounded (≤ 40 chars). `null` when unreadable, blank, or malformed |
| `sim_operator_numeric` | `string \| null` | MCC+MNC, exactly 5 or 6 ASCII digits, e.g. `51502`. `null` when unreadable or malformed |

**Why the contract carries this at all.** Physical validation runs in two
stages — stage 1 on any Philippine SIM (Globe or DITO), stage 2 on the SMART
SIM — and a result on one network closes nothing scoped to another. Leaving
carrier attribution to a human filling in a form is the weak point: the failure
mode is a Globe observation later read as a SMART one, which corrupts the
evidence base quietly and irreversibly. Recording it in the health record makes
attribution a fact rather than a recollection.

#### Rules

1. **Diagnostic metadata only.** Neither field may influence routing, channel
   selection, pacing, retry, or any other decision on the device or in the
   cloud. The router selects on brand, purpose, health and headroom and has no
   input representing carrier state (`CLAUDE.md` §12.4); that is the structural
   guarantee that the platform never moves traffic between networks to evade a
   carrier control, and these fields do not weaken it. They are written to the
   device health record and read by people.
2. **No MSISDN.** A carrier label is a network identity, never a subscriber
   identity. The device rejects any operator name containing a digit run of 7
   or more — a "carrier name" that looks like a phone number is malformed input
   and possibly a subscriber number, and the safe response is to report
   nothing. The device's own number stays governed by AG-13.4 and V10, reported
   separately and advisory only.
3. **No new permission.** Both values are readable without `READ_PHONE_STATE`,
   which this MVP does not request. Richer carrier data is not a sufficient
   reason to widen device access.
4. **UNKNOWN, never a guess.** No SIM ready, a blank or control-only name, a
   name over the length bound, or a numeric that is not 5–6 digits all report
   `null`. Values are **rejected, not repaired**: an over-long name is not
   truncated, because a truncated string is a fabricated carrier name.
5. **The two fields are independent.** A readable name with a malformed numeric
   reports the name and a `null` numeric. Partial knowledge is knowledge;
   invented knowledge is not.
6. **`null` is a normal value, not a fault.** It must not degrade device health,
   raise an alert, or block sending.

#### Backward compatibility

Per contract rule 11.8 (*unknown fields are ignored*), this is an **additive,
non-breaking** change and stays within `/v1/`:

| Gateway version | Sends | Cloud behaviour |
| --- | --- | --- |
| Before this change | Neither key | Treat both as `null` — identical to a device that reports them as unreadable |
| After this change, value readable | Both keys with values | Record as reported |
| After this change, value unreadable | Both keys, explicitly `null` | Record as unknown |

A device that omits the keys and one that sends `null` are **not**
distinguishable by the cloud, and deliberately so: both mean "no carrier
attribution available", and the cloud needs no special case for either. The
device always emits both keys explicitly so that the absent case only ever
arises from an older gateway.

Cloud-side, both fields are untrusted device-reported input (rule 11.6):
schema-validated, length-bounded, and never interpolated into a message,
a query, or a log line unescaped.

---

## 8. Inbound message contract

### `POST /v1/gateway/inbound`

**Request**
```json
{
  "device_id": "dev_01H8X2",
  "messages": [
    {
      "device_message_id": "dmsg_7f3a1c",
      "from": "+63XXXXXXXXXX",
      "to": "+63XXXXXXXXXX",
      "body": "wala ako sa bahay bukas, pwede ba sabado?",
      "received_at_device": "2026-08-22T14:31:02+08:00",
      "parts_count": 1,
      "parts_complete": true,
      "sim_subscription": 0
    }
  ]
}
```

| Field | Contract |
| --- | --- |
| `device_message_id` | Device-generated, stable. Dedup key with `device_id` |
| `body` | **Raw and unmodified.** No normalization, translation or truncation on the device |
| `parts_complete` | `false` if multipart reassembly timed out — the cloud records it as partial and routes to human review (**NEEDS VERIFICATION** V11) |
| `received_at_device` | Advisory; server receipt time is authoritative for ordering |

**Response `200`**
```json
{
  "accepted": [
    { "device_message_id": "dmsg_7f3a1c", "inbound_message_id": "inm_01H8X2", "status": "ACCEPTED" }
  ],
  "duplicates": [],
  "rejected": []
}
```

The device deletes a locally queued inbound message **only** after it appears in
`accepted` or `duplicates`. Anything else is retried.

> The cloud must accept an inbound upload even when the sender matches no
> customer and the body matches no known pattern. **Nothing is rejected for
> being unrecognisable** — it is stored and quarantined
> ([`INBOUND_SMS.md`](INBOUND_SMS.md) §6.3). `rejected` is reserved for
> malformed payloads, never for unrecognised content.

---

## 9. Delivery status contract

### `POST /v1/gateway/messages/status`

```json
{
  "device_id": "dev_01H8X2",
  "statuses": [
    {
      "message_id": "msg_01H8X2ABC",
      "correlation_id": "cor_01H8X2",
      "status": "SENT",
      "occurred_at": "2026-08-22T14:29:20+08:00",
      "segments_sent": 4,
      "platform_result_code": null,
      "reason": null,
      "attempt": 1
    },
    {
      "message_id": "msg_01H8X2ABC",
      "correlation_id": "cor_01H8X2",
      "status": "DELIVERED",
      "occurred_at": "2026-08-22T14:29:48+08:00",
      "segments_delivered": 4,
      "platform_result_code": null,
      "reason": null,
      "attempt": 1
    }
  ]
}
```

### 9.1 Status values

| Status | Meaning | Cloud effect |
| --- | --- | --- |
| `SENT` | Handset handed it to the network | `SMSLogs.status = SENT` |
| `SEND_FAILED` | Platform reported a send failure | `FAILED`; if permanent → `INVALID_PHONE` risk signal |
| `DELIVERED` | Carrier delivery report received | `DELIVERED`; contributes `SMS_DELIVERED` (risk-reducing) |
| `DELIVERY_FAILED` | Carrier reported non-delivery | `FAILED`; `INVALID_PHONE` risk signal |
| `DELIVERY_UNKNOWN` | No report within the window | **Normal.** Terminal for reporting; **no risk signal** |
| `EXPIRED` | Not sent before `expires_at` | `EXPIRED`; audited; surfaced if time-critical |
| `RETRYING` | Transient failure, retry scheduled | No terminal state yet |

> **`DELIVERY_UNKNOWN` must never be treated as failure.** Until V1 establishes
> whether SMART returns delivery reports at all, absence of a report is the
> expected case. Deriving `INVALID_PHONE` from silence would mark the entire
> customer base unreachable.

Status reports are **cumulative and idempotent** — the same status for the same
`message_id` may arrive more than once and must be applied once. Terminal states
are not overwritten by earlier ones arriving late.

---

## 10. Enumerations

| Enum | Values |
| --- | --- |
| `device_status` | `PENDING_ENROLMENT` \| `REGISTERED` \| `ACTIVE` \| `DEGRADED` \| `UNHEALTHY` \| `OFFLINE` \| `SUSPENDED` \| `REVOKED` |
| `ack_result` | `ACCEPTED` \| `DUPLICATE_IGNORED` \| `REJECTED_EXPIRED` \| `REJECTED_QUEUE_FULL` \| `REJECTED_INVALID` |
| `message_status` | `SENT` \| `SEND_FAILED` \| `DELIVERED` \| `DELIVERY_FAILED` \| `DELIVERY_UNKNOWN` \| `EXPIRED` \| `RETRYING` |
| `priority` | `HIGH` \| `NORMAL` \| `LOW` |
| `network_type` | `WIFI` \| `MOBILE` \| `NONE` |
| `command` | `PAUSE_SENDING` \| `RESUME_SENDING` \| `FLUSH_QUEUE` \| `RUN_SELF_TEST` \| `ROTATE_CREDENTIAL` \| `CLEAR_EXPIRED` |

---

## 11. Contract rules

1. **The device never receives order data.** Destination and body only.
2. **The device never modifies a message body.**
3. **The device never originates a message.** Every send traces to a leased
   `message_id` that passed the cloud send pipeline.
4. **`message_id` is the dedup key** and is carried unchanged everywhere.
5. **Every non-GET request carries an `Idempotency-Key`**; replaying it returns
   the original result rather than repeating the effect.
6. **The cloud validates everything.** Device-reported data is untrusted input
   and is schema-validated, length-bounded, and range-checked
   (`CLAUDE.md` §19.3).
7. **Server time is authoritative** for ordering; device time is recorded as
   reported.
8. **Unknown fields are ignored** on both sides, so the contract can extend
   without breaking older devices. Unknown *enum values* are treated as
   `UNKNOWN` and raise a `SystemEvent` — never coerced to the nearest match
   (`CLAUDE.md` §5.4.4).
9. **`commands` cannot carry content.** No response may cause a send.
10. **Failures fail closed.** Ambiguity means do not send.
