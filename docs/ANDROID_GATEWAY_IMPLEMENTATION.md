# Android Gateway — Implementation, Setup and Test Guide

**RTS Prevention Platform** — MVP SMS transport

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | MVP transport implemented. **No device provisioned, no SIM registered, no SMS sent.** |
| **Code** | [`android-gateway/`](../android-gateway) |
| **Authority** | Implements [`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md), [`ANDROID_GATEWAY_REQUIREMENTS.md`](ANDROID_GATEWAY_REQUIREMENTS.md), [`SMS_GATEWAY_API_CONTRACT.md`](SMS_GATEWAY_API_CONTRACT.md), [`SMS_GATEWAY_SECURITY_MODEL.md`](SMS_GATEWAY_SECURITY_MODEL.md) |

---

## Contents

1. [What was built](#1-what-was-built)
2. [Module layout and why](#2-module-layout-and-why)
3. [Local setup](#3-local-setup)
4. [Development build](#4-development-build)
5. [Installing the APK on a phone](#5-installing-the-apk-on-a-phone)
6. [Permissions](#6-permissions)
7. [Device registration](#7-device-registration)
8. [Outbound and inbound test procedures](#8-outbound-and-inbound-test-procedures)
9. [Running the tests](#9-running-the-tests)
10. [Certificate pin rotation](#10-certificate-pin-rotation)
11. [Troubleshooting](#11-troubleshooting)
12. [Known limitations](#12-known-limitations)
13. [NEEDS VERIFICATION register](#13-needs-verification-register)

---

## 1. What was built

An Android application that is **only an SMS transport gateway**, plus a pure
JVM core containing every correctness-critical decision.

Delivered against the fifteen required capabilities:

| # | Capability | Where |
| --- | --- | --- |
| 1 | Device registration | `SyncCoordinator.enrol`, `DeviceRegistry`, `DiagnosticActivity` |
| 2 | Secure device authentication | `DeviceKeyStore` (Keystore keypair), `AuthState` (core) |
| 3 | Outbound SMS retrieval | `CloudClient.leaseMessages`, `PollWorker` |
| 4 | Outbound SMS sending | `SmsSender`, `SendPipeline`, `SendCoordinator` (core) |
| 5 | Inbound SMS capture | `SmsReceivedReceiver`, `InboundCapture`, `InboundNormalizer` (core) |
| 6 | Delivery-status capture | `SendStatusReceiver`, `DeliveryAggregator` (core) |
| 7 | **Device-side deduplication** | `MessageIntake` + `MessageStore` (core), `OutboxDao.insertIfAbsent` |
| 8 | Persistent local queue/state | Room `outbox` / `inbound_spool` |
| 9 | Message expiry | `MessageIntake`, `SendCoordinator.expireOverdue` |
| 10 | Heartbeat | `HeartbeatWorker`, `SyncCoordinator.heartbeat` |
| 11 | Connectivity monitoring | `PlatformState.networkType`, WorkManager constraints |
| 12 | Permission/status monitoring | `PlatformState.permissions`, `HealthEvaluator` (core) |
| 13 | Device restart recovery | `BootReceiver`, `ShutdownReceiver`, `recoverInterrupted` |
| 14 | Secure logging | `LogStore` + `Redaction` (core) |
| 15 | Diagnostic UI | `DiagnosticActivity` |

### 1.1 What is deliberately absent

No RTS scoring, no customer classification, no Pancake or J&T integration, no
AI, no template logic, no order lifecycle, no cancellation policy, no
address-correction logic, no quiet hours, no consent or campaign logic. **No
customer or order records of any kind.**

The device receives a destination number and a rendered body. It has nowhere to
put an `order_id` — `OutboundMessage` and `OutboxEntry` have no such field, and
`PayloadGuard` rejects any payload that tries to introduce one. Two automated
tests assert this and will fail if someone later adds such a field.

---

## 2. Module layout and why

```
android-gateway/
├── gateway-core/          PURE KOTLIN/JVM — zero Android dependencies
│   ├── contract/          wire types + enums (API contract §10)
│   ├── outbound/          MessageStore, MessageIntake, SendCoordinator,
│   │                      FailureClassifier, Pacer
│   ├── inbound/           InboundNormalizer, InboundSpool
│   ├── delivery/          DeliveryAggregator (incl. DELIVERY_UNKNOWN)
│   ├── auth/              AuthState machine
│   ├── health/            HealthEvaluator
│   ├── guard/             PayloadGuard — the cloud/device boundary
│   └── util/              Clock, Redaction, Ids
└── app/                   ANDROID — adapters only
    ├── data/              Room DAOs implementing core interfaces
    ├── net/               OkHttp + pinning, Keystore, JSON codec
    ├── sms/               SmsManager sender, SMS_RECEIVED + status receivers
    ├── work/              WorkManager workers
    ├── service/           ONE dataSync foreground service
    ├── boot/              boot + shutdown receivers
    ├── platform/          device state, registry, log store
    └── ui/                diagnostic screen
```

**Why the split.** Every rule that must be right — deduplication, expiry, retry
classification, pacing, the state machine, the boundary guard — lives in
`gateway-core` as pure functions with injected time and injected storage. That
makes them exhaustively unit-testable on a plain JVM, with no device, no
emulator and no Android SDK.

It also has a practical consequence worth stating plainly: **the core suite runs
in CI anywhere**, including this build environment, which has no Android SDK. The
`app` module is excluded automatically when no SDK is present (see
`settings.gradle.kts`).

---

## 3. Local setup

**Prerequisites — all versions are exact pins, see
[`gradle/libs.versions.toml`](../android-gateway/gradle/libs.versions.toml)**

| Tool | Pinned version | Note |
| --- | --- | --- |
| JDK | **17 minimum** (21 verified) | AGP 8.7 requires 17+ |
| Gradle | **8.11.1** | Pinned by `./gradlew` — use the wrapper, not a system Gradle |
| Android Gradle Plugin | **8.7.3** | From `maven.google.com` |
| Kotlin | **2.1.0** | KSP pin must match |
| KSP | **2.1.0-1.0.29** | Room annotation processing |
| compileSdk / targetSdk | **35** (Android 15) | Never auto-advanced — see below |
| minSdk | **26** (Android 8.0) | Modern FGS and job-scheduling semantics |
| Build-Tools | **35.0.0** | Matches compileSdk |

> **`targetSdk` is a behavioural contract, not a compatibility badge.** Raising
> it opts the app into new platform behaviour — background limits, permission
> semantics, foreground-service rules. For an unattended gateway a silent
> behavioural change is an outage nobody notices. Upgrade deliberately: change
> the pin, rebuild, re-run the core suite, then **re-run the device checklist**
> before the device carries traffic again.

```bash
git clone <repo>
cd rts-prevention-platform/android-gateway

# Core logic + full test suite. Works with NO Android SDK.
./gradlew :gateway-core:test        # 113 tests
```

To build the APK, point Gradle at an SDK:

```bash
echo "sdk.dir=$HOME/Android/Sdk" > local.properties
# or: export ANDROID_HOME=$HOME/Android/Sdk
```

The `app` module appears in the build only once one of those is present.

---

## 4. Development build

### 4.1 Configure the cloud endpoint

Edit `app/src/main/res/values/config.xml`:

```xml
<string name="cloud_base_url">https://gateway-dev.example.internal</string>
<string name="cloud_pinned_host">gateway-dev.example.internal</string>
<string name="cloud_pin_current"></string>   <!-- blank in dev; see §10 -->
<string name="cloud_pin_backup"></string>
```

**TLS is mandatory in every build.** There is no cleartext variant and no
"disable certificate check" flag — one of the reference projects ships exactly
that and it is deliberately not reproduced here. A development cloud must
present a certificate the device trusts.

Certificate **pinning** is enabled only in release builds
(`PIN_CERTIFICATES` in `app/build.gradle.kts`), so a development server with a
trusted-but-rotating certificate works without pin churn.

### 4.2 Build

```bash
# Install the SDK first:
sdkmanager "platforms;android-35" "build-tools;35.0.0" "platform-tools"
echo "sdk.dir=$HOME/Android/Sdk" > local.properties

./gradlew projects                  # confirm :app is now included
./gradlew :gateway-core:test        # core must pass first
./gradlew :app:assembleDebug
# expected output: app/build/outputs/apk/debug/app-debug.apk
```

> **⚠️ The Android module has never been compiled anywhere.** It could not be
> built in the development environment, where `maven.google.com` and
> `dl.google.com` both return HTTP 403 from the egress proxy. Expect ordinary
> first-build fixes — unresolved imports, Room KSP schema setup, view-binding
> class names. See
> [`ANDROID_GATEWAY_VALIDATION_REPORT.md`](ANDROID_GATEWAY_VALIDATION_REPORT.md)
> §2 for the exact failure and the operator procedure.

---

## 5. Installing the APK on a phone

> **Follow every step. Steps 5 and 6 are the ones that silently break the
> gateway if skipped, and step 6 is specific to Android 15+.**

1. **Use a dedicated phone.** Not someone's daily handset — the OS is far more
   likely to kill a background app on a busy device, and the phone will hold a
   credential that can send as the business.

2. **Insert the SMART SIM**, registered under RA 11934 in the business's name.

3. **Enable developer options and USB debugging**
   Settings → About phone → tap *Build number* seven times.
   Settings → System → Developer options → **USB debugging** on.

4. **Install**
   ```bash
   adb devices          # confirm the device is listed and authorised
   adb install -r app/build/outputs/apk/debug/app-debug.apk
   ```
   Or copy the APK to the phone and open it, allowing installation from that
   source when prompted.

5. **Disable automatic OS and app updates.** An unattended OS update can reboot
   the phone and, on Android 15+, reset the restricted-settings flag (step 6),
   silently stopping all outbound SMS.

6. **Android 15+ — unlock restricted settings. THIS IS MANDATORY FOR
   SIDELOADED APKs.**

   Android 15 treats `SEND_SMS` and `RECEIVE_SMS` as *hard-restricted* for apps
   not installed from an app store. The permission dialog will simply not
   appear until this is done:

   - Long-press the **RTS SMS Gateway** icon → **App info**
     *(or: Settings → Apps → RTS SMS Gateway)*
   - Tap the **⋮** menu, top right
   - Tap **Allow restricted settings**
   - Confirm with the device PIN/pattern if asked
   - Then: **Permissions → SMS → Allow**

   The app's diagnostic screen shows a red banner naming this exact step while
   it is outstanding, and the **Open App info (restricted settings)** button
   takes you straight there.

7. **Grant permissions in the app.** Open the app → **Grant SMS permissions**,
   and allow notifications when prompted.

8. **Exempt from battery optimisation.** In the app tap **Battery optimisation
   settings** → find *RTS SMS Gateway* → **Don't optimise**. Without this the
   OS will suspend the gateway.

9. **Connect permanent mains power** and stable Wi-Fi.

10. **Confirm the banner reads `GATEWAY OPERATING`** (green). Red means it is
    not carrying traffic and the banner says why.

---

## 6. Permissions

### 6.1 Requested — the approved minimum

| Permission | Why |
| --- | --- |
| `SEND_SMS` | Outbound transport |
| `RECEIVE_SMS` | Inbound capture |
| `INTERNET` | Cloud communication |
| `ACCESS_NETWORK_STATE` | Connectivity-aware retry |
| `RECEIVE_BOOT_COMPLETED` | Restart recovery |
| `FOREGROUND_SERVICE` + `FOREGROUND_SERVICE_DATA_SYNC` | Android 14+ typed FGS |
| `POST_NOTIFICATIONS` | The mandatory FGS notification (Android 13+) |
| `android.hardware.telephony` (feature) | The app is meaningless without it |

### 6.2 Deliberately NOT requested

| Not requested | Reason |
| --- | --- |
| `READ_SMS` | Would expose the device's whole inbox. No defined use |
| `READ_PHONE_STATE` | Only needed for multi-SIM selection, which this MVP does not implement |
| `RECEIVE_MMS`, `RECEIVE_WAP_PUSH` | MMS out of scope |
| `MANAGE_SUBSCRIPTION_USER_ASSOCIATION` | Multi-SIM only |
| `ACCESS_WIFI_STATE` | `ACCESS_NETWORK_STATE` suffices |
| Location, contacts, analytics | No defined use |

**No analytics, no Crashlytics, no Firebase Analytics, no third-party
telemetry** — this device handles customer PII and reports to nobody but our
own cloud.

---

## 7. Device registration

Registration is deliberately manual, one-time, and **operator-confirmed**. A
device never activates itself.

### 7.1 In the cloud console (operator)

1. Create a device record: label, business/brand, expected sender MSISDN.
2. Generate a **one-time enrolment code** (short TTL, single use).
3. Device status becomes `PENDING_ENROLMENT`.

### 7.2 On the phone (operator present)

4. Open the app. The enrolment panel is shown while the device is unenrolled.
5. Type the enrolment code → **Enrol this device**.

   The app generates an **EC keypair inside the Android Keystore**. The private
   key is non-exportable and never leaves the handset; only the public key is
   sent. A SHA-256 **hash** of a SIM discriminator is sent — never a raw SIM
   identifier.

6. On success the device stores its `device_id` and pacing config, and status
   becomes `REGISTERED`.

### 7.3 Self-test and activation

7. Confirm the diagnostic screen shows permissions granted, SIM present,
   connection healthy, queue empty.
8. **Send a test SMS to a staff number** and confirm it was received on that
   handset.
9. **The operator activates the device in the console.** Only then does status
   become `ACTIVE` and only then will the cloud lease messages to it.

> A device reporting its own success is not evidence a customer would receive a
> message. A human confirms the staff test SMS actually arrived.

### 7.4 Authentication thereafter

`nonce → sign with the Keystore key → short-lived access token`. **There is no
permanent bearer API key.** A `403` (`DEVICE_SUSPENDED` / `DEVICE_REVOKED`)
stops the device entirely; it continues heartbeating and stops requesting work.

---

## 8. Outbound and inbound test procedures

> **Use staff-owned test numbers only. Never a real customer.**
> `SMS_ALLOW_SEND` must remain closed in the cloud until the owner authorises
> otherwise — with the gate closed nothing is ever enqueued to a device.

### 8.1 Outbound

**Setup:** device `ACTIVE`, banner green, a staff handset to receive.

1. In the development cloud, enqueue one message to the staff number with a
   short, identifiable body.
2. Watch the device screen: **Pending outbound** goes to 1, then back to 0.
3. Confirm the SMS arrives on the staff handset.
4. In the cloud, confirm the status sequence: `SENT`, then either `DELIVERED`
   or — expected until V1 is closed — `DELIVERY_UNKNOWN` after the window.

   **`DELIVERY_UNKNOWN` is a normal, successful outcome.** It means no carrier
   delivery report arrived, which is exactly what may happen on SMART. It is
   not a failure and produces no `INVALID_PHONE` signal.

5. Check the on-device log (bottom of the diagnostic screen): the entry shows a
   **masked** number and a body *length* only.

**Multipart:** repeat with a body of ~500 characters. Expect
`segments_sent = 4` (or similar) and one logical message on the handset.

**Expiry:** enqueue a message with a 60-second TTL while the device is in
airplane mode. Re-enable after two minutes. The message must be reported
`EXPIRED` and **must not arrive**.

### 8.2 The duplicate-prevention test — the important one

This is the scenario the whole design exists for.

1. Enqueue one message. Let it send and arrive on the staff handset.
2. **Before the cloud receives the acknowledgement**, cut the device's network
   (airplane mode, or block the endpoint).
3. In the cloud, force redelivery of the **same `message_id`** (expire the
   lease).
4. Restore the device's network.

**Expected:**
- The device answers `DUPLICATE_IGNORED`.
- **Exactly one SMS is on the staff handset. A second must never arrive.**
- The device log shows `dedup … already accepted — re-acknowledged, NOT re-sent`.
- The heartbeat reports `dedup_hits ≥ 1`.

This scenario is also covered by five automated tests in
`AckLossDeduplicationTest`, including the process-death variants.

### 8.3 Inbound

1. From a staff handset, text the gateway SIM: `TAMA PO`.
2. Device screen: **Last inbound received** updates within ~60 s.
3. Cloud: an `InboundMessages` row appears with the body **verbatim**, the
   sender number, the device message id and a correlation id.
4. Confirm the cloud — not the device — performed classification. The device
   upload carries no intent, no confidence and no keyword match.

**Offline inbound:** disconnect the device's Wi-Fi (leave the SIM active), text
it, reconnect. The message must upload after reconnection, not be lost.

**Multipart inbound:** send ~500 characters. Expect `parts_complete: true` and
the full text reassembled — or `parts_complete: false`, flagged for human
review, never a silently truncated fragment.

### 8.4 Restart recovery

1. Enqueue 3 messages, then immediately power the phone off.
2. Power on. Do not open the app.
3. The service restarts, the queue drains, and **each message arrives exactly
   once**.

---

## 9. Running the tests

```bash
cd android-gateway
./gradlew :gateway-core:test                 # 113 tests, no Android SDK needed
./gradlew :gateway-core:test --tests '*AckLoss*'  # the critical suite alone
```

HTML report: `gateway-core/build/reports/tests/test/index.html`

| Suite | Tests | Covers |
| --- | --- | --- |
| `FailClosedTest` | 10 | **Fail-closed send path** — the six gaps found in validation |
| `AckLossDeduplicationTest` | 5 | **The ACK-loss window**, process death, batch duplicates |
| `OutboundIntakeTest` | 13 | Retrieval, persistence, expiry, dedup, backpressure, priority vs pacing |
| `DeliveryStatusTest` | 11 | Delivery reports, multipart aggregation, `DELIVERY_UNKNOWN`, retry classification |
| `AuthAndRegistrationTest` | 12 | Enrolment, token exchange, auth failure, command handling |
| `RecoveryTest` | 8 | Offline/reconnect, restart, local database loss |
| `BoundaryAndSecurityTest` | 13 | Order/customer field rejection, id forgery, redaction |
| `HealthAndHeartbeatTest` | 12 | Permission detection, restricted settings, SIM change, heartbeat |
| `CarrierMetadataTest` | 17 | Carrier attribution: available (Globe/DITO-style), unavailable, missing SIM, malformed values, MSISDN rejection, backward compatibility, and that the send path cannot see it |
| `InboundNormalizationTest` | 7 | Capture, verbatim body, multipart, no on-device classification |
| `PacingTest` | 5 | Interval, segment counting, rolling window, backoff |
| **Total** | **96** | |

### 9.1 Tests that must be run on hardware

The core suite proves the *logic*. It cannot prove Android or carrier
behaviour. §13 lists what only a real device and SIM can settle.

---

## 10. Certificate pin rotation

Pinning protects against a MITM on the device's Wi-Fi. It also carries a real
hazard: **a pinned certificate that expires without a device update bricks
every device in the fleet.**

The controls:

1. **Two pins are always configured** — the current SPKI and a backup SPKI that
   is already provisioned but not yet in service. Deploying with one pin is a
   single point of failure.
2. **The pin set carries an expiry** (`network_security_config.xml`), after
   which pinning stops being enforced rather than locking devices out.
3. **Rotation procedure:**
   - Provision the new certificate; compute its SPKI pin.
   - Ship an app release containing **old + new** pins. Confirm every device
     has taken the update (heartbeat `app_version`).
   - Only then switch the server to the new certificate.
   - In the following release, drop the retired pin and add the next backup.
4. **Never rotate the server certificate before the fleet has the new pin.**
5. On a pin failure the client **fails closed** — work stays queued and is
   retried. There is no insecure fallback.

---

## 11. Troubleshooting

| Symptom | Cause | Fix |
| --- | --- | --- |
| Red banner: *restricted settings* | Android 15+ sideload restriction (§5 step 6) | App info → ⋮ → **Allow restricted settings** → Permissions → SMS → Allow |
| SMS permissions revert after an OS update | Restricted-settings flag reset | Repeat §5 step 6. Disable automatic OS updates |
| Red banner: *SIM identity differs* | SIM swapped or replaced | Deliberate: sending halts. An **operator** must investigate and re-activate. Never auto-recovers |
| Red banner: *No SIM detected* | SIM absent or not ready | Reseat the SIM; check it is registered and active |
| Banner green, nothing sends | Cloud gate closed, device not `ACTIVE`, or pacing | Check cloud `SMS_ALLOW_SEND`, device status, and the queue depth |
| Gateway stops after hours | Battery optimisation, or the OS killed the service | Confirm the exemption (§5 step 8), mains power, dedicated device |
| *Cloud unreachable* in the log | Network, TLS, or a pin mismatch | Check connectivity; in release builds verify the pins (§10). **Never disable TLS to work around it** |
| Enrolment fails | Code expired, already used, or wrong endpoint | Issue a fresh code; verify `cloud_base_url` |
| Sends fail with `platform send limit exceeded` | Android outgoing-SMS guard tripped | Pacing should prevent this. Lower `send_window_max` in cloud config and investigate |
| Repeated send failures, no obvious cause | **Possible prepaid balance exhaustion** | Check the SIM balance manually. Balance is not readable programmatically (V9) |
| Messages `EXPIRED` in bulk | Device was offline past their TTL | Correct behaviour — stale operational messages must not be sent late |
| Duplicate SMS received by a customer | **Should be impossible** | Capture the device log and cloud audit and escalate immediately. This is a correctness failure, not a tuning issue |

---

## 12. Known limitations

1. **Single device, single SIM.** No routing, no failover. The device is a
   single point of failure for outbound *and* inbound.
2. **Multi-SIM is modelled but not implemented.** The data model carries
   device → SIM → business, and `subscription_hint` exists in the contract, but
   no SIM selection is performed. `READ_PHONE_STATE` is deliberately not
   requested.
3. **No SIM switching, IMEI rotation, IP rotation, or carrier-block
   avoidance** — and these are absent as *capabilities*, not merely unused.
4. **Throughput is bounded** by the Android outgoing-SMS guard and by carrier
   fair use, neither of which is verified.
5. **Prepaid balance is not readable** programmatically; the heartbeat reports
   it as unavailable, which is a normal state. The **carrier**, by contrast, is
   readable without any extra permission and *is* reported
   (`sim_operator_name` / `sim_operator_numeric`, contract §7.1) — diagnostic
   attribution only, never a routing input, and `null` whenever the value is
   unreadable or malformed.
6. **FCM is not implemented.** Pull is the only path, which is correct but
   means latency is bounded by the poll interval.
7. **The `app` module has never been compiled anywhere.** Both
   `maven.google.com` (AGP, AndroidX) and `dl.google.com` (SDK) return HTTP 403
   from the development environment's egress proxy. The core module builds and
   its 113 tests pass; the Android layer is unverified by build. Tracked as
   **V-BUILD**, which blocks every device test.
8. **The SIM discriminator is coarse.** It uses operator/name/country rather
   than ICCID, to avoid requesting `READ_PHONE_STATE`. It will not detect a
   swap to a different SIM on the same operator — see V-SIM in §13.
9. **No instrumented (on-device) tests are written yet.** They are the natural
   next step and are what closes most of §13.
10. **Heartbeat is periodic only** — no immediate report on a state change
    (AG-8.2), so a revoked permission may take up to one interval to surface.
11. **`offline_duration_seconds` and `signal_strength_level` are stubs.**
12. **`SEND_INDETERMINATE` is emitted but is not in the approved contract's
    status enum.** Required by AG-6.5; the contract needs amending (V-CONTRACT).

---

## 13. NEEDS VERIFICATION register

> **The authoritative register is now
> [`ANDROID_GATEWAY_VERIFICATION_REGISTER.md`](ANDROID_GATEWAY_VERIFICATION_REGISTER.md)**,
> which records for each item the question, why it matters, category, test
> method, required evidence, pass and failure criteria, owner and status.
> The summary below is retained for quick reference.

Nothing below is settled by the code. Each requires a real device, a real SIM,
or a written answer from SMART. **A third-party project claiming a capability
does not close an item.**

| # | Item | Method | Status |
| --- | --- | --- | --- |
| V1 | Does SMART return SMS delivery reports to the handset for prepaid SIMs? | Real send to a staff handset | **OPEN** |
| V2 | Does Android surface per-part delivery reports for multipart? | 4-segment send | **OPEN** |
| V3 | Android outgoing-SMS guard value on the target device | Device inspection + controlled ramp | **OPEN** |
| V4 | SMART fair-use / anti-spam thresholds | **Written enquiry — do not probe empirically** | **OPEN** |
| V5 | Android 15+ restricted-settings unlock flow on the target device | Fresh sideload install | **OPEN** |
| V6 | Play policy applicability / distribution method | Policy review | **OPEN** |
| V7 | Doze / OEM battery behaviour over days | 72 h+ soak | **OPEN** |
| V8 | SMS received while offline — delivered on reconnect? | Power-off test | **OPEN** |
| V9 | Prepaid balance readable without USSD? | Device test | **OPEN** |
| V10 | Device reads its own MSISDN reliably? | Device test | **OPEN** |
| V11 | Multipart inbound reassembly reliability | 500-character inbound | **OPEN** |
| V12 | Enqueue → send latency (NFR-1: < 5 min) | 100-message run | **OPEN** |
| V13 | Dual-SIM subscription selection | If hardware supports | **OPEN — not implemented** |
| V14 | Are inbound replies billed to the customer? | **Written enquiry** | **OPEN** |
| V15 | Behaviour with a large SMS database | Soak | **OPEN** |
| V-Keystore | Hardware-backed Keystore availability and attestation | Key attestation on target device | **OPEN** |
| H-17 | Does a `dataSync` foreground service survive multi-day operation on the target OEM? | Soak | **OPEN** |
| H-18 | Does the restricted-settings flag survive an OTA update? | Forced OS update during soak | **OPEN** |
| V-SIM | Does the coarse SIM discriminator detect a same-operator SIM swap? | Swap two SMART SIMs | **OPEN — new** |

**No SMART-specific behaviour is claimed anywhere in this implementation.**
Where the code depends on such behaviour it fails safe: absence of a delivery
report becomes `DELIVERY_UNKNOWN`, an unreadable balance is reported as
unavailable, and an unknown platform result code is treated as a permanent
failure rather than retried forever.
