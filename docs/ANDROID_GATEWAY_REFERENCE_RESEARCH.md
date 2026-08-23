# Android Gateway — Reference Project Research

**TextBee vs SMS Gateway for Android — architectural comparison**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Research performed** | 2026-08-22 |
| **Status** | Research. No code written. Neither project installed, run, or added as a dependency. |
| **Purpose** | Determine what we can learn architecturally when implementing **our own** Android gateway |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md). Informs — does not modify — [`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md) and [`ANDROID_GATEWAY_REQUIREMENTS.md`](ANDROID_GATEWAY_REQUIREMENTS.md) |

---

## 0. Method, and what it can and cannot establish

### 0.1 What was actually done

Source files were read **directly from GitHub** on 2026-08-22 — manifests, Gradle
build files, READMEs, directory listings and repository metadata. Where a
project's own documentation site was unreachable from this session
(`sms-gate.app`, `docs.sms-gate.app`, `textbee.dev` are blocked by the network
egress policy), the corresponding claims come from the GitHub README or from web
search summaries and are classified lower accordingly.

**Neither project was installed, built, or run. No device was used.**

### 0.2 The limit that matters most

> **A project claiming a capability is not evidence that the capability exists
> on our device, our Android version, or our carrier.**

Reading `SEND_SMS` in a manifest confirms *that the app requests it*. It does not
confirm the permission can be granted on a sideloaded app on Android 15, nor
that SMART returns delivery reports, nor what throughput a SMART prepaid SIM
tolerates. Those remain **UNVERIFIED** and belong to the real-device register
(§H).

**No SMART-specific behaviour is asserted anywhere in this document.**

### 0.3 Classification scheme

| Class | Meaning in this document |
| --- | --- |
| **CONFIRMED** | Read directly from a primary source file or repository page, with the URL and date recorded |
| **PARTIALLY CONFIRMED** | Stated in the project's own README/docs, or inferred from file and directory names, but the implementing code was not read |
| **UNVERIFIED** | Claimed, implied, or plausible, but not established — including everything depending on Android version or carrier behaviour |
| **NOT APPLICABLE** | Real in the reference project, but outside our architecture or explicitly excluded by it |

---

## 1. The two projects

| | **TextBee** | **SMS Gateway for Android** ("SMS Gate") |
| --- | --- | --- |
| Repository | `github.com/textbee/textbee` (formerly `vernu/textbee`) | `github.com/capcom6/android-sms-gateway` |
| **License** | **MIT** — CONFIRMED | **Apache-2.0** — CONFIRMED |
| Stars / forks | 3.1k / 429 — CONFIRMED | **5.4k / 942** — CONFIRMED |
| Open issues | 36 (+11 PRs) — CONFIRMED | 8 — CONFIRMED |
| Default branch | `main` — CONFIRMED | `master` — CONFIRMED |
| Commits | 880+ — CONFIRMED | 406 — CONFIRMED |
| Activity | **Actively maintained** — commits observed dated August 2026 — CONFIRMED | Actively maintained — frequent tagged releases (v1.66 → v1.72 range observed); **exact latest release date not reliably established** — PARTIALLY CONFIRMED |
| Scope | Android app + NestJS/MongoDB API + Next.js dashboard | Android app + optional Go server + local-server mode |
| Android version | `versionName 2.8.0`, minSdk **24**, target/compileSdk **34** — CONFIRMED | minSdk **21**, target/compileSdk **33** *(as read on `master`)* — CONFIRMED |

> **One discrepancy, recorded rather than smoothed over.** SMS Gate's README
> states support for Android 5.0+ and links an "Android 15 Note", yet the
> `app/build.gradle` on `master` reads `targetSdk 33`. Either the build file is
> not the one used for current releases, or Android 15 support is handled
> without raising `targetSdk`. **Do not rely on either project's stated Android
> version support.** Our own compatibility must be established by testing
> (§D, §H).

---

## 2. Findings — the 27 research items

### 2.1 SMS sending implementation

| | Finding | Class |
| --- | --- | --- |
| **TextBee** | Sending is centralised in `helpers/SMSHelper.kt`. Implementation body not read | PARTIALLY CONFIRMED |
| **SMS Gate** | Sending runs through **WorkManager**: `modules/messages/workers/SendMessagesWorker.kt`, behind `MessagesService` + `MessagesRepository` | PARTIALLY CONFIRMED |
| **Both** | Neither declares a `SMS_DELIVER` receiver, so both send via the standard `SmsManager` path rather than as the default SMS app | CONFIRMED *(by absence in manifest)* |

**Takeaway for us:** SMS Gate's shape — a repository + service + WorkManager
worker — is close to what our AG-5/AG-6 requirements (persistent queue, retry)
already demand. TextBee's single-helper approach is simpler but offers less
structure for retry and durability.

### 2.2 SMS receiving implementation

| | Finding | Class |
| --- | --- | --- |
| **TextBee** | `receivers/SMSBroadcastReceiver`, exported, filtering `android.provider.Telephony.SMS_RECEIVED` at **priority 1000** | CONFIRMED |
| **SMS Gate** | Dedicated `modules/incoming` and `modules/receiver`; `RECEIVE_SMS`, `RECEIVE_MMS`, `RECEIVE_WAP_PUSH` declared. The manifest's listed receivers do not show an `SMS_RECEIVED` filter, suggesting runtime registration | PARTIALLY CONFIRMED |
| **Both** | Receive via broadcast, **not** by being the default SMS app | CONFIRMED |

**Note on priority 1000.** A high broadcast priority affects ordering among
receivers, not exclusivity, and it does not suppress the user's normal messaging
app. It is a detail worth understanding, not copying reflexively.

### 2.3 Required Android permissions

Read directly from both manifests. Full matrix in **§C**.

| Permission | TextBee | SMS Gate | Class |
| --- | --- | --- | --- |
| `SEND_SMS` | ✅ | ✅ | CONFIRMED |
| `RECEIVE_SMS` | ✅ | ✅ | CONFIRMED |
| `READ_SMS` | ❌ | ✅ | CONFIRMED |
| `READ_PHONE_STATE` | ✅ | ✅ | CONFIRMED |
| `RECEIVE_MMS`, `RECEIVE_WAP_PUSH` | ❌ | ✅ | CONFIRMED |
| `INTERNET` | ✅ | ✅ | CONFIRMED |
| `ACCESS_NETWORK_STATE` | ✅ | ❌ | CONFIRMED |
| `ACCESS_WIFI_STATE` | ❌ | ✅ | CONFIRMED |
| `RECEIVE_BOOT_COMPLETED` | ✅ | ✅ | CONFIRMED |
| `FOREGROUND_SERVICE` | ✅ | ✅ | CONFIRMED |
| `FOREGROUND_SERVICE_REMOTE_MESSAGING` | ✅ | ❌ | CONFIRMED |
| `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS` | ❌ | ✅ | CONFIRMED |
| `WAKE_LOCK` | ❌ | ✅ | CONFIRMED |
| `MANAGE_SUBSCRIPTION_USER_ASSOCIATION` | ❌ | ✅ | CONFIRMED |
| `android.hardware.telephony` (feature, required) | ❌ | ✅ | CONFIRMED |

### 2.4 Background execution model

| | Finding | Class |
| --- | --- | --- |
| **TextBee** | `StickyNotificationService`, foreground service type **`remoteMessaging`**; FCM push via `FCMService`; a `workers` package present | CONFIRMED |
| **SMS Gate** | **Four** foreground services — `SSEForegroundService` (`dataSync`), `PingForegroundService` (`dataSync`), `WebService` (`connectedDevice`), plus WorkManager's `SystemForegroundService` (`dataSync`); `PushService` for FCM | CONFIRMED |
| **SMS Gate** | Offers **three connection strategies** — SSE, FCM push, and ping/keep-alive | PARTIALLY CONFIRMED |

**Takeaway:** SMS Gate treats "stay connected and awake" as a first-class,
multi-strategy problem. That matches our own concern (architecture §5.2) that
FCM alone is never a guaranteed path. Its choice of *several* foreground
services is more than we need for a pull-only design.

### 2.5 Android version compatibility

| | Finding | Class |
| --- | --- | --- |
| TextBee | minSdk 24 (Android 7.0), target/compile 34 | CONFIRMED |
| SMS Gate | minSdk 21 (Android 5.0), target/compile 33 on `master` | CONFIRMED |
| Either project's *actual* behaviour on Android 15/16 | — | **UNVERIFIED** |

### 2.6 Android 15+ restrictions relevant to SMS apps

| Finding | Class |
| --- | --- |
| Android 15 expands **restricted settings** to cover SMS-related permissions for **sideloaded** apps. `SEND_SMS`/`RECEIVE_SMS` cannot be granted normally to an app installed outside an app store | PARTIALLY CONFIRMED *(multiple independent secondary sources; not tested)* |
| Unlock path: **App info → ⋮ → "Allow restricted settings" → Permissions → SMS → Allow** | PARTIALLY CONFIRMED |
| Apps installed **from Google Play are exempt** from this flow | PARTIALLY CONFIRMED |
| **The restricted-settings flag can reset on a major OS update** | PARTIALLY CONFIRMED — *and it is the single most operationally dangerous item here* |
| Exact behaviour on our target device and Android build | — | **UNVERIFIED (V5)** |

> **Why this matters more than any other Android finding.** Our gateway will
> almost certainly be distributed outside Google Play (§2.7 below), which puts
> it squarely in this flow. A silent permission reset after an OS update is a
> **total, silent outbound outage**. This is already risk **R15** in the
> roadmap; this research raises its likelihood from "possible" to "expected at
> some point", and it is why AG-8.3 requires permission status in every
> heartbeat.

### 2.7 Default SMS app requirements

| Finding | Class |
| --- | --- |
| **Neither project registers as the default SMS app.** Neither manifest declares a `SMS_DELIVER` receiver or the `ACTION_SENDTO`/messaging-role intent filters that role requires | **CONFIRMED** *(by direct absence in both manifests)* |
| Both therefore operate as ordinary SMS-permission apps | CONFIRMED |
| Google Play restricts the SMS permission group largely to default handlers and narrow exceptions, so Play distribution is unlikely for either | PARTIALLY CONFIRMED |

**Takeaway for us — a genuinely useful negative result:** we do **not** need the
default-SMS-app role. Taking it would hijack the device's messaging experience,
require `SMS_DELIVER`/`WAP_PUSH_DELIVER` handling, and expand our data exposure
enormously. Both mature reference projects avoid it; so should we.

### 2.8 Delivery-report implementation

| | Finding | Class |
| --- | --- | --- |
| **TextBee** | `receivers/SMSStatusReceiver`, exported, filtering `SMS_SENT` and `SMS_DELIVERED` | CONFIRMED |
| **SMS Gate** | `receivers/EventsReceiver`, exported, filtering `me.capcom.smsgateway.ACTION_SENT` and `ACTION_DELIVERED` | CONFIRMED |
| **Both** | Use the standard `PendingIntent` sent/delivery-intent broadcast pattern | CONFIRMED |
| Whether a delivery report actually arrives | Depends entirely on carrier and platform | **UNVERIFIED (V1, V2)** |

> **Two independent mature projects converged on the same mechanism**, which is
> good evidence the pattern is right. It is **not** evidence that reports arrive
> on a SMART prepaid SIM. Our design already treats `DELIVERY_UNKNOWN` as a
> normal terminal state producing no `INVALID_PHONE` signal — this research
> reinforces that choice rather than changing it.

### 2.9 SIM selection

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | README states multi-SIM support with device/SIM selection; `READ_PHONE_STATE` declared (its stated purpose is SIM selection); `MANAGE_SUBSCRIPTION_USER_ASSOCIATION` declared | PARTIALLY CONFIRMED |
| TextBee | `READ_PHONE_STATE` declared; no SIM-specific helper observed in `helpers/` | PARTIALLY CONFIRMED |
| Actual subscription-selection behaviour on real dual-SIM hardware | — | **UNVERIFIED (V13)** |

### 2.10 Multi-SIM handling

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | Multi-SIM and multi-device against one account | PARTIALLY CONFIRMED |
| TextBee | Multi-device routing | PARTIALLY CONFIRMED |
| Either project's SIM selection reliability across OEMs | — | UNVERIFIED |

**Boundary note:** our multi-SIM purpose is **serving separate businesses and
brands**, with `business_id` as the routing key. Neither project models brand
routing — their multi-device support is capacity/redundancy oriented. That part
is ours to design.

### 2.11 Message segmentation / multipart SMS

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | README: "automatically partitions long texts"; MMS and data-SMS support | PARTIALLY CONFIRMED |
| TextBee | Segmentation not explicitly documented in what was read | UNVERIFIED |
| Per-part delivery report behaviour in either project | — | UNVERIFIED (V2) |

### 2.12 Outbound queue implementation

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | **Room 2.4.3** + `MessagesRepository` + `SendMessagesWorker` (WorkManager 2.7.1) — a durable, worker-driven queue | PARTIALLY CONFIRMED *(dependencies and file names read; logic not read)* |
| SMS Gate | README mentions cancelling queued messages before transmission and send rate limiting | PARTIALLY CONFIRMED |
| TextBee | `database/local/` contains `AppDatabase.kt`, `Sms.kt`, `SmsDao.kt`, `DateConverter.kt` — a Room database exists in source | CONFIRMED *(directory listing)* |
| **TextBee discrepancy** | The Room dependency appears **commented out** in `android/app/build.gradle` while Room source files are present | **CONFIRMED as read — and unresolved.** Do not assume TextBee has a durable outbound queue |

> This is exactly the kind of claim that must not be taken at face value. Room
> *files* existing is not the same as Room *being compiled in*, and neither is
> the same as the outbound path being durable across process death.

### 2.13 Retry behaviour

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | WorkManager provides retry/backoff primitives; `SendMessagesWorker` presumably uses them. **Policy not read** | PARTIALLY CONFIRMED |
| TextBee | `workers` package present; policy not read | UNVERIFIED |
| Whether either distinguishes transient from permanent failures | — | **UNVERIFIED** |

**This is a gap in the references, not just in our reading.** Our AG-6.2 rule —
never retry a permanent failure — and AG-6.5 — never blind-retry a send that may
have reached the network — are correctness requirements we must satisfy
ourselves regardless of what these projects do.

### 2.14 Duplicate prevention

| | Finding | Class |
| --- | --- | --- |
| Any device-side dedup ledger in either project | — | **UNVERIFIED — nothing observed** |
| SMS Gate | `jnanoid` (unique ID generation) is a dependency, implying server-issued or locally-generated message IDs | PARTIALLY CONFIRMED |

> **The most important finding in this document.** Neither project was observed
> to implement the property our architecture identifies as its single most
> important correctness guarantee: a **persistent device-side ledger of accepted
> `message_id`s** that re-acknowledges instead of resending
> ([`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md) §5.1, AG-7).
>
> Absence of evidence is not evidence of absence — the code was not read. But we
> **must not assume a reference pattern exists here.** This is ours to build and
> ours to test (test `F-3`).

### 2.15 Network connectivity handling

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | `modules/connection`, `modules/ping`, `PingForegroundService`, `SSEForegroundService`, `ACCESS_WIFI_STATE` | CONFIRMED *(structure)* |
| TextBee | `ACCESS_NETWORK_STATE`; FCM-driven wake | CONFIRMED |
| SMS Gate | Three strategies — SSE, FCM, ping — a deliberate redundancy design | PARTIALLY CONFIRMED |

### 2.16 Device registration / authentication

| | Finding | Class |
| --- | --- | --- |
| TextBee | API-key authentication; ZXing (QR) dependency suggests QR-based device pairing | PARTIALLY CONFIRMED |
| SMS Gate | Basic authentication for API access; "no registration or email required"; local mode needs no account | PARTIALLY CONFIRMED |
| Either using device-held asymmetric keys / proof-of-possession | — | **UNVERIFIED — nothing observed** |

> **Both appear to use bearer-style credentials.** Our security model
> deliberately does **not**: it uses a non-exportable Keystore keypair exchanged
> for short-lived tokens, precisely so that extracting app storage does not
> yield a usable credential (`SMS_GATEWAY_SECURITY_MODEL.md` §3.2). **Do not
> adopt the reference pattern here.**

### 2.17 Cloud API communication

| | Finding | Class |
| --- | --- | --- |
| TextBee | **Retrofit 2.9.0** + Gson; `ApiManager`; NestJS/MongoDB backend | CONFIRMED |
| SMS Gate | **Ktor 2.2.4** client *and server* + OkHttp; Go server component | CONFIRMED |
| SMS Gate | **Local server mode** — the device itself runs an HTTP server (`WebService`, fgs type `connectedDevice`, `modules/localserver`) | CONFIRMED |

### 2.18 Webhook / event handling

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | `modules/webhooks`, `modules/events`; README claims **14 event types** including delivery outcomes and a **system heartbeat**; batch webhook delivery | PARTIALLY CONFIRMED |
| TextBee | Webhook notifications for incoming messages; `HeartbeatHelper` + `HeartbeatManager` | CONFIRMED *(helpers)* / PARTIALLY CONFIRMED *(webhooks)* |

**Both projects independently implement a heartbeat**, which corroborates our
AG-8 requirement as standard practice rather than over-engineering.

### 2.19 Security model

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | `modules/encryption`; README claims **end-to-end encryption** of message content and phone numbers before cloud transmission; private/self-hosted server option | PARTIALLY CONFIRMED |
| SMS Gate | **Two build variants — a "secure" build and an "insecure" build with cleartext traffic enabled** | PARTIALLY CONFIRMED — **and see §G-1** |
| TextBee | API keys; recent commits reference redaction of recipients and endpoints | PARTIALLY CONFIRMED |
| Both | **Exported broadcast receivers** for status/inbound | CONFIRMED |

### 2.20 Local data storage

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | Room; `modules/logs` with a `LogTruncateWorker` (bounded log retention) | CONFIRMED *(files)* |
| TextBee | Room entities present; `SharedPreferenceHelper` for settings | CONFIRMED |
| What either stores, for how long, and whether encrypted at rest | — | **UNVERIFIED** |

**`LogTruncateWorker` is a small, good idea** — it is exactly our AG-14.5
bounded-log requirement, implemented as a scheduled worker.

### 2.21 Device restart / recovery behaviour

| | Finding | Class |
| --- | --- | --- |
| TextBee | `BootCompletedReceiver` on `BOOT_COMPLETED` | CONFIRMED |
| SMS Gate | `BootReceiver` on `BOOT_COMPLETED` **plus OEM variants** — `QUICKBOOT_POWERON`, `com.htc.intent.action.QUICKBOOT_POWERON`, `REBOOT` — **and `ACTION_SHUTDOWN`** | CONFIRMED |

> **The OEM boot-intent list is a genuinely useful detail.** Several
> manufacturers historically did not broadcast the standard `BOOT_COMPLETED` in
> all conditions. Listening for `ACTION_SHUTDOWN` additionally allows a clean
> state flush before power-off. Both are cheap and worth adopting.

### 2.22 Battery-optimisation implications

| | Finding | Class |
| --- | --- | --- |
| SMS Gate | Declares `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS` and `WAKE_LOCK` | CONFIRMED |
| TextBee | Declares neither; relies on a foreground service + FCM | CONFIRMED |
| Real-world behaviour under Doze/App Standby/OEM killers | — | **UNVERIFIED (V7)** |

### 2.23 Open-source license

| Project | License | Class |
| --- | --- | --- |
| TextBee | **MIT** | CONFIRMED |
| SMS Gate | **Apache-2.0** | CONFIRMED |

Both are permissive and would permit reuse with attribution. **We are not
reusing code.** Per the owner's constraint, both are **reference only**, and
neither becomes a runtime dependency without written approval. If any code were
ever copied, Apache-2.0 and MIT attribution obligations would attach and a
`NOTICE`/`THIRD_PARTY` record would be required — see §Attribution.

### 2.24 Repository and project activity

Covered in §1. Both are actively maintained; SMS Gate has the larger following
(5.4k stars) and a notably low open-issue count (8); TextBee shows very recent
commit activity and a broader product surface (dashboard, MCP integration).

### 2.25 Features useful to our architecture

| Feature | Source | Why |
| --- | --- | --- |
| **Sent/delivered `PendingIntent` broadcast receivers** | Both | The standard, converged mechanism for AG-3 |
| **WorkManager-driven send worker + Room repository** | SMS Gate | Matches AG-5/AG-6 durability and retry |
| **Modular package boundaries** (`messages`, `incoming`, `webhooks`, `health`, `settings`, `logs`, `encryption`, `connection`) | SMS Gate | A clean map onto our own component list |
| **Multi-strategy connectivity** (push + poll/ping fallback) | SMS Gate | Validates our "FCM is a hint, never the only path" rule |
| **Heartbeat as a first-class subsystem** | Both | Corroborates AG-8 |
| **OEM boot intents + `ACTION_SHUTDOWN`** | SMS Gate | Cheap robustness for AG-5.2 |
| **Log truncation worker** | SMS Gate | Directly satisfies AG-14.5 |
| **Device-side send rate limiting** | SMS Gate | Matches our pacing safety limit (AG-1.4) |
| **Message TTL / cancel-before-send** | SMS Gate | Matches our `expires_at` rule (AG-5.5) |
| **Bounded, explicit event catalogue** | SMS Gate | Supports a well-typed status contract |
| **`libphonenumber` for E.164 handling** | SMS Gate | Useful, though our normalization is authoritative in the cloud |
| **QR-based device pairing** | TextBee (inferred from ZXing) | A usability idea for enrolment-code entry — **the credential model stays ours** |

### 2.26 Features we explicitly should NOT copy

| # | Feature | Why not |
| --- | --- | --- |
| **N-1** | **"Insecure" build variant enabling cleartext traffic** (SMS Gate) | Directly violates AG-11.2/S-2: TLS validation is **never** disabled, in any variant. A debug flag that disables TLS is a production incident waiting for a mis-built APK |
| **N-2** | **Local-server mode — an HTTP server on the device** (SMS Gate) | Our device is **pull-only and never accepts inbound connections**. A listening socket on a phone on a shop Wi-Fi is a large, unnecessary attack surface |
| **N-3** | **`READ_SMS`** (SMS Gate) | Reads the device's SMS history. We have no use for it; requesting it breaches data minimization and worsens Play-policy standing |
| **N-4** | **MMS / WAP push / data-SMS support** (SMS Gate) | Out of scope; each adds permissions and parsing surface for no RTS benefit |
| **N-5** | **Bearer/API-key or basic-auth device credentials** (both) | Replayable if extracted. We use Keystore-bound proof-of-possession with short-lived tokens |
| **N-6** | **"Working hours" scheduling on the device** (SMS Gate) | **Business rule on the device.** Quiet hours belong to the cloud send pipeline — putting them on the phone violates our transport-only boundary (§J) |
| **N-7** | **FCM as the sole delivery path** (TextBee) | FCM delivery is not guaranteed. Pull is our primary path; push is at most a wake hint |
| **N-8** | **Broadly exported broadcast receivers** (both) | Ours should be exported only where the platform requires it, and must validate every broadcast |
| **N-9** | **Multi-tenant account model** (both) | We are single-owner. Multi-tenancy adds authorization surface we do not need |
| **N-10** | **Storing message history on the device** | The device holds a destination and a body only, purged after confirmation (AG-4.4) |
| **N-11** | **Third-party analytics / Crashlytics on the gateway** (TextBee declares Firebase Analytics + Crashlytics) | Ships device and possibly message-adjacent telemetry to a third party. **Not on a device handling customer PII** without a deliberate privacy decision |
| **N-12** | Any **SIM/IMEI rotation or anti-detection** capability | Prohibited (AG-15.5). *Neither project was observed to implement this — noted for completeness* |

---

## A. Comparison table

| Dimension | **TextBee** | **SMS Gate** | **Our design** |
| --- | --- | --- | --- |
| License | MIT | Apache-2.0 | Proprietary; neither reused |
| Language / UI | Kotlin + Jetpack Compose | Kotlin + Views/Material | Kotlin (§I) |
| minSdk / target | 24 / 34 | 21 / 33 *(as read)* | **26 / latest stable** (§D) |
| Default SMS app | **No** | **No** | **No** |
| Send path | `SMSHelper` | WorkManager `SendMessagesWorker` | WorkManager worker + Room queue |
| Receive path | `SMS_RECEIVED` receiver (priority 1000) | `incoming`/`receiver` modules | `SMS_RECEIVED` receiver, persist-first |
| Delivery reports | `SMS_SENT` / `SMS_DELIVERED` receiver | `ACTION_SENT` / `ACTION_DELIVERED` receiver | Same pattern; `DELIVERY_UNKNOWN` is normal |
| Local DB | Room present *(build-config discrepancy)* | Room 2.4.3 | **Room — mandatory** |
| **Dedup ledger** | **Not observed** | **Not observed** | **Required (AG-7) — ours to build** |
| Retry | Workers present; policy unread | WorkManager backoff | Explicit transient/permanent split (AG-6) |
| Connectivity | FCM | SSE + FCM + ping | **Adaptive pull**; push only as a hint |
| Device inbound socket | No | **Yes — local server mode** | **No — never** |
| Auth | API key | Basic auth | **Keystore keypair → short-lived token** |
| Encryption | TLS; redaction in recent commits | E2E encryption claimed | TLS + pinning; PII minimized on device |
| Foreground services | 1 (`remoteMessaging`) | 4 (`dataSync`, `connectedDevice`) | **1** (`dataSync`) |
| Boot recovery | `BOOT_COMPLETED` | `BOOT_COMPLETED` + OEM variants + `ACTION_SHUTDOWN` | **Adopt the wider set** |
| Battery opt. | Not requested | `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS` + `WAKE_LOCK` | Requested; exemption is a device prerequisite |
| Multi-SIM | Multi-device | Multi-SIM + multi-device | Multi-device/SIM by **brand** |
| Business logic on device | Message filtering | Working hours, rate limits | **Pacing only — no business rules** |
| Analytics | Firebase Analytics + Crashlytics | — | **None** |
| Server | NestJS + MongoDB | Go + Docker | Our RTS Cloud |
| Closest to our needs | Simpler; good pairing UX | **Architecturally closer overall** | — |

---

## B. Recommended Android architecture for our gateway

Confirms and refines `ANDROID_GATEWAY_REQUIREMENTS.md` — it does not change it.

```
┌──────────────────────────────────────────────────────────────────────────┐
│ app/                                                                     │
│   ui/            status + diagnostics ONLY (no message content browsing) │
│   enrolment/     one-time code → Keystore keypair → device credential    │
├──────────────────────────────────────────────────────────────────────────┤
│ transport/                                                               │
│   ApiClient          Retrofit/OkHttp + TLS pinning; cleartext impossible │
│   AuthManager        nonce → sign → short-lived token; 403 ⇒ stop        │
│   SyncWorker         ADAPTIVE PULL for leases (primary path)             │
│   PushHint           optional FCM wake hint — NEVER the only path        │
├──────────────────────────────────────────────────────────────────────────┤
│ outbound/                                                                │
│   OutboxDao (Room)   persistent queue: message_id, to, body, expires_at  │
│   DedupLedger (Room) EVERY accepted message_id — the critical component  │
│   SendWorker         WorkManager; pacing; transient vs permanent split   │
│   SentReceiver       PendingIntent ACTION_SENT                           │
│   DeliveryReceiver   PendingIntent ACTION_DELIVERED (may never fire)     │
├──────────────────────────────────────────────────────────────────────────┤
│ inbound/                                                                 │
│   SmsReceiver        SMS_RECEIVED → PERSIST FIRST, then queue upload     │
│   MultipartAssembler reassemble; flag incomplete rather than guess       │
│   UploadWorker       retry until acknowledged                            │
├──────────────────────────────────────────────────────────────────────────┤
│ health/                                                                  │
│   HeartbeatWorker    periodic + on state change                          │
│   SimWatcher         SIM identity change ⇒ STOP SENDING immediately      │
│   PermissionWatcher  detects a restricted-settings/permission reset      │
├──────────────────────────────────────────────────────────────────────────┤
│ platform/                                                                │
│   GatewayForegroundService (single, type dataSync)                       │
│   BootReceiver  (BOOT_COMPLETED + OEM variants + ACTION_SHUTDOWN)        │
│   LogStore + LogTruncateWorker (bounded, masked)                         │
└──────────────────────────────────────────────────────────────────────────┘
```

**Five deliberate departures from both references**

1. **Pull-primary, push-as-hint.** Neither reference makes pull the guaranteed
   path; ours must be, because FCM delivery is not guaranteed.
2. **A dedup ledger as a named, tested component.** Not observed in either.
3. **No inbound socket on the device.** SMS Gate's local-server mode is the
   feature we most deliberately decline.
4. **Keystore proof-of-possession, not bearer keys.**
5. **One foreground service, not four.** A pull-only design does not need SSE
   and ping services.

---

## C. Permissions matrix

| Permission | TextBee | SMS Gate | **Ours** | Justification |
| --- | --- | --- | --- | --- |
| `SEND_SMS` | ✅ | ✅ | **✅ Required** | AG-1. Subject to Android 15 restricted-settings flow |
| `RECEIVE_SMS` | ✅ | ✅ | **✅ Required** | AG-2. Same restriction applies |
| `READ_SMS` | ❌ | ✅ | **❌ Never** | Reads the device inbox. No defined use — data minimization |
| `READ_PHONE_STATE` | ✅ | ✅ | **⚠️ Only if multi-SIM needed** | SIM selection only. Omit while single-SIM |
| `RECEIVE_MMS` / `RECEIVE_WAP_PUSH` | ❌ | ✅ | **❌ Never** | MMS out of scope |
| `INTERNET` | ✅ | ✅ | **✅ Required** | Cloud communication |
| `ACCESS_NETWORK_STATE` | ✅ | ❌ | **✅ Required** | Connectivity-aware retry |
| `ACCESS_WIFI_STATE` | ❌ | ✅ | **❌ Not needed** | `ACCESS_NETWORK_STATE` suffices |
| `RECEIVE_BOOT_COMPLETED` | ✅ | ✅ | **✅ Required** | AG-5.2 restart recovery |
| `FOREGROUND_SERVICE` | ✅ | ✅ | **✅ Required** | Android 8+ background limits |
| `FOREGROUND_SERVICE_DATA_SYNC` | — | implied | **✅ Required** | Android 14+ typed FGS |
| `FOREGROUND_SERVICE_REMOTE_MESSAGING` | ✅ | ❌ | **❌ Not needed** | Not our service type |
| `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS` | ❌ | ✅ | **⚠️ Request, expect scrutiny** | Needed for reliability; Play-sensitive |
| `WAKE_LOCK` | ❌ | ✅ | **⚠️ Only if measurably needed** | Prefer FGS + WorkManager first |
| `MANAGE_SUBSCRIPTION_USER_ASSOCIATION` | ❌ | ✅ | **❌ Not needed** | Understand before ever adopting |
| `POST_NOTIFICATIONS` | — | — | **✅ Required (Android 13+)** | The FGS notification |
| `android.hardware.telephony` (feature) | ❌ | ✅ | **✅ Declare required** | The app is meaningless without telephony |

**Our minimum set:** `SEND_SMS`, `RECEIVE_SMS`, `INTERNET`,
`ACCESS_NETWORK_STATE`, `RECEIVE_BOOT_COMPLETED`, `FOREGROUND_SERVICE`,
`FOREGROUND_SERVICE_DATA_SYNC`, `POST_NOTIFICATIONS`, plus the telephony feature
— and `READ_PHONE_STATE` **only** when multi-SIM selection is actually
implemented.

---

## D. Android-version compatibility risks

| # | Risk | Affects | Class | Mitigation |
| --- | --- | --- | --- | --- |
| **D-1** | **Android 15+ restricted settings** block SMS permissions for sideloaded apps; **the flag can reset on OS update** | Both refs and us | PARTIALLY CONFIRMED | Runbook unlock steps; **permission status in every heartbeat**; disable automatic OS updates |
| **D-2** | Google Play SMS-permission policy likely forecloses Play distribution, which then forces D-1 | Both and us | PARTIALLY CONFIRMED | Decide distribution early (V6) |
| **D-3** | Android 14+ requires **typed** foreground services and justification | Us | CONFIRMED *(platform requirement)* | `dataSync` type; declare correctly |
| **D-4** | Android 13+ requires `POST_NOTIFICATIONS` for the FGS notification | Us | CONFIRMED | Request at first run |
| **D-5** | Doze / App Standby / OEM battery killers suspend background work | All | UNVERIFIED (V7) | FGS + exemption + soak test |
| **D-6** | Android's outgoing-SMS guard (~30/30 min, multipart counted per part) | All | UNVERIFIED (V3) | Pacing below the guard |
| **D-7** | SMS Gate's `targetSdk 33` vs its Android 15 claim — **do not treat either project as proof of modern-Android readiness** | Reference validity | CONFIRMED *(discrepancy)* | Verify ourselves |
| **D-8** | `minSdk` choice: 21 (SMS Gate) predates scoped storage and modern FGS rules | Us | — | **Recommend minSdk 26**; the device is ours, so legacy reach has no value |

---

## E. Components we should implement ourselves

Non-negotiable — correctness, safety, or boundary reasons.

| # | Component | Why ours |
| --- | --- | --- |
| **E-1** | **Dedup ledger** | Not observed in either reference; the only guard on the send/ACK window; a duplicate SMS cannot be recalled |
| **E-2** | **Auth (Keystore keypair → short-lived token)** | Both references use replayable bearer credentials |
| **E-3** | **Lease/ack protocol client** | Specific to our API contract |
| **E-4** | **Adaptive pull scheduler** | Pull must be the guaranteed path |
| **E-5** | **SIM-change watcher with hard stop** | Not observed; a changed SIM silently breaks sender identity |
| **E-6** | **Permission-reset watcher** | Directly addresses D-1 |
| **E-7** | **Pacing engine as a safety limit** | Must be bounded by policy, not tunable for throughput |
| **E-8** | **Expiry enforcement** | Never send a stale operational message |
| **E-9** | **Masked local audit log** | Our PII rules are stricter |
| **E-10** | **Enrolment + self-test flow** | Operator activation is deliberate; no auto-activation |
| **E-11** | **Status/diagnostics-only UI** | No message browsing on the device |

---

## F. Components where existing open-source patterns are useful

**Patterns to learn from — not code to copy.**

| # | Pattern | Source | Use |
| --- | --- | --- | --- |
| F-1 | `PendingIntent` sent/delivered receivers | Both (converged) | Our AG-3 implementation shape |
| F-2 | WorkManager worker + Room repository for sending | SMS Gate | Our outbound path |
| F-3 | Module boundaries (`messages`/`incoming`/`health`/`webhooks`/`logs`) | SMS Gate | Our package layout |
| F-4 | Push **and** poll fallback | SMS Gate | Validates pull-primary |
| F-5 | Heartbeat subsystem | Both | Confirms AG-8 as standard |
| F-6 | OEM boot intents + `ACTION_SHUTDOWN` | SMS Gate | Cheap restart robustness |
| F-7 | Log truncation worker | SMS Gate | AG-14.5 |
| F-8 | Device-side rate limiting | SMS Gate | Our pacing (safety, not throughput) |
| F-9 | Message TTL / cancel-before-send | SMS Gate | Our `expires_at` |
| F-10 | Typed event catalogue | SMS Gate | Our status contract |
| F-11 | QR pairing UX | TextBee (ZXing) | Enrolment-code entry convenience only |
| F-12 | `libphonenumber` | SMS Gate | E.164 handling (cloud remains authoritative) |

---

## G. Security risks

### G.1 Risks visible in the reference projects

| # | Risk | Where | Our position |
| --- | --- | --- | --- |
| **G-1** | **A build variant that enables cleartext traffic** | SMS Gate ("insecure" build) | **Never.** No variant may disable TLS validation. Enforce by network security config **and** a build-time check |
| **G-2** | **HTTP server listening on the device** | SMS Gate local-server mode | **Never.** Device-initiated connections only |
| **G-3** | **Replayable bearer credentials** | Both | Keystore proof-of-possession instead |
| **G-4** | **`READ_SMS`** — access to the whole inbox | SMS Gate | Never requested |
| **G-5** | **Exported broadcast receivers** | Both | Export only where required; validate every broadcast; prefer runtime registration |
| **G-6** | **Third-party analytics/crash reporting on a PII-handling device** | TextBee (Firebase Analytics + Crashlytics) | **None on the gateway** |
| **G-7** | Message history stored on the device | Both (Room entities) | Destination + body only, purged after confirmation |

### G.2 Risks inherent to our own design (unchanged, restated)

Physical SIM possession permits sending outside our app entirely; a single
device is a single point of failure; sideloaded distribution weakens integrity
guarantees; certificate pinning can brick the fleet on mis-rotation. All are
already carried in `SMS_GATEWAY_SECURITY_MODEL.md` §10.

---

## H. Technical unknowns requiring real-device testing

Nothing in this research closed a single **NEEDS VERIFICATION** item. Reading
two projects' source told us what *they attempt*, never what *our device and
carrier do*.

| # | Unknown | Method | Register |
| --- | --- | --- | --- |
| H-1 | Do delivery reports arrive at all on our SIM? | Real send to a staff handset | V1 |
| H-2 | Per-part delivery reports for multipart? | 4-segment send | V2 |
| H-3 | Outgoing-SMS guard value on our device | Device inspection + controlled ramp | V3 |
| H-4 | Carrier fair-use thresholds | **Written enquiry — do not probe empirically** | V4 |
| H-5 | Android 15+ restricted-settings unlock flow and reset behaviour | Fresh sideload + forced OS update | V5 |
| H-6 | Play policy applicability / distribution method | Policy review | V6 |
| H-7 | Doze / OEM battery behaviour over days | 72 h+ soak | V7 |
| H-8 | SMS received while offline — delivered on reconnect? | Power-off test | V8 |
| H-9 | Prepaid balance readable without USSD? | Device test | V9 |
| H-10 | Device reads its own MSISDN reliably? | Device test | V10 |
| H-11 | Multipart inbound reassembly | 500-char inbound | V11 |
| H-12 | Enqueue→send latency | 100-message run | V12 |
| H-13 | Dual-SIM subscription selection | If hardware supports | V13 |
| H-14 | Inbound billing to customer | **Written enquiry** | V14 |
| H-15 | Large SMS-database behaviour | Soak | V15 |
| H-16 | Hardware-backed Keystore availability | Key attestation | V-Keystore |
| **H-17** | **Does a foreground service of type `dataSync` survive multi-day operation on our OEM?** | Soak | **New — add to register** |
| **H-18** | **Does the restricted-settings flag survive an OTA update on our device?** | Forced OS update during soak | **New — add to register** |

> **H-18 is new and material.** Secondary sources say the flag *can* reset on
> major OS updates. If it does on our device, an unattended OTA is a silent
> total outage, and D-1's mitigation (permission status in every heartbeat)
> becomes load-bearing rather than defensive.

---

## I. Recommended technology stack for our Android gateway

| Layer | Choice | Why |
| --- | --- | --- |
| Language | **Kotlin** | Both references; the platform default |
| Min / target SDK | **minSdk 26, targetSdk latest stable** | The device is ours — no legacy reach needed; 26 gives modern FGS and job scheduling |
| UI | **Views + Material**, a few screens | Status and diagnostics only. Compose is fine but adds build weight for ~3 screens |
| Persistence | **Room** | Outbox, dedup ledger, inbound spool, logs. Both references use it |
| Background | **WorkManager** + **one** foreground service (`dataSync`) | Constraint-aware retry with OS-managed backoff |
| HTTP | **OkHttp + Retrofit** | Simplest correct client; certificate pinning is first-class in OkHttp |
| Serialization | **kotlinx.serialization** | Strict, no reflection |
| DI | **Hilt** (or Koin) | Testability; Koin if lighter weight is preferred |
| Crypto | **Android Keystore** (Ed25519/EC), `EncryptedSharedPreferences` | Non-exportable device key (E-2) |
| Phone numbers | **libphonenumber** | E.164 handling; cloud remains authoritative |
| Push (optional) | **FCM as a wake hint only** | Never the sole path |
| Logging | Own bounded, masked store + truncation worker | AG-14 |
| Testing | JUnit + Robolectric + **instrumented tests on the real device** | The register (§H) can only close on hardware |
| Analytics / crash | **None** | G-6 |
| Distribution | **Signed APK, internal distribution** | Play policy likely forecloses store distribution (V6) |

**Deliberately not adopted:** Ktor server on device (G-2), Firebase Analytics /
Crashlytics (G-6), MMS libraries (N-4), any third-party gateway SDK.

---

## J. Implementation boundary — Android vs RTS Cloud

### J.1 The rule

> **The Android application is only an SMS transport gateway.**
> It executes explicit, already-authorised instructions and reports what
> happened. It makes no decisions about who is messaged, why, or what is said.

### J.2 The boundary

| Concern | Android gateway | RTS Cloud |
| --- | --- | --- |
| Send an SMS to a given number | ✅ | — |
| Receive an SMS and upload it verbatim | ✅ | — |
| Report sent/delivered/failed status | ✅ | — |
| Persist an outbound queue | ✅ | — |
| Dedup by `message_id` | ✅ *(and cloud-side too)* | ✅ |
| Retry transport failures | ✅ | — |
| Pacing (safety limit) | ✅ | Limits set by cloud config |
| Report device health / heartbeat | ✅ | Interprets it |
| Detect SIM change and stop | ✅ | Suspends the device |
| Authenticate itself | ✅ | Issues and revokes credentials |
| **RTS risk scoring** | ❌ | ✅ |
| **Customer/message classification** | ❌ | ✅ |
| **Pancake integration** | ❌ | ✅ |
| **AI of any kind** | ❌ | ✅ (tool-mediated) |
| **Order lifecycle logic** | ❌ | ✅ |
| **SMS template rules / rendering** | ❌ | ✅ |
| **Cancellation policy** | ❌ | ✅ |
| **Address-correction logic** | ❌ | ✅ |
| Suppression / consent / frequency caps | ❌ | ✅ |
| Quiet hours *(note: SMS Gate puts this on-device — we do not)* | ❌ | ✅ |
| Recipient selection | ❌ | ✅ |
| Order data of any kind | ❌ | ✅ |

### J.3 The test for any proposed device feature

> **If it would produce a different message, a different recipient, or a
> different decision — it belongs in the cloud.**
> If it only affects *whether and when the bytes leave the radio* — it may live
> on the device.

By that test, SMS Gate's "working hours" scheduler is a **cloud** concern
(it changes whether a customer is messaged), while its **rate limiting** is a
**device** concern (it only affects transport timing). Two superficially similar
features land on opposite sides of the boundary, which is why the test is stated
rather than assumed.

### J.4 Why this is enforced structurally

The device receives a destination and a rendered body, with **no `order_id` and
no customer record** (AG-4.4). It therefore *cannot* implement order logic even
if someone tried — the inputs are not present. The boundary is a property of the
API contract, not a coding convention.

---

## Attribution and licence position

| | |
| --- | --- |
| TextBee | MIT — `github.com/textbee/textbee` |
| SMS Gate | Apache-2.0 — `github.com/capcom6/android-sms-gateway` |

**Neither project is a dependency. No code has been copied.** This document
records architectural *observations* — permission sets, component boundaries,
the sent/delivered receiver pattern — which are facts about the Android platform
rather than protected expression.

**If code from either were ever adopted**, written owner approval is required
first, and the applicable licence obligations attach: attribution and licence
text for MIT; attribution, licence text, `NOTICE` propagation and a statement of
modifications for Apache-2.0. A `THIRD_PARTY_NOTICES` file would then become
mandatory.

---

## Summary — the five things this research changed

1. **Neither reference implements the dedup ledger** our design calls its most
   important correctness property. We build and test it ourselves, and we do not
   assume a proven pattern exists (§2.14).
2. **Both projects avoid the default-SMS-app role**, confirming we should too —
   a useful negative result that removes a whole class of complexity (§2.7).
3. **Both converge on the same delivery-report mechanism**, which validates our
   approach while leaving the carrier question completely open (§2.8).
4. **SMS Gate ships an "insecure" cleartext build variant and a device-side HTTP
   server.** Both are exactly what we must not do, and seeing them named makes
   the prohibition concrete rather than theoretical (§G-1, §G-2).
5. **The Android 15 restricted-settings reset risk is real enough to design
   around**, which promotes permission-status heartbeating from a nice-to-have
   to a core reliability control (§D-1, §H-18).

**Nothing here modifies the approved architecture.** Two verification items
(H-17, H-18) are proposed as additions to the existing register.
