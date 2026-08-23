# SMS Gateway Security Model

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Design. No implementation, no device provisioned, no credentials issued. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md) §19. Parent: [`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md) |

---

## 1. What is being protected

| Asset | Why it matters |
| --- | --- |
| **The ability to send SMS as the business** | An attacker with this can phish the customer base from a number customers have been taught to trust |
| **Inbound customer messages** | Contain names, addresses, phone numbers, and order details |
| **The device credential** | Grants the above |
| **The SIM** | Physical possession is sending capability, independent of the app |
| **Customer PII in transit** | Names, addresses, COD amounts |
| **The audit trail** | Evidence for disputes and compliance |

**The asset that changes the threat model** is the first one. Unlike a cloud
service, part of this system is a phone in a room that someone can pick up. The
security model must assume physical access is possible.

---

## 2. Threat model

| # | Threat | Likelihood | Impact | Control |
| --- | --- | --- | --- | --- |
| **T1** | Device stolen or lost | Medium | **High** — sending as the business | Revocation (§5), device lock, Keystore-bound key, no order data on device |
| **T2** | SIM removed and used elsewhere | Medium | High — messages appear to come from the business number | SIM-change detection auto-suspends (§6); carrier SIM block |
| **T3** | Credential extracted from the device | Low–Medium | High | Hardware-backed Keystore; non-exportable key; short-lived tokens |
| **T4** | Attacker impersonates the cloud to the device | Low | High — could inject messages | TLS validation, certificate pinning, bounded `commands` enum |
| **T5** | Attacker impersonates the device to the cloud | Low | Medium — false inbound, false status | Proof-of-possession auth; cloud-side validation |
| **T6** | Malicious app on the device reads SMS | Low (dedicated device) | Medium | Dedicated device (D1); no sideloaded apps; screen lock |
| **T7** | Enrolment code intercepted | Low | High — attacker enrols their own device | Single-use, short TTL, rate-limited, operator-present enrolment |
| **T8** | Replay of a captured request | Low | Medium — duplicate SMS | Idempotency keys, nonces, dedup ledger |
| **T9** | Compromised cloud sends unauthorised messages | Low | **Critical** | Send pipeline gates; audit; the device cannot originate |
| **T10** | Insider misuse of the console | Medium | High | RBAC, approval separation, audited access |
| **T11** | Prompt injection via inbound SMS reaching AI tools | **Medium — expected** | High | Content passed as data; tool broker authorizes outside the model (`CLAUDE.md` §18.6) |
| **T12** | Physical shoulder-access to an unlocked device | Medium | Medium | Screen lock, locked location, no message content in the UI beyond diagnostics |
| **T13** | Man-in-the-middle on device Wi-Fi | Low–Medium | High | TLS + pinning; cleartext refused |
| **T14** | Exfiltration via local audit log | Low | Medium | Masked numbers, bounded retention, no credentials logged |

> **T11 is not hypothetical.** Customers can and will send text containing
> instruction-like content. The control is architectural: the model never holds
> authority, so no instruction inside a message can widen scope.

---

## 3. Device identity and authentication

### 3.1 Design

**Proof-of-possession of a non-exportable device key, exchanged for short-lived
access tokens.**

```
  ENROLMENT   operator-issued single-use code
              device generates an Ed25519 keypair in Android Keystore
              private key is NON-EXPORTABLE and never leaves the device
              cloud binds the public key to the device record

  TOKEN       device requests a nonce → signs it → receives an access token
              default TTL 60 minutes

  REQUESTS    Bearer access token over TLS

  REVOCATION  cloud marks the public key revoked
              next token grant fails; existing token expires within its TTL
```

### 3.2 Why not a long-lived API key

A static bearer token on a phone is a credential that (a) must be transmitted at
enrolment, (b) sits at rest in app storage, (c) is replayable indefinitely if
extracted, and (d) cannot be revoked faster than it can be copied.

A Keystore-bound keypair means **extracting the app's storage does not yield a
usable credential** — the private key is held by hardware and cannot be exported
even by an attacker with the device unlocked. That is the difference between
losing a phone and losing the ability to message the customer base.

**NEEDS VERIFICATION:** hardware-backed Keystore availability and attestation on
the specific device model. A device without hardware backing still works, at
reduced assurance — and that reduction must be recorded, not assumed away.

### 3.3 Token rules

| Rule | Detail |
| --- | --- |
| TTL | Short (default 60 min), configurable |
| Storage | Memory-preferred; encrypted storage if persisted across restart |
| Logging | **Never logged, displayed, or exported** |
| Scope | One device only. Bound to `device_id` |
| Rotation | Automatic before expiry; `ROTATE_CREDENTIAL` command forces re-key |
| Revocation | Immediate cloud-side; device discovers on next call and stops |
| Failure | `403` → **stop all operation**, continue heartbeats only |

---

## 4. Transport security

| # | Requirement |
| --- | --- |
| S-1 | **HTTPS only.** Cleartext refused by Android network security configuration |
| S-2 | Full certificate chain validation. **Never disabled, in any build variant** |
| S-3 | Certificate or public-key pinning, with a documented rotation procedure and a backup pin |
| S-4 | TLS failure fails closed — queue and retry; **never fall back to an insecure channel** |
| S-5 | No customer PII in URLs, query strings, or headers — bodies only |
| S-6 | Request/response bodies never written to device logs |

> **S-3 carries an operational hazard worth naming:** a pinned certificate that
> expires without a device update bricks the gateway. The rotation procedure and
> backup pin are part of the control, not an optional extra.

---

## 5. Device lifecycle and revocation

| Transition | Trigger | Effect |
| --- | --- | --- |
| → `REGISTERED` | Successful enrolment | May authenticate; **may not send** |
| → `ACTIVE` | **Operator** confirms self-test | May receive leases and send |
| → `DEGRADED` | Soft health warning | Continues; alert raised |
| → `UNHEALTHY` | Blocking condition | **Leasing stops**; alert |
| → `OFFLINE` | Heartbeat gap beyond threshold | Leasing stops; leases expire; alert |
| → `SUSPENDED` | SIM change, anomaly, or operator action | **All operation stops.** Operator re-activation only |
| → `REVOKED` | Loss, theft, decommission | **Permanent.** Key revoked; re-enrolment requires a new code |

### 5.1 Revocation procedure (device lost or stolen)

1. Mark the device `REVOKED` in the console — **first action, before anything
   else.** The next token grant fails.
2. Contact SMART to block or replace the SIM. **The SIM is a sending capability
   independent of the app**; revoking the credential alone does not stop someone
   sending from the handset's messaging app.
3. Re-queue any messages leased to that device.
4. Activate the spare device (D10).
5. Record the incident; treat any customer data on the device as exposed.

> **Step 2 is the one that is easy to forget and the one that matters most.**
> The threat is not only "an attacker uses our gateway app" — it is "an attacker
> holds a SIM that customers have been taught to trust."

---

### 5b. Certificate pinning - where it is enforced

Pinning runs in **two layers by design**, and exactly one of them is active
today:

| Layer | Mechanism | State |
| --- | --- | --- |
| Application | OkHttp `CertificatePinner`, pins from `res/values/config.xml`, gated on `BuildConfig.PIN_CERTIFICATES` | **Active** - off in debug, on in release |
| Platform | `<pin-set>` in `res/xml/network_security_config.xml` | **Commented out until real pins exist** |

The platform layer is stronger in reach - it covers every HTTP stack in the
process, not just OkHttp - but Android's XML cannot express "not configured
yet": a `<pin>` must be valid base64 decoding to 32 bytes, and it is decoded
while the config is parsed, before any application code runs. Placeholder pins
there crashed the first device build outright. The application layer can
represent "unconfigured" as a blank string, so it carries pinning until real
pins are provisioned; then both layers are enabled together.

Regardless of layer, and in every variant: **cleartext is refused, only the
system CA store is trusted** (so a user-installed CA cannot intercept gateway
traffic), and there is no debug override for either. Two pins are always
required - current plus an already-provisioned backup - because a single pin is
a fleet-wide single point of failure, and a pinned certificate that expires
without a device update bricks the gateway.

**A release build with blank pins ships unpinned.** TLS validation still
applies in full, but any system-trusted CA would be accepted. Filling both pins
and re-enabling the platform layer is a release prerequisite, recorded at the
top of `config.xml`.

## 6. SIM and sender identity integrity

| Control | Detail |
| --- | --- |
| SIM identity recorded at enrolment | Stored as a **hash**, not the raw identifier |
| Reported in every heartbeat | Mismatch detected within one interval |
| **Mismatch → automatic suspension** | No sending until an operator re-activates |
| MSISDN | Registry value is authoritative; device-reported is advisory (V10) |
| Carrier attribution | `sim_operator_name` / `sim_operator_numeric` in every heartbeat — **network identity, never subscriber identity**. Sanitized and length-bounded at the device; a name containing a digit run of 7+ is rejected rather than reported, so an MSISDN cannot arrive by this route. Needs no additional permission. Diagnostic only (contract §7.1) |
| RA 11934 registration | Every SIM registered to the business, recorded in `CommunicationChannels.sim_registration_status` |

**No auto-recovery from a SIM change.** A changed SIM means customers now see a
different sender, replies route to a stranger, and sticky routing is silently
broken — and it may indicate theft. Requiring a human to look is correct.

---

## 7. Abuse prevention and safety interlocks

The gateway is the last hop before a real handset. These are the controls that
ensure it cannot become an independent sending capability.

| # | Interlock |
| --- | --- |
| **A-1** | **The device cannot originate a message.** Every send traces to a leased `message_id` that passed the full cloud send pipeline |
| **A-2** | **`SMS_ALLOW_SEND` is enforced in the cloud, upstream of the queue.** With the gate closed, nothing is ever enqueued, so there is nothing for the device to send |
| **A-3** | **`commands` is a bounded enum** carrying no content. A compromised cloud response cannot cause a send |
| **A-4** | Suppression and consent are checked in the send pipeline and **cannot be bypassed by the gateway path** — including for AI-originated messages (`CLAUDE.md` §18.4.6) |
| **A-5** | Local pacing is a **safety limit**, configured below the Android guard and assumed carrier limits — not a throughput control to tune upward |
| **A-6** | **No SIM/IMEI rotation or anti-detection capability exists** in the app. The feature is absent, not merely unused |
| **A-7** | The router has **no input representing carrier block state**, so "route around a block" is not expressible (architecture §12.2) |
| **A-8** | Rate limits per device enforced cloud-side as well as device-side |
| **A-9** | Anomalous patterns — send-rate spikes, unexpected destinations, dedup-hit spikes — raise security events |

> **A-2 deserves emphasis.** The safety gate is not on the device. A tampered or
> replaced gateway app cannot open it, because the gate is evaluated before a
> message is ever queued. The worst a compromised device can do is fail to send
> what it was given, or send it twice — the latter being what the dedup ledger
> prevents.

---

## 8. Data protection

### 8.1 On the device

| Rule | Detail |
| --- | --- |
| **Minimize** | Destination number and rendered body only. **No `order_id`, no customer record, no order data** (AG-4.4) |
| Message bodies | Retained only as long as needed to send and confirm; then purged on a configured schedule |
| Inbound bodies | Retained only until upload is acknowledged, then purged |
| Local audit log | **Phone numbers masked** (`+63••••••1234`); bounded ring buffer; no credentials |
| At rest | Android app-private storage; encrypted where the platform provides it |
| Export | Operator-initiated diagnostic export only, masked |

**Why minimization matters more here than elsewhere:** the device is the one
component that can be physically stolen. Every field it does not hold is a field
that cannot be lost with it.

### 8.2 In the cloud

Unchanged from `CLAUDE.md` §19: PII masking in logs by default, append-only
audit covering access as well as change, RBAC with least privilege, and
retention per dataset.

### 8.3 Compliance interaction

| Item | Effect of this decision |
| --- | --- |
| **RA 11934 SIM registration** | **Applies directly and is now central.** Every SIM registered to the business |
| Alphanumeric sender-ID registration | **No longer applicable** — no sender ID is used |
| NTC MC 03-03-2005 (opt-in, opt-out, quiet hours) | Unchanged; enforced in the cloud send pipeline |
| Data Privacy Act | Unchanged, plus the device becomes an additional location where personal data is processed — **it must appear in the processing inventory** |
| Data processor agreements | **Simplified** — no third-party SMS provider processes customer data in the MVP |

> **The last row is a genuine compliance benefit** of owning the transport: no
> aggregator holds customer messages, so there is one fewer processor
> relationship to paper and audit.

---

## 9. Audit requirements

| Event | Recorded |
| --- | --- |
| Enrolment attempt (success and failure) | Cloud `AuditLogs` |
| Self-test result and operator activation | Cloud, with actor |
| Token grant, refresh, failure | Cloud |
| Every message lease, ack, and status | Cloud `SMSLogs` + audit |
| **Every dedup hit** | Both sides — the evidence a duplicate was prevented |
| Every inbound upload | Cloud `InboundMessages` |
| Heartbeat state changes | Cloud `SystemEvents` |
| SIM change | Cloud `SystemEvents` **at CRITICAL severity** |
| Suspension, revocation, re-activation | Cloud, with actor and reason |
| Permission loss | Cloud `SystemEvents` |
| Security anomalies | Cloud `SystemEvents` + alert |

**The cloud audit trail is authoritative.** The device's local log is a
diagnostic aid, and is treated as untrusted, device-reported input like any
other.

---

## 10. Residual risks — accepted, with reasons

Stated because a security model that lists only its controls is not honest.

| # | Residual risk | Why accepted | Mitigation |
| --- | --- | --- | --- |
| **R1** | Physical possession of the SIM permits sending as the business, outside our app entirely | Inherent to using a real SIM | Physical security; carrier SIM block on loss; monitoring |
| **R2** | A single device is a single point of failure | MVP scope decision | Heartbeat, alerting, spare device, multi-device design ready |
| **R3** | Device-reported data (balance, MSISDN, SIM identity) is trusted to the extent the platform can verify it | No stronger source available on-device | Cross-checks; anomalies alerted; registry authoritative for sender number |
| **R4** | Sideloaded distribution weakens the integrity guarantees Play Store review provides | SMS permission policy likely forecloses Play distribution (V6) | Controlled build and install; device dedicated and locked |
| **R5** | Certificate pinning can brick the fleet on mis-rotation | Accepted for MITM protection | Backup pin; documented rotation; staged rollout |
| **R6** | An operator with console access can send messages | Inherent to the product | RBAC, approval separation, full audit |
| **R7** | Without hardware-backed Keystore, key extraction becomes more feasible | Device-dependent (V-Keystore) | Verify on the target device; record the assurance level actually achieved |

---

## 11. Security requirements summary

| ID | Requirement |
| --- | --- |
| SEC-1 | Device authenticates by proof-of-possession of a non-exportable Keystore-held key |
| SEC-2 | Access tokens are short-lived, never logged, and scoped to one device |
| SEC-3 | All communication over validated TLS; cleartext refused; failure fails closed |
| SEC-4 | Enrolment codes are single-use, short-lived, rate-limited, operator-issued |
| SEC-5 | **A device is never auto-activated** — an operator confirms the self-test |
| SEC-6 | SIM change auto-suspends the device; **no auto-recovery** |
| SEC-7 | Revocation is immediate and includes **contacting the carrier about the SIM** |
| SEC-8 | The device holds no order data — destination and body only |
| SEC-9 | The device cannot originate a message |
| SEC-10 | `commands` cannot carry content and cannot cause a send |
| SEC-11 | Safety gates are enforced in the cloud, upstream of the queue |
| SEC-12 | Phone numbers masked and credentials never logged, on both sides |
| SEC-13 | All device-reported data is validated as untrusted external input |
| SEC-14 | No SIM/IMEI rotation or anti-detection capability exists in the app |
| SEC-15 | Every security-relevant event is written to an append-only audit trail |
