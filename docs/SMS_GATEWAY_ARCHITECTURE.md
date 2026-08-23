# SMS Gateway Architecture

**RTS Prevention & Customer Communication Platform** — MVP SMS transport

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Design. No application code exists. No device connected. |
| **Decision** | **Owner-operated Android SMS gateway on a SMART prepaid SIM.** Resolves open decision `D3`. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md) §12. Companions: [`ANDROID_GATEWAY_REQUIREMENTS.md`](ANDROID_GATEWAY_REQUIREMENTS.md), [`SMS_GATEWAY_API_CONTRACT.md`](SMS_GATEWAY_API_CONTRACT.md), [`SMS_GATEWAY_SECURITY_MODEL.md`](SMS_GATEWAY_SECURITY_MODEL.md), [`SMS_GATEWAY_TEST_PLAN.md`](SMS_GATEWAY_TEST_PLAN.md) |

---

## Contents

1. [The decision](#1-the-decision)
2. [What this resolves and what it costs](#2-what-this-resolves-and-what-it-costs)
3. [Topology](#3-topology)
4. [Components](#4-components)
5. [Outbound message flow](#5-outbound-message-flow)
6. [Inbound message flow](#6-inbound-message-flow)
7. [Delivery status flow](#7-delivery-status-flow)
8. [Device registration flow](#8-device-registration-flow)
9. [Heartbeat and offline detection](#9-heartbeat-and-offline-detection)
10. [Failure and recovery scenarios](#10-failure-and-recovery-scenarios)
11. [Capacity and throughput](#11-capacity-and-throughput)
12. [Multi-device and multi-SIM](#12-multi-device-and-multi-sim)
13. [Reference projects](#13-reference-projects)
14. [Migration path](#14-migration-path)
15. [NEEDS VERIFICATION register](#15-needs-verification-register)

---

## 1. The decision

**MVP SMS transport:**

```
   SMART prepaid SIM  →  Android phone  →  our own Android SMS Gateway app
                                                    ↓  HTTPS
                                        RTS Prevention cloud application
```

**No commercial SMS provider is used for the MVP.** Not PhilSMS, not Twilio, not
SimGate, not any aggregator. This closes `D3` and supersedes the provider
shortlist in
[`FEASIBILITY_AND_INTEGRATION_RESEARCH.md`](FEASIBILITY_AND_INTEGRATION_RESEARCH.md)
§6 and the conditional recommendations in
[`FEASIBILITY_DECISION.md`](FEASIBILITY_DECISION.md) §2.6–2.7.

**Sender identity is the real SMART mobile number.** No alphanumeric sender ID is
registered, requested, or simulated.

> **One capacity concern, recorded once and then set aside.** The earlier
> research recommended a provider for outbound precisely because a consumer SIM
> has a throughput ceiling (§11). That constraint is real and unchanged by this
> decision. It is not an objection — for an MVP at unverified but probably
> modest volume, owning the transport buys two-way messaging, no vendor
> contract, no registration lead time, and full control. The correct response is
> to **size the ceiling honestly and define the migration trigger** (§14), which
> is what this document does.

---

## 2. What this resolves and what it costs

### 2.1 Resolved — three genuine wins

| Previously blocked | Now |
| --- | --- |
| **B2 — inbound SMS on a PH number** | **Resolved.** A physical SIM receives SMS natively. This was the single largest threat to the no-click communication model |
| **Sticky routing** (`CLAUDE.md` §12.3) — believed unachievable, since a registered alphanumeric sender ID is one-way | **Restored as originally written.** One number sends *and* receives, so a conversation never jumps identities and no "reply to this other number" wording is needed |
| Sender-ID registration lead time — 2–4 weeks per telco, blocking gate 5.4 | **Eliminated.** No alphanumeric sender ID means no registration queue |

The proposed amendment **A1** in `FEASIBILITY_DECISION.md` §3.3 — redefining
sticky routing around "a stable, advertised inbound identity" — is therefore
**withdrawn**. The original requirement stands.

### 2.2 Costs — stated plainly

| Cost | Consequence | Mitigation |
| --- | --- | --- |
| **No branded sender** | The message arrives from an unrecognised mobile number. In a market with heavy SMS scam traffic, that is a recognition problem | **The brand name must be the first thing in the message body.** See §2.3 |
| **Throughput ceiling** | Android's own outgoing-SMS guard and carrier fair use both bind (§11) | Size it, monitor it, migrate on the trigger (§14) |
| **A phone is not a server** | Battery, thermal, OS updates, Doze, app kills, and someone unplugging it | Heartbeat, offline detection, persistent queue, operational runbook |
| **No SLA, no provider support** | When it breaks, it is ours to fix | Alerting; a spare provisioned device |
| **Single point of failure** | One device, one SIM, in one place | Multi-device support designed now, deployed when justified (§12) |
| **Prepaid balance** | A silent, complete outage when load runs out | Balance monitoring as a first-class health signal (§9.4) |

### 2.3 Consequence for message content

Because the sender field carries no brand, **the first characters of the body
must establish who is messaging.** This raises the value of the awareness SMS
content rules already in [`INBOUND_SMS.md`](INBOUND_SMS.md) §3 and makes brand
identity non-negotiable rather than merely recommended.

It also interacts with the segment-count problem (§11.3): brand identity costs
characters, and characters cost segments, and segments consume the Android
throughput guard.

---

## 3. Topology

```
┌──────────────────────────────────────────────────────────────────────────────┐
│  RTS PREVENTION CLOUD APPLICATION                                            │
│                                                                              │
│   Automation ─┐                                                              │
│   Staff ──────┼──▶ SEND PIPELINE ──▶ OUTBOUND QUEUE ──▶ Gateway Dispatcher    │
│   AI (gated) ─┘    suppression·consent·caps·quiet     (per-device lease)      │
│                    hours·dedup·render·GATE                    │              │
│                                                               │              │
│   Inbound Pipeline ◀── Inbound Ingest ◀── Gateway API ◀────────┤              │
│   Risk · Conversations · Interventions       ▲                │              │
│                                              │                │              │
│   Device Registry · Health Monitor ──────────┤                │              │
└──────────────────────────────────────────────┼────────────────┼──────────────┘
                                               │ HTTPS (TLS)    │ HTTPS (TLS)
                                     device→cloud      cloud→device is PULL
                                     (inbound, DLR,    (device polls or holds
                                      heartbeat, ack)   a long-poll; see §5.2)
                                               │                │
┌──────────────────────────────────────────────┴────────────────┴──────────────┐
│  ANDROID SMS GATEWAY APP  (our own; owner-operated device)                   │
│                                                                              │
│   Auth/Token Store · Local Outbound Queue (persistent) · Sender Worker        │
│   Inbound Receiver · DLR Receiver · Heartbeat Worker · Local Audit Log        │
│   Dedup Ledger (idempotency keys seen)                                        │
└──────────────────────────────────┬───────────────────────────────────────────┘
                                   │ Android telephony APIs
┌──────────────────────────────────┴───────────────────────────────────────────┐
│  SMART PREPAID SIM  ──  carrier network  ──  customer handsets                │
└──────────────────────────────────────────────────────────────────────────────┘
```

**Direction of trust.** The device never receives an unauthenticated push. The
cloud never trusts device-reported data without validating it against its own
records. Both sides authenticate every request.

---

## 4. Components

### 4.1 Cloud side

| Component | Responsibility |
| --- | --- |
| **Send pipeline** | Unchanged from `CLAUDE.md` §7.5 and the architecture doc §10 — suppression, consent, frequency caps, quiet hours, dedup, render, then the `SMS_ALLOW_SEND` gate. **The gateway sits downstream of this and adds no bypass** |
| **Outbound queue** | Durable, ordered per device, survives restart. Holds messages the gateway has not yet acknowledged |
| **Gateway dispatcher** | Leases queued messages to a specific device; tracks lease expiry and redelivery |
| **Gateway API** | The device-facing HTTPS surface — [`SMS_GATEWAY_API_CONTRACT.md`](SMS_GATEWAY_API_CONTRACT.md) |
| **Device registry** | Device identity, SIM identity, brand/business assignment, status, token state |
| **Health monitor** | Heartbeat freshness, offline detection, battery/balance/signal thresholds, alerting |
| **Inbound ingest** | Validates, deduplicates, and hands to the inbound pipeline ([`INBOUND_SMS.md`](INBOUND_SMS.md)) |
| **Audit writer** | Append-only records for every dispatch, delivery, inbound and device event |

### 4.2 Device side

| Component | Responsibility |
| --- | --- |
| **Auth/token store** | Device credentials in Android Keystore-backed storage |
| **Local outbound queue** | Persistent (SQLite/Room). Survives app kill, reboot and network loss |
| **Sender worker** | Sends via Android telephony; enforces local pacing; records per-message outcome |
| **Dedup ledger** | Records every `message_id` seen, so a redelivered instruction is never sent twice |
| **Inbound receiver** | Captures incoming SMS, reassembles multipart, queues for upload |
| **DLR receiver** | Captures sent/delivered callbacks where the platform and carrier provide them |
| **Heartbeat worker** | Periodic device health report |
| **Local audit log** | Ring-buffered local record for diagnosing what the device actually did |

**The device holds no business logic.** It does not render templates, evaluate
suppression, choose recipients, or decide what to send. It is a transport that
executes explicit, already-authorised instructions. Every policy decision stays
in the cloud, where it is testable and auditable.

---

## 5. Outbound message flow

```
 automation/staff/AI
        │
        ▼
 ┌─────────────────────────────────────────────────────────────────┐
 │ SEND PIPELINE  (unchanged — no bypass exists, including for AI) │
 │  suppression → consent → caps → quiet hours → dedup → render    │
 │  → segment/cost calc → channel selection → GATE SMS_ALLOW_SEND  │
 └───────────────┬─────────────────────────────────────────────────┘
                 │  gate closed → OUTBOX only, nothing leaves
                 ▼  gate open
 ┌─────────────────────────────────────────────────────────────────┐
 │ OUTBOUND QUEUE   status=QUEUED                                  │
 │  message_id (platform-generated) · idempotency_key · device_id  │
 │  · order_id · to_phone · body · segments · expires_at           │
 └───────────────┬─────────────────────────────────────────────────┘
                 ▼
 ┌─────────────────────────────────────────────────────────────────┐
 │ DISPATCHER — leases to a device   status=LEASED                 │
 │  lease_expires_at set; a lapsed lease returns the message to    │
 │  QUEUED for redelivery (at-least-once)                          │
 └───────────────┬─────────────────────────────────────────────────┘
                 ▼  device pulls
 ┌─────────────────────────────────────────────────────────────────┐
 │ DEVICE  → dedup ledger check on message_id                      │
 │   already seen → re-ACK, DO NOT SEND  (exactly-once effect)     │
 │   new → persist to local queue → ACK receipt                    │
 └───────────────┬─────────────────────────────────────────────────┘
                 ▼
 ┌─────────────────────────────────────────────────────────────────┐
 │ SENDER WORKER → Android telephony → SIM → carrier               │
 │   local pacing applied (§11)                                    │
 │   outcome: SENT | FAILED(reason) | RETRY                        │
 └───────────────┬─────────────────────────────────────────────────┘
                 ▼  status report uploaded
 ┌─────────────────────────────────────────────────────────────────┐
 │ CLOUD  status=SENT|FAILED · SMSLogs updated · risk signal on    │
 │ permanent failure (INVALID_PHONE) · audit appended              │
 └─────────────────────────────────────────────────────────────────┘
```

### 5.1 Duplicate-send prevention — the property that matters most

At-least-once delivery of *instructions*, exactly-once *effect*. Three
independent guards, because a duplicate SMS to a real customer cannot be undone:

1. **Cloud dedup** — `(order_id, template_category, lifecycle_state)` never
   enqueues twice (`CLAUDE.md` §7.5).
2. **Lease + idempotency key** — a redelivered lease carries the same
   `message_id`.
3. **Device dedup ledger** — the device records every `message_id` it has
   accepted and refuses to send a repeat, **re-acknowledging instead**. The
   ledger is persistent and survives reboot.

Guard 3 is the one that saves the system when the network fails *after* a send
but *before* the acknowledgement lands. Without it, every ACK timeout would
double-message a customer.

### 5.2 Why cloud→device is pull, not push

The device is behind carrier NAT with no stable address and no inbound
reachability. **The device initiates every connection.** Options: simple
polling, long-polling, or a persistent WebSocket, in ascending order of
complexity and battery cost.

**MVP recommendation: adaptive polling** — a short interval when the queue was
recently non-empty, backing off when idle. It is the simplest thing that
survives Doze, network changes, and app restarts, and it needs no persistent
connection. Push (FCM) as a wake hint is a later optimisation, and must never be
the only path, since FCM delivery is not guaranteed.

**NEEDS VERIFICATION:** achievable end-to-end latency from enqueue to send under
Doze and battery optimisation on the specific device model. NFR-1 requires the
awareness SMS within 5 minutes of order creation.

---

## 6. Inbound message flow

```
 customer handset → carrier → SMART SIM → Android
        │
        ▼
 ┌─────────────────────────────────────────────────────────────────┐
 │ DEVICE inbound receiver                                          │
 │  capture · reassemble multipart · assign device_message_id       │
 │  · persist locally FIRST · queue for upload                      │
 └───────────────┬─────────────────────────────────────────────────┘
                 ▼  upload, retried until acknowledged
 ┌─────────────────────────────────────────────────────────────────┐
 │ CLOUD gateway API → dedup on (device_id, device_message_id)      │
 │  → InboundMessages (raw, immutable)                              │
 └───────────────┬─────────────────────────────────────────────────┘
                 ▼
 ┌─────────────────────────────────────────────────────────────────┐
 │ INBOUND PIPELINE — unchanged                                     │
 │  normalize → identify customer → identify order → context →      │
 │  deterministic rules → AI if unresolved → action policy →        │
 │  risk update → audit          ([`INBOUND_SMS.md`](INBOUND_SMS.md))│
 └─────────────────────────────────────────────────────────────────┘
```

**The device persists locally before uploading.** If the network is down, the
message waits on the device rather than being lost. Inbound is the platform's
highest-value RTS signal; losing one to a transient outage is not acceptable.

**Address correction must work through this path alone**, with no link involved
(business rule). The inbound catalogue already supports it — entity extraction
captures a proposed address from free text as a *proposal*
([`INBOUND_SMS_INTENT_CATALOG.md`](INBOUND_SMS_INTENT_CATALOG.md) §5.2).

---

## 7. Delivery status flow

Android exposes `sentIntent` and `deliveryIntent` callbacks. What each actually
reports depends on the platform version, the SMS stack, and the carrier.

| Status | Source | Confidence |
| --- | --- | --- |
| `SENT` | Android sent-intent result | Reliable — the handset handed it to the network |
| `SEND_FAILED` | Android sent-intent error | Reliable, with a platform error code |
| `DELIVERED` | Android delivery-intent (carrier delivery report) | **NEEDS VERIFICATION** — depends on carrier support |
| `DELIVERY_UNKNOWN` | No delivery report within a window | Expected to be common |

> **No claim is made about SMART's delivery-report behaviour.** Whether SMART
> returns delivery receipts for prepaid SIMs, and whether Android surfaces them
> per part for multipart messages, must be established by test on the real
> device and SIM (§15, and the verification matrix in the test plan).

**Design consequence.** `DELIVERY_UNKNOWN` must be a **normal, non-alarming
state**, not an error. The `INVALID_PHONE` risk signal
([`RTS_PREVENTION_STRATEGY.md`](RTS_PREVENTION_STRATEGY.md) §5.1) fires on an
explicit *failure*, never on absence of a delivery report — otherwise a carrier
that simply does not send DLRs would mark every customer unreachable and flood
the risk queue.

**Multipart:** each part may report separately. A message is `DELIVERED` only
when all parts are; any part failing makes the message `FAILED`.
**NEEDS VERIFICATION.**

---

## 8. Device registration flow

Registration establishes a device's identity, binds it to a SIM and a business,
and issues credentials. It is deliberately manual and one-time.

```
 ┌────────────────────────────────────────────────────────────────────────────┐
 │ 1. PROVISION  (operator, in the admin console)                             │
 │    Create a device record: label, business/brand, expected MSISDN,         │
 │    purpose. Generate a ONE-TIME ENROLMENT CODE (short TTL, single use).    │
 │    Device status = PENDING_ENROLMENT                                       │
 └───────────────────────────────┬────────────────────────────────────────────┘
                                 ▼
 ┌────────────────────────────────────────────────────────────────────────────┐
 │ 2. ENROL  (on the device, operator present)                                │
 │    Install the app. Enter the cloud base URL + enrolment code.             │
 │    App generates a device keypair; the private key never leaves the        │
 │    device (Keystore-backed).                                               │
 │    POST /v1/devices/enrol { enrolment_code, device_public_key,             │
 │      device_fingerprint, app_version, android_version, sim_identity }      │
 └───────────────────────────────┬────────────────────────────────────────────┘
                                 ▼
 ┌────────────────────────────────────────────────────────────────────────────┐
 │ 3. CLOUD VALIDATES                                                          │
 │    Code valid · unused · unexpired → bind public key to the device record. │
 │    Issue a device credential (see the security model).                     │
 │    Enrolment code is consumed and cannot be reused.                        │
 │    Device status = REGISTERED                                              │
 └───────────────────────────────┬────────────────────────────────────────────┘
                                 ▼
 ┌────────────────────────────────────────────────────────────────────────────┐
 │ 4. SELF-TEST  (before the device may carry live traffic)                   │
 │    Device reports: permissions granted · SIM present · MSISDN as read from │
 │    the device · signal · battery-optimisation exemption · queue empty.     │
 │    Operator sends a TEST SMS TO A STAFF NUMBER and confirms receipt.       │
 │    Device status = ACTIVE only after an operator marks the self-test       │
 │    passed. No automatic promotion.                                         │
 └───────────────────────────────┬────────────────────────────────────────────┘
                                 ▼
 ┌────────────────────────────────────────────────────────────────────────────┐
 │ 5. OPERATING                                                                │
 │    Heartbeats flow. Dispatcher may lease messages to this device.          │
 └────────────────────────────────────────────────────────────────────────────┘
```

### 8.1 Rules

1. **A device is never auto-activated.** An operator confirms the self-test.
2. **Enrolment codes are single-use, short-lived, and rate-limited.**
3. **`sim_identity` is recorded and pinned.** If the reported SIM identity
   changes, the device is **suspended automatically** and an alert raised — a
   swapped SIM means the sender identity customers see has changed, and possibly
   that the device was stolen. **Do not auto-recover from this.**
4. **The MSISDN the device reports is treated as advisory.** Android may not
   expose it reliably (**NEEDS VERIFICATION**); the authoritative sender number
   is what the operator recorded at provisioning, confirmed by the self-test SMS.
5. **Re-enrolment requires a new code** issued by an operator. A device cannot
   re-enrol itself.
6. Revocation is immediate and one-sided: the cloud stops honouring the
   credential; the device discovers this on its next call.

---

## 9. Heartbeat and offline detection

### 9.1 Heartbeat

The device posts a health report on a fixed interval (default **60 s**,
configurable) and additionally on significant state changes (SIM change, network
regained, permission revoked).

Contents are specified in the API contract §7. In summary: device and app
version, uptime, queue depth, last send outcome, battery level and charging
state, network type and signal, SIM presence and identity, permission status,
and — where obtainable — **prepaid balance** (§9.4).

### 9.2 Offline detection

| State | Condition (defaults, configurable) | Response |
| --- | --- | --- |
| `HEALTHY` | Heartbeat within 2× interval, no blocking condition | Normal dispatch |
| `DEGRADED` | Heartbeat late (2–5× interval), or a soft warning (low battery, weak signal, queue backing up) | Continue dispatch; warn |
| `UNHEALTHY` | No heartbeat for >5× interval, or a blocking condition (no SIM, permission revoked, send failures above threshold) | **Stop leasing new messages**; alert |
| `OFFLINE` | No heartbeat beyond the offline threshold (default 15 min) | Stop dispatch; **alert loudly**; leases expire and messages return to the queue |

### 9.3 What must happen when the only device goes offline

This is a total outbound outage and, on a single-device deployment, a total
inbound outage too. The design must not hide it:

1. **Queued messages stay queued.** Nothing is dropped, nothing is silently
   expired within the staleness window.
2. **Time-critical messages are flagged.** An `OUT_FOR_DELIVERY` message that
   cannot be sent has lost most of its value; the intervention queue should
   surface those orders for a phone call instead.
3. **The outage is an operational alert**, not a log line.
4. **Inbound is silently lost only if the SIM cannot receive.** A powered-off
   phone still has messages held by the network and delivered on reconnect —
   **NEEDS VERIFICATION** for retention window and behaviour.

### 9.4 Prepaid balance — a first-class health signal

A prepaid SIM stops sending when the balance runs out, and it does so **without
any application-level error that distinguishes it from other failures**. The
platform must treat balance as a monitored resource:

- Report balance in the heartbeat where it can be obtained.
- **NEEDS VERIFICATION:** whether balance is programmatically readable at all.
  It may require USSD interaction, which is intrusive and may not be automatable.
- **Fallback if it is not readable:** infer from a run of send failures, and
  rely on a scheduled operator check. Record the weakness explicitly rather than
  pretending the system knows.

---

## 10. Failure and recovery scenarios

| # | Failure | Detection | Response | Recovery |
| --- | --- | --- | --- | --- |
| **F1** | Device offline (dead battery, powered off, taken away) | Heartbeat gap | Stop leasing; alert; expire leases | Messages re-queue; resume on reconnect |
| **F2** | Network loss on device | Heartbeat gap; device-side upload failures | Device keeps queueing locally; retries with backoff | Drains on reconnect; dedup ledger prevents repeats |
| **F3** | Cloud unreachable from device | Device-side error | Device holds inbound + status locally; exponential backoff | Uploads on recovery |
| **F4** | ACK lost after a successful send | Cloud sees no confirmation; lease expires | Message redelivered to device | **Device dedup ledger refuses the resend and re-ACKs.** No duplicate SMS |
| **F5** | App killed by the OS | Heartbeat gap; watchdog | Foreground service + restart-on-boot; persistent queue intact | Resumes from local queue |
| **F6** | SIM removed or swapped | `sim_identity` mismatch in heartbeat | **Auto-suspend device**; alert | Operator investigates; explicit re-activation only |
| **F7** | Prepaid balance exhausted | Send failures; balance report if available | Mark `UNHEALTHY`; stop leasing; alert | Top up; operator re-activates |
| **F8** | SMS permission revoked (OS update, user action, restricted-permission reset) | Heartbeat permission status | Mark `UNHEALTHY`; stop leasing; alert | Operator re-grants on device |
| **F9** | Android outgoing-SMS guard tripped (§11.1) | Send failures / user prompt appears | Local pacing should prevent it; alert if seen | Adjust pacing; operator confirms device settings |
| **F10** | Carrier throttles or blocks the number | Sustained failures without platform errors | Mark `UNHEALTHY`; **alert; stop sending** | **Operator contacts SMART. Do not rotate SIMs to route around it** (§12.2) |
| **F11** | Device compromised or stolen | Anomalous behaviour; operator report | **Revoke credential immediately**; suspend device | New device, new enrolment; SIM replaced |
| **F12** | Duplicate inbound upload | Dedup on `(device_id, device_message_id)` | Second copy discarded, recorded as duplicate | — |
| **F13** | Clock skew on device | Timestamp divergence from server | Server timestamp is authoritative for ordering; device time recorded as reported | Alert on large skew |
| **F14** | Queue backlog beyond staleness window | Queue depth + message age | Expire messages past their staleness window with an audited reason; **surface time-critical ones to staff** | Investigate root cause |
| **F15** | Multipart message partially delivered | Per-part DLRs where available | Mark `FAILED` if any part fails | Retry policy per §5.1 dedup rules |
| **F16** | Cloud outage | External monitoring | Device queues inbound locally; outbound simply does not dispatch | Normal on recovery |

**The theme, consistent with the rest of the platform:** degrade to *"nothing
happened, loudly"*, never to *"something happened, quietly"*. Every row above
either preserves the message or raises an alert, and never silently
double-messages a customer.

---

## 11. Capacity and throughput

> **Every number in this section is unverified.** They are planning inputs, not
> measurements, and each is listed in §15.

### 11.1 Android's own outgoing-SMS guard

Android carries an OS-level anti-abuse guard on outgoing SMS
(`sms_outgoing_check_max_count` / `sms_outgoing_check_interval_ms`), commonly
documented as **~30 messages per 30 minutes**, and **each part of a multipart
message counts separately**. Exceeding it prompts the user to confirm, which on
an unattended gateway device means sending simply stops.

**NEEDS VERIFICATION** — the current default on the specific Android version and
device.

> **A distinction this project must be precise about.** This guard is an
> **Android OS setting on a device we own**, not a carrier control. Adjusting it
> on our own device is device configuration, in the same category as granting
> the app a permission. It is **not** an evasion of carrier anti-spam controls,
> and it must never be described or used as one. **Carrier fair-use limits are
> separate, and are not to be circumvented by any means** (`CLAUDE.md` §3.1.9,
> §12.4). If carrier limits bind, the answer is fewer messages or a commercial
> provider — never a workaround.

### 11.2 Carrier fair use

Earlier research recorded consumer-SIM fair use at roughly **500–2,000 SMS per
day per SIM**, from vendor sources.
**No claim is made about SMART specifically.** **NEEDS VERIFICATION** — and the
honest way to establish it is to ask SMART, not to probe the limit empirically.

### 11.3 What this means in orders per day

Illustrative, using the message plan from
[`INBOUND_SMS.md`](INBOUND_SMS.md) §3.3:

| Message | Segments (est.) |
| --- | --- |
| `ORDER_CONFIRMATION` (awareness — 10 content elements) | 3–5 |
| `COURIER_RECEIVED` | 1–2 |
| `OUT_FOR_DELIVERY` | 1–2 |
| `DELIVERY_FAILED` (when it occurs) | 1–2 |
| `DELIVERED` | 1 |
| **Typical total per order** | **~7–12 segments** |

| Daily segment budget | Orders/day supported |
| --- | --- |
| 500 (low estimate) | **~40–70** |
| 1,000 | ~80–140 |
| 2,000 (high estimate) | **~160–280** |

**Two observations worth acting on.**

1. **The awareness SMS dominates the budget** — it is 3–5 of the ~7–12 segments
   per order. It is also the highest-value message in the system, so the
   correct economy is to trim the *downstream* notifications, not this one.
2. **This ceiling lands close to the Google Sheets migration trigger**
   (~200–300 orders/day, [`DATA_MODEL.md`](DATA_MODEL.md) §8). The MVP
   architecture is therefore internally consistent: **both the data store and
   the SMS transport want replacing at roughly the same volume**, which makes
   that the natural point to graduate the whole MVP rather than patch either
   piece.

### 11.4 Pacing

The device applies local pacing — a configured minimum interval between sends,
plus a rolling window cap — set **below** both the Android guard and the
assumed carrier limit. Pacing is device-side because only the device knows
whether a send actually completed.

**Pacing is a safety mechanism, not a throttle to be tuned upward for
throughput.** If pacing is the bottleneck, the answer is §14.

---

## 12. Multi-device and multi-SIM

### 12.1 Purpose

**Multiple SIMs exist to serve separate businesses and brands** — so that a
customer of Brand A receives messages from, and replies to, Brand A's number.
Secondarily they provide redundancy and capacity within each channel's
permitted limits.

The `ChannelRouterPort` (architecture §10.1) already exists for this, and the
selection inputs change accordingly:

| Routing input | Used? |
| --- | --- |
| **Business / brand of the order** | **Yes — the primary key** |
| Channel purpose (`TRANSACTIONAL` / `SUPPORT`) | Yes |
| Device health and queue depth | Yes |
| Sticky routing — reply returns to the sending number | **Yes — now achievable** |
| *"Which number is not currently blocked"* | **No. This input does not exist** |

### 12.2 The prohibition, restated concretely

**Do not rotate SIMs, devices, or IMEIs to evade carrier filtering, throttling,
or blocking.** If a number is throttled or blocked (F10), the response is to
**stop, alert, and contact the carrier** — never to shift traffic to another SIM
and continue.

This is a design property, not merely a policy: the router has no input
representing block state, so "route around the block" is not expressible.

Every SIM must be registered under RA 11934 to the business
([`PHILIPPINES_SMS_COMPLIANCE.md`](PHILIPPINES_SMS_COMPLIANCE.md) §5.3). A SIM
that cannot be operated in compliance must not be used.

### 12.3 MVP scope

**One device, one SIM.** The registry, routing interface, per-device queues and
per-device health are all built multi-device-capable from the start, so adding
the second device is configuration rather than redesign — but only one is
deployed.

---

## 13. Reference projects

**TextBee** and **sms-gate.app** are used as **technical references only** — for
understanding Android SMS gateway capabilities, permission handling, delivery
callbacks, and the shape of a device/cloud protocol.

- **Neither is a runtime dependency.**
- **Neither is to be added to the build, vendored, or forked without explicit
  written approval from the owner.**
- Any design idea adopted from them is reimplemented in our own code, under our
  own security model.
- Their documentation may inform the **NEEDS VERIFICATION** register, but a
  claim in third-party documentation is not verification — it must still be
  tested on our device and SIM.

---

## 14. Migration path

The gateway is an MVP transport with a defined exit, mirroring the Sheets
migration plan.

**Migrate to a commercial provider when any of these holds:**

1. Sustained volume approaches the throughput ceiling (§11.3) — the first and
   most likely trigger.
2. Pacing delays push awareness-SMS latency past NFR-1 (5 minutes).
3. Device reliability produces recurring outages that operations cannot absorb.
4. Carrier throttling or blocking occurs (F10) and is not resolved with SMART.
5. Multi-brand expansion exceeds what owner-operated devices can reasonably
   support.
6. A branded alphanumeric sender ID becomes commercially necessary for
   recognition or deliverability.

**Why the migration is cheap:** the gateway sits behind `MessageChannelPort`
exactly like every other channel. A provider adapter implements the same
interface. The send pipeline, suppression, consent, caps, dedup, templates,
risk model and inbound pipeline are all **transport-independent** and change not
at all.

**What does change on migration:** the sender identity, and therefore the
two-way property. Moving to an alphanumeric sender ID would re-break inbound and
sticky routing (§2.1), so a migration must keep an inbound-capable number. That
constraint should be part of any future provider selection.

---

## 15. NEEDS VERIFICATION register

Nothing below may be assumed. Each requires testing on the actual device, SIM
and Android version, or a written answer from SMART.

| # | Item | Method | Blocks |
| --- | --- | --- | --- |
| **V1** | Does SMART return SMS delivery reports to the handset for prepaid SIMs? | Device test, real send | DLR-based `INVALID_PHONE` signal |
| **V2** | Does Android surface per-part delivery reports for multipart messages? | Device test | Multipart status logic |
| **V3** | Current value of the Android outgoing-SMS guard on the target device/version | Device inspection | Pacing configuration |
| **V4** | SMART's actual fair-use / anti-spam thresholds for a prepaid SIM | **Ask SMART in writing** | Capacity planning |
| **V5** | Android 15+ hard-restricted `SEND_SMS`/`RECEIVE_SMS` for non-Play-Store installs — exact unlock flow on the target device | Device test | Installation runbook |
| **V6** | Whether the app can hold SMS permissions under Google Play policy, or must be distributed outside Play | Policy review + test | Distribution method |
| **V7** | Behaviour under Doze / App Standby / OEM battery optimisation over a multi-day run | Soak test | NFR-1 latency |
| **V8** | Whether SMS received while the phone is off/offline are delivered on reconnect, and the network retention window | Device test | Inbound loss risk |
| **V9** | Whether prepaid balance is programmatically readable without USSD | Device test | Balance monitoring (§9.4) |
| **V10** | Whether the device can reliably read its own MSISDN | Device test | Sender identity display |
| **V11** | Multipart reassembly reliability for long inbound customer messages | Device test | Inbound classification |
| **V12** | Achievable enqueue→send latency under realistic device conditions | Soak test | NFR-1 |
| **V13** | Dual-SIM behaviour and subscription selection on the target device | Device test | Multi-SIM (§12) |
| **V14** | Whether inbound SMS to the SIM is billed to the customer or reverse-billed | **Ask SMART** | Whether to invite replies |
| **V15** | Behaviour of the Android SMS stack when storage is full or the SMS database is large | Soak test | Long-run reliability |

**Rule:** a `NEEDS VERIFICATION` item may not be quietly resolved by reading
third-party documentation. It is closed by a recorded test result on our own
device, or a written answer from the carrier, with a date.

### 15.1 Two-stage validation *(added 2026-08-23)*

Physical validation runs in two stages. Stage 1 may use **any Philippine SIM —
Globe or DITO is acceptable** — and validates Android, the gateway software and
the handset. Stage 2 uses the **intended SMART SIM** and is the only thing that
can answer a question about SMART.

**A Globe or DITO result never closes a SMART-scoped item**, not even
provisionally. Of the items above, **V1, V2, V4, V8, V9, V10 and V14** are
carrier-scoped; the rest are properties of Android, the handset or our own code
and close in stage 1. Per-item carrier scope, and what a non-SMART run may
close for each, are in
[`ANDROID_GATEWAY_VERIFICATION_REGISTER.md`](ANDROID_GATEWAY_VERIFICATION_REGISTER.md).

Every physical result is stamped with carrier, device make and model, Android
version and build, SIM configuration and test date, under a Run ID in
[`GATEWAY_TEST_ENVIRONMENT_LOG.md`](GATEWAY_TEST_ENVIRONMENT_LOG.md). An item
closed without a Run ID is not closed.
