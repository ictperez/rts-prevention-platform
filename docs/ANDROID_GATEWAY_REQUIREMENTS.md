# Android Gateway Requirements

**RTS Prevention & Customer Communication Platform** — device-side application

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Requirements. No application code exists. No device provisioned. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md). Parent: [`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md) |

---

## 1. Scope

A purpose-built Android application, owned and operated by us, that acts as the
SMS transport between the RTS Prevention cloud application and a SMART prepaid
SIM.

### 1.1 The governing principle

> **The device is a transport, not a decision-maker.**

It does not render templates, evaluate suppression or consent, apply frequency
caps, choose recipients, classify inbound messages, or decide what to send. It
executes explicit, already-authorised instructions and reports what happened.

Every policy decision stays in the cloud, where it is version-controlled,
testable, auditable, and cannot be altered by whoever is holding the phone.

### 1.2 Marking convention

| Tag | Meaning |
| --- | --- |
| **MUST / SHOULD / MAY** | Requirement strength |
| **NEEDS VERIFICATION** | Depends on Android or carrier behaviour that has **not** been tested. May not be assumed to work |

---

## 2. Capability requirements

The fifteen capabilities required of the gateway, as numbered requirements.

### AG-1 Outbound SMS through the physical SIM

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-1.1 | Send SMS through the device's own SIM using Android telephony APIs | MUST |
| AG-1.2 | Support multipart (concatenated) messages, sent as a single logical message | MUST |
| AG-1.3 | Report a per-message outcome: `SENT`, `SEND_FAILED` with a platform error code, or `RETRY` | MUST |
| AG-1.4 | Apply local pacing below both the Android guard and the assumed carrier limit | MUST |
| AG-1.5 | Never originate a message the cloud did not instruct | MUST |
| AG-1.6 | Never modify message content — send exactly the rendered body received | MUST |
| AG-1.7 | Select the SIM subscription explicitly on multi-SIM devices | SHOULD — **NEEDS VERIFICATION** (V13) |

> **AG-1.5 and AG-1.6 are safety requirements.** The device is the last point
> before a real customer's handset. If it can invent or alter a message, every
> control in the cloud send pipeline becomes advisory.

### AG-2 Inbound SMS from customers

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-2.1 | Receive SMS addressed to the SIM | MUST |
| AG-2.2 | Reassemble multipart inbound messages before upload | MUST — **NEEDS VERIFICATION** (V11) |
| AG-2.3 | **Persist locally before attempting upload** | MUST |
| AG-2.4 | Assign a stable `device_message_id` for deduplication | MUST |
| AG-2.5 | Capture sender number, body, and device-observed timestamp | MUST |
| AG-2.6 | Retry upload until acknowledged, with backoff | MUST |
| AG-2.7 | Never alter, translate, or truncate inbound content | MUST |
| AG-2.8 | Capture messages received while offline, on reconnect | SHOULD — **NEEDS VERIFICATION** (V8) |

> **AG-2.3 exists because inbound is the platform's highest-value RTS signal.**
> A `DID_NOT_ORDER` reply lost to a transient network failure costs a parcel.

### AG-3 Delivery status

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-3.1 | Register sent-intent callbacks and report the result | MUST |
| AG-3.2 | Register delivery-intent callbacks and report delivery where the platform and carrier provide them | MUST — **NEEDS VERIFICATION** (V1) |
| AG-3.3 | Report `DELIVERY_UNKNOWN` after a configured window with no report — **as a normal state, not an error** | MUST |
| AG-3.4 | For multipart, aggregate per-part results: delivered only if all parts delivered; failed if any part failed | MUST — **NEEDS VERIFICATION** (V2) |
| AG-3.5 | Include the platform error code and a human-readable reason on failure | MUST |

> **AG-3.3 matters more than it looks.** If absence of a delivery report were
> treated as failure, a carrier that simply does not send DLRs would mark every
> customer unreachable and flood the risk model with false `INVALID_PHONE`
> signals.

### AG-4 Message IDs and order correlation

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-4.1 | Carry the cloud-issued `message_id` unchanged through send, status and audit | MUST |
| AG-4.2 | Carry the `correlation_id` unchanged | MUST |
| AG-4.3 | Include both in every status report | MUST |
| AG-4.4 | **Not store `order_id`, customer name, or any order data beyond what is needed to send** | MUST |

> **AG-4.4 is data minimization at the edge.** The device is a phone that can be
> lost or stolen. It needs a destination number and a body; it does not need the
> order book. Correlation to an order happens in the cloud, by `message_id`.

### AG-5 Persistent outbound queue

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-5.1 | Persist accepted messages to durable local storage before acknowledging receipt | MUST |
| AG-5.2 | Survive app kill, crash, and device reboot | MUST |
| AG-5.3 | Preserve order of dispatch within a device | SHOULD |
| AG-5.4 | Expose queue depth and oldest-message age in the heartbeat | MUST |
| AG-5.5 | Honour a per-message `expires_at`; expire rather than send a stale message, and report the expiry | MUST |
| AG-5.6 | Bound queue size; refuse new work and report backpressure when full | MUST |

> **AG-5.5 prevents a specific harm.** A device offline for six hours must not
> wake up and send a batch of "your parcel is out for delivery today" messages
> for deliveries that already failed. Stale operational messages are worse than
> no message.

### AG-6 Retry handling

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-6.1 | Retry transient send failures with exponential backoff and jitter | MUST |
| AG-6.2 | Distinguish transient failures from permanent ones; **never retry a permanent failure** | MUST |
| AG-6.3 | Cap retry attempts; report exhaustion as a permanent failure | MUST |
| AG-6.4 | Retry uploads (inbound, status, heartbeat) independently of send retries | MUST |
| AG-6.5 | **Never retry a send that may already have reached the network** without consulting the dedup ledger | MUST |

> **AG-6.5 is the hard one.** If a send times out at the platform layer, it may
> or may not have gone out. The dedup ledger (AG-7) is what makes the decision
> safe: a message already marked as attempted is not re-attempted blindly; it
> is reported for cloud-side resolution.

### AG-7 Duplicate-send prevention

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-7.1 | Maintain a **persistent** ledger of every `message_id` accepted | MUST |
| AG-7.2 | On receiving a `message_id` already in the ledger, **re-acknowledge without sending** | MUST |
| AG-7.3 | Survive reboot and app reinstall-with-data-restore | MUST |
| AG-7.4 | Retain entries for a configured window well beyond the maximum lease/redelivery period | MUST |
| AG-7.5 | Record every dedup hit in the local audit log and report the count in the heartbeat | MUST |

> **This is the single most important correctness property in the device app.**
> Cloud-side dedup and leasing cover most cases, but the window between "SMS
> handed to the network" and "acknowledgement received by cloud" is only
> protected here. A duplicate SMS to a real customer cannot be recalled.

### AG-8 Heartbeat

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-8.1 | Post a heartbeat on a configured interval (default 60 s) | MUST |
| AG-8.2 | Post an immediate heartbeat on significant state change (SIM change, permission loss, network regained) | MUST |
| AG-8.3 | Report the full health payload in the API contract §7 | MUST |
| AG-8.4 | Continue attempting heartbeats while unhealthy — **an unhealthy device must still report** | MUST |
| AG-8.5 | Report prepaid balance where obtainable | SHOULD — **NEEDS VERIFICATION** (V9) |

### AG-9 Offline detection

Detection is a **cloud** responsibility (architecture §9.2); the device's
obligations are:

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-9.1 | Detect its own loss of connectivity and stop assuming instructions are current | MUST |
| AG-9.2 | Continue receiving inbound SMS and queueing locally while offline | MUST |
| AG-9.3 | On reconnect, upload backlog before requesting new work | MUST |
| AG-9.4 | Report an offline duration in the first heartbeat after reconnection | SHOULD |

### AG-10 Secure cloud-to-device authentication

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-10.1 | Authenticate every request with a device credential | MUST |
| AG-10.2 | Generate a device keypair on-device; **the private key never leaves the device** | MUST |
| AG-10.3 | Store credentials in Android Keystore-backed storage | MUST |
| AG-10.4 | Never log, display, or export credentials | MUST |
| AG-10.5 | Support rotation without reinstalling | MUST |
| AG-10.6 | Stop operating and require re-enrolment when the credential is revoked | MUST |
| AG-10.7 | **Accept no unauthenticated instruction from any source**, including local intents | MUST |

Full model: [`SMS_GATEWAY_SECURITY_MODEL.md`](SMS_GATEWAY_SECURITY_MODEL.md).

### AG-11 TLS communication

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-11.1 | All cloud communication over HTTPS with certificate validation | MUST |
| AG-11.2 | **Never disable certificate validation**, in any build variant | MUST |
| AG-11.3 | Reject cleartext HTTP by network security configuration | MUST |
| AG-11.4 | Pin the server certificate or public key | SHOULD — with a documented rotation procedure |
| AG-11.5 | Fail closed on TLS error — queue and retry, never fall back to an insecure channel | MUST |

### AG-12 Device registration

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-12.1 | Enrol using a single-use, short-lived operator-issued code | MUST |
| AG-12.2 | Report device fingerprint, app version, Android version and SIM identity at enrolment | MUST |
| AG-12.3 | Refuse to operate until enrolment completes and the operator marks the self-test passed | MUST |
| AG-12.4 | Run and report a self-test: permissions, SIM presence, signal, battery-optimisation exemption, queue state | MUST |
| AG-12.5 | Require a new operator-issued code to re-enrol | MUST |

### AG-13 SIM and gateway identity

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-13.1 | Report a stable SIM identity in enrolment and every heartbeat | MUST |
| AG-13.2 | Detect SIM change and report it immediately | MUST |
| AG-13.3 | **Stop sending on detecting a SIM change** until the cloud re-activates the device | MUST |
| AG-13.4 | Report the device's own MSISDN where readable, as **advisory only** | SHOULD — **NEEDS VERIFICATION** (V10) |
| AG-13.5 | Report device fingerprint and app version in every heartbeat | MUST |
| AG-13.6 | Report the SIM's carrier (`sim_operator_name`, `sim_operator_numeric`) in every heartbeat as **diagnostic metadata only** — never a routing, pacing or failover input; `null`/UNKNOWN when unreadable or malformed; **no MSISDN, and no additional permission** | MUST |

> **AG-13.6 exists for evidence integrity, not for operations.** Physical
> validation runs on a non-SMART SIM first (Globe or DITO) and on the SMART SIM
> second; a result from one network closes nothing scoped to the other. Having
> the device state which network it was on turns carrier attribution from
> something a tester remembers into something the record contains. It grants
> the platform no new capability: the router still has no input representing
> carrier state.

> **AG-13.3 is deliberately aggressive.** A changed SIM means the number
> customers see has changed — replies would go to a stranger, and sticky routing
> would silently break. It may also mean the device was stolen. Stopping and
> alerting is correct; auto-recovery is not.

### AG-14 Audit logging

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-14.1 | Maintain a local append-only log of every send, status, inbound, dedup hit, auth event and error | MUST |
| AG-14.2 | Include `message_id` and `correlation_id` in every entry | MUST |
| AG-14.3 | **Mask phone numbers** (`+63••••••1234`) and never log message bodies in plain text beyond a configured retention | MUST |
| AG-14.4 | Never log credentials or tokens | MUST |
| AG-14.5 | Bound the local log (ring buffer) and support operator export for diagnosis | MUST |
| AG-14.6 | Treat the cloud audit trail as authoritative; the local log is for diagnosis | MUST |

### AG-15 Future multi-device and multi-SIM

| ID | Requirement | Strength |
| --- | --- | --- |
| AG-15.1 | Identify itself uniquely so multiple devices can operate against one cloud | MUST |
| AG-15.2 | Accept only work leased to its own `device_id` | MUST |
| AG-15.3 | Carry a business/brand assignment from the device registry | MUST |
| AG-15.4 | Support explicit SIM subscription selection on dual-SIM hardware | SHOULD — **NEEDS VERIFICATION** (V13) |
| AG-15.5 | **Provide no mechanism to rotate SIMs, IMEIs or identities to evade carrier controls** | MUST |

> **AG-15.5 is a prohibition on a capability, not merely on a behaviour.** The
> feature must not exist. Reference gateway products ship IMEI/SIM rotation as a
> selling point; ours does not implement it
> (`CLAUDE.md` §3.1.9, §12.4).

---

## 3. Android platform constraints

Every item here is **NEEDS VERIFICATION** on the actual target device, Android
version and SIM. Third-party documentation is a starting point, not a
verification.

| # | Constraint | Impact | Ref |
| --- | --- | --- | --- |
| **C1** | **Android 15+ reclassified `SEND_SMS`/`RECEIVE_SMS` as hard-restricted for apps not installed from the Play Store.** The user must deliberately unlock restricted settings | The install runbook must include the unlock steps; a permission reset after an OS update silently stops the gateway | V5 |
| **C2** | Google Play restricts SMS permission groups to default handlers and narrow exceptions | The app will likely be **distributed outside Play** (internal/sideload), which triggers C1 | V6 |
| **C3** | Android's outgoing-SMS guard (~30 per 30 min by default; **each multipart part counts separately**) | Directly caps throughput; pacing must stay below it | V3 |
| **C4** | Doze, App Standby and OEM battery optimisation can suspend background work | Latency and heartbeat gaps; needs a foreground service and an optimisation exemption | V7 |
| **C5** | Background execution limits (Android 8+) require a foreground service with a persistent notification | The device shows a permanent notification — expected, and an operational detail for whoever holds the phone | V7 |
| **C6** | Delivery reports depend on carrier support | `DELIVERED` may never arrive | V1, V2 |
| **C7** | Reading the device's own MSISDN is unreliable across devices and carriers | Sender number is authoritative from the registry, not the device | V10 |
| **C8** | Multipart inbound reassembly behaviour varies | Long customer messages may arrive split | V11 |
| **C9** | Prepaid balance is typically only available via USSD | Balance monitoring may not be automatable | V9 |
| **C10** | The OS may kill or restrict an app after prolonged background operation | Watchdog, restart-on-boot, and monitoring required | V7, V15 |

**None of these are reasons not to proceed.** They are reasons to verify before
building, and to write the operational runbook as carefully as the code.

---

## 4. Device and environment requirements

| # | Requirement | Rationale |
| --- | --- | --- |
| D1 | A dedicated device used for nothing else | Reduces OS pressure to kill the app; avoids someone using the phone |
| D2 | Continuous mains power | Battery is the commonest cause of gateway outage |
| D3 | Battery-optimisation exemption granted to the app | C4 |
| D4 | Automatic OS updates disabled or scheduled | An update can revoke permissions (C1) and reboot the device unattended |
| D5 | Stable Wi-Fi, with mobile data as fallback | Cloud connectivity independent of the SIM's SMS function |
| D6 | Physically secured — locked location, screen lock enabled | The device holds credentials and can send as the business |
| D7 | Adequate free storage; SMS database monitored | C10, V15 |
| D8 | SIM registered under RA 11934 to the business | Legal requirement |
| D9 | Prepaid balance monitored with a top-up procedure | Balance exhaustion is a silent total outage |
| D10 | A spare provisioned device available | Single point of failure |
| D11 | Device time synchronised to network time | Ordering and audit correlation |

---

## 5. Non-functional requirements

| ID | Requirement | Target | Note |
| --- | --- | --- | --- |
| AGN-1 | Enqueue → SMS handed to network | < 60 s under normal conditions | Supports NFR-1 (awareness SMS < 5 min). **NEEDS VERIFICATION** (V12) |
| AGN-2 | Inbound received → uploaded to cloud | < 60 s when online | Supports NFR-3 |
| AGN-3 | Heartbeat interval | 60 s default, configurable | — |
| AGN-4 | Continuous operation without manual intervention | ≥ 7 days | Soak test |
| AGN-5 | Zero message loss across app kill, crash and reboot | Absolute | AG-5.2 |
| AGN-6 | Zero duplicate sends | Absolute | AG-7 |
| AGN-7 | Recovery after connectivity restoration | Automatic, no operator action | — |
| AGN-8 | Local storage footprint | Bounded and configurable | AG-14.5 |

---

## 6. Explicitly out of scope for the device

| Not on the device | Where it lives |
| --- | --- |
| Template rendering | Cloud send pipeline |
| Suppression, consent, frequency caps, quiet hours | Cloud send pipeline |
| Recipient selection | Cloud automation |
| Inbound classification | Cloud inbound pipeline |
| Risk scoring | Cloud domain core |
| Order data of any kind | Cloud |
| Any AI | Cloud, tool-mediated |
| A user interface beyond status and diagnostics | — |
| Reading the device owner's personal SMS beyond the gateway's purpose | — |
| Contact list access | — |
| SIM/IMEI rotation or any anti-detection feature | **Nowhere. Prohibited** |

> **The last two rows are privacy and compliance boundaries, not omissions.**
> The app must request the narrowest permission set that lets it do its job, and
> must not read data it has no defined use for.

---

## 7. Operational runbook requirements

The gateway is a physical thing in a room, and a document is required for the
people responsible for it. It must cover, at minimum:

1. Installation, including the **Android 15+ restricted-permission unlock** (C1).
2. Enrolment: obtaining a code, enrolling, running the self-test.
3. Required device settings: battery optimisation, updates, power, storage.
4. What the persistent notification means and why it must not be dismissed.
5. Prepaid top-up procedure and balance-check cadence.
6. What to do on each alert: offline, unhealthy, SIM change, send failures,
   carrier throttling.
7. **What to do if the carrier throttles or blocks the number — contact SMART.
   Explicitly: do not swap SIMs to keep sending.**
8. Device loss or theft: immediate credential revocation.
9. Spare device activation.
10. Escalation contacts.
