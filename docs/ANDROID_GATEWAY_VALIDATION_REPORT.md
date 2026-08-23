# Android Gateway — Validation Report

**RTS Prevention Platform** — build validation and verification readiness

| | |
| --- | --- |
| **Document version** | 1.7 |
| **Validation performed** | 2026-08-23 |
| **Change in 1.1** | Two-stage physical validation recorded: stage 1 may use a non-SMART PH SIM (Globe/DITO); stage 2 requires the SMART SIM. Adds F-8 (on-device environment stamp) |
| **Change in 1.2** | **FIX-C5 approved and applied** as F-9: `sim_operator_name` / `sim_operator_numeric` added to the heartbeat contract, diagnostic only. Tests 96 → 113 |
| **Change in 1.7** | §2.11 - second launch crash: Room queried on the main thread by the diagnostic screen, and the same defect in the foreground service. Both fixed off-thread; `allowMainThreadQueries` deliberately not used |
| **Change in 1.6** | **V-BUILD closed** - APK built and installed on an Android 13 device. §2.10: first launch crashed on placeholder certificate pins; fixed without weakening TLS; V-LAUNCH added |
| **Change in 1.5** | §2.8 AndroidX opt-in added (Jetifier deliberately not enabled); §2.9 the Kotlin double-load warning investigated and documented as benign |
| **Change in 1.4** | §2.7 — root-declared Kotlin JVM plugin identified as the cause of the `kotlin.android` resolution failure on the owner's machine; root plugins block removed |
| **Change in 1.3** | V-BUILD re-investigated (§2.6, §2.8): still blocked, `maven.google.com` now reachable but redirect-only; Maven Central and Ubuntu SDK ruled out; static pre-build audit clean; prerequisites documented separately |
| **Subject** | `android-gateway/` at commit `7834236`, plus fixes committed with this report |
| **Android APK** | **BUILT 2026-08-23** on the owner's Windows machine and installed on an Android 13 handset (§2.10). Still not buildable in this environment - see §2 |
| **Automated tests** | **113 tests, 0 failures** (`:gateway-core:test`) |
| **Verdict** | **Core logic validated. The APK builds and installs. First launch crashed on placeholder certificate pins (§2.10); fixed, re-test pending as V-LAUNCH.** |

---

## Contents

1. [Requirements audit](#1-requirements-audit)
2. [Android build attempt](#2-android-build-attempt)
3. [Pinned toolchain versions](#3-pinned-toolchain-versions)
4. [Device-side safety review](#4-device-side-safety-review)
5. [Code fixes applied](#5-code-fixes-applied)
6. [Test results](#6-test-results)
7. [Known limitations](#7-known-limitations)
8. [Verdict and next step](#8-verdict-and-next-step)

---

## 1. Requirements audit

Audited against `SMS_GATEWAY_ARCHITECTURE.md`, `ANDROID_GATEWAY_REQUIREMENTS.md`,
`SMS_GATEWAY_API_CONTRACT.md`, `SMS_GATEWAY_SECURITY_MODEL.md`,
`SMS_GATEWAY_TEST_PLAN.md`, `ANDROID_GATEWAY_IMPLEMENTATION.md` and
`ANDROID_GATEWAY_REFERENCE_RESEARCH.md`.

**No requirement was modified.** Where the implementation diverged, it was
changed to match the requirement (§5), not the other way round.

Legend — **IMPL** implemented and unit-tested · **PART** partially implemented ·
**MISS** missing · **DEP** correct in code but dependent on unverified
Android/carrier behaviour.

### 1.1 Capability requirements (AG-1 … AG-15)

| ID | Requirement | Status | Note |
| --- | --- | --- | --- |
| AG-1.1 | Send via device SIM | **DEP** | `SmsSender` uses `SmsManager`. Untested on hardware |
| AG-1.2 | Multipart as one logical message | **DEP** | `divideMessage` + `sendMultipartTextMessage` |
| AG-1.3 | Per-message outcome | **IMPL** | `SendStatusReceiver` → `FailureClassifier` |
| AG-1.4 | Local pacing below platform + carrier limits | **IMPL** | `Pacer`; counts **segments**, not messages |
| AG-1.5 | Never originate a message | **IMPL** | No code path produces a send without a leased `message_id` |
| AG-1.6 | Never modify body | **IMPL** | `SmsSender` sends `entry.body` verbatim |
| AG-1.7 | Explicit SIM subscription | **MISS — deliberate** | Multi-SIM out of MVP scope; `READ_PHONE_STATE` not requested |
| AG-2.1 | Receive SMS | **DEP** | `SmsReceivedReceiver` on `SMS_RECEIVED` |
| AG-2.2 | Multipart reassembly | **PART / DEP** | Fragments in one broadcast are joined; cross-broadcast reassembly is **not** implemented (V11) |
| AG-2.3 | Persist before upload | **IMPL** | `InboundCapture` writes to Room, then schedules upload |
| AG-2.4 | Stable `device_message_id` | **IMPL** | `Ids.deviceMessageId` |
| AG-2.5 | Capture sender, body, timestamp | **IMPL** | — |
| AG-2.6 | Retry upload until acknowledged | **IMPL** | `InboundUploadWorker`; removed only on cloud ack |
| AG-2.7 | Never alter inbound content | **IMPL** | Asserted by test |
| AG-2.8 | Capture messages received while offline | **DEP** | Depends on network retention (V8) |
| AG-3.1 | Sent-intent callbacks | **IMPL** | — |
| AG-3.2 | Delivery-intent callbacks | **DEP** | Registered; whether reports arrive is V1 |
| AG-3.3 | `DELIVERY_UNKNOWN` as normal | **IMPL** | Store-backed settlement; no failure reason attached |
| AG-3.4 | Multipart aggregation | **IMPL** | Any failed part fails the message |
| AG-3.5 | Platform error code + reason | **IMPL** | — |
| AG-4.1–4.3 | Carry `message_id` / `correlation_id` unchanged | **IMPL** | — |
| AG-4.4 | **No order/customer data on device** | **IMPL** | Enforced by type shape *and* `PayloadGuard`; 2 tests |
| AG-5.1–5.4 | Persistent queue, survives restart, depth reported | **IMPL** | Room; `insertIfAbsent` is atomic |
| AG-5.5 | Honour `expires_at` | **IMPL** | Rejected on arrival and expired in queue |
| AG-5.6 | Bounded queue, backpressure | **IMPL** | `REJECTED_QUEUE_FULL` |
| AG-6.1–6.4 | Backoff, transient/permanent split, cap | **IMPL** | Unknown code → permanent (fail closed) |
| AG-6.5 | **Never blind-retry a possibly-sent message** | **IMPL** | `SEND_INDETERMINATE`; 1 test |
| AG-7.1–7.5 | **Persistent dedup ledger** | **IMPL** | Queue row *is* the ledger; 5 tests |
| AG-8.1–8.4 | Heartbeat, on state change, while unhealthy | **PART** | Periodic + poll-loop heartbeat present; **an immediate heartbeat on state change is not implemented** |
| AG-8.5 | Prepaid balance | **MISS — deliberate** | Reported unavailable (V9) |
| AG-9.1–9.4 | Offline detection, queue while offline, drain on reconnect | **PART** | Drain and queueing implemented; **`offline_duration_seconds` is hardcoded to 0** |
| AG-10.1–10.7 | Keystore auth, no exported key, rotation, stop on revoke | **IMPL** | `DeviceKeyStore`, `AuthState` |
| AG-11.1–11.5 | TLS, no disable, pinning, fail closed | **IMPL** | No cleartext variant exists |
| AG-12.1–12.5 | Enrolment code, self-test, no auto-activation | **PART** | Enrolment + re-enrolment guard implemented; **the self-test endpoint (`POST /v1/gateway/self-test`) is not called by the app** |
| AG-13.1–13.3 | SIM identity, detect change, stop sending | **IMPL** | Now also enforced pre-send (§5, F-2) |
| AG-13.4 | Report MSISDN advisory | **MISS — deliberate** | Sends `null` (V10) |
| AG-13.5 | Fingerprint + version in heartbeat | **IMPL** | — |
| AG-14.1–14.6 | Masked, bounded local audit log | **IMPL** | `LogStore` + `Redaction` |
| AG-15.1–15.3 | Unique id, only own leases, brand assignment | **IMPL** | — |
| AG-15.4 | SIM subscription selection | **MISS — deliberate** | Out of MVP scope |
| AG-15.5 | **No rotation/anti-detection capability** | **IMPL** | Absent as a capability, asserted by inspection |

### 1.2 API contract conformance

| Contract § | Item | Status |
| --- | --- | --- |
| §1.1 | Required headers incl. `Idempotency-Key` on every POST | **IMPL** |
| §2 | Challenge → sign → token | **IMPL** |
| §3 | Error envelope; unknown code non-retryable | **IMPL** |
| §5.1 | Enrolment; **hash** not raw SIM id | **IMPL** |
| §5.2 | Self-test endpoint | **MISS** — endpoint defined, app does not call it |
| §6.1 | Lease with `max`/`wait` | **IMPL** |
| §6.2 | Every `ack_result` value | **IMPL** |
| §7 | Heartbeat payload | **PART** — `signal_strength_level`, `offline_duration_seconds` are stubs |
| §8 | Inbound upload, verbatim body | **IMPL** |
| §9 | All `message_status` values | **IMPL** (plus `SEND_INDETERMINATE`) |
| §11.8 | Unknown enum → `UNKNOWN`, raise event | **IMPL** (fixed — §5, F-7) |
| §11.9 | Commands cannot carry content | **IMPL** |

**Contradiction found and recorded, not silently resolved:** the contract's
§10 `message_status` enumeration does **not** include `SEND_INDETERMINATE`,
which this implementation emits for a send interrupted by process death. The
value is required by AG-6.5 (never blind-retry a possibly-sent message) and
there is no contract-legal status that expresses "outcome unknown". **The cloud
must accept it, and the contract needs amending.** Raised as **FIX-C1** below;
not applied here because amending an approved contract is the owner's call.

### 1.3 Test plan conformance

All 20 required test areas from `SMS_GATEWAY_TEST_PLAN.md` L0–L3 are covered by
the 96 automated tests. **L4 (device capability), L5 (soak) and L6 (pilot) have
not been run** — they require hardware.

---

## 2. Android build attempt

### 2.1 What was attempted

```
cd android-gateway
echo "sdk.dir=/tmp/fake-sdk" > local.properties   # force :app into the build
gradle :app:assembleDebug
```

### 2.2 Exact result — the build FAILED

```
FAILURE: Build failed with an exception.

* Where:
Build file '.../android-gateway/app/build.gradle.kts' line: 11

* What went wrong:
Plugin [id: 'com.android.application', version: '8.7.3'] was not found in any
of the following sources:

- Gradle Core Plugins (plugin is not in 'org.gradle' namespace)
- Included Builds (No included builds contain this plugin)
- Plugin Repositories (could not resolve plugin artifact
  'com.android.application:com.android.application.gradle.plugin:8.7.3')
  Searched in the following repositories:
    Gradle Central Plugin Repository
    MavenRepo
    Google

BUILD FAILED in 13s
```

**No APK was produced. There is no APK path to report.**

### 2.3 Root cause — an environment restriction, not a code defect

The failure occurs at **plugin resolution**, before any Android SDK is needed.
Two independent blockers were confirmed by direct probe:

| Host | Required for | Result |
| --- | --- | --- |
| `maven.google.com` | Android Gradle Plugin, AndroidX, Room, WorkManager artifacts | **403 — CONNECT rejected** |
| `dl.google.com` | Android SDK platform, build-tools, command-line tools | **403 — CONNECT rejected** |

The egress proxy's own diagnostics record these verbatim:

```json
{ "kind": "connect_rejected",
  "detail": "gateway answered 403 to CONNECT (policy denial or upstream failure)",
  "host": "dl.google.com:443" }
```

Per the proxy documentation a 403 CONNECT is an **organization egress policy
denial**, which must be reported rather than routed around. It was not
circumvented. Maven Central and the Gradle Plugin Portal are reachable, which
is why `:gateway-core` builds and tests normally.

### 2.4 Exact missing dependencies

| Missing | Version required | Source |
| --- | --- | --- |
| Android Gradle Plugin | **8.7.3** | `maven.google.com` |
| Android SDK Platform | **API 35** | `dl.google.com` |
| Android SDK Build-Tools | **35.0.0** | `dl.google.com` |
| Android SDK Platform-Tools | latest (for `adb`) | `dl.google.com` |
| AndroidX / Room / WorkManager / security-crypto | see version catalog | `maven.google.com` |

### 2.5 What an operator must run on a machine with the Android SDK

```bash
# 1. Install the SDK (Android Studio, or command-line tools)
sdkmanager "platforms;android-35" "build-tools;35.0.0" "platform-tools"

# 2. Point the build at it
cd android-gateway
echo "sdk.dir=$HOME/Android/Sdk" > local.properties     # or export ANDROID_HOME

# 3. Confirm :app is now included — it is excluded when no SDK is detected
./gradlew projects            # expect :gateway-core AND :app

# 4. Core logic first (must pass before the APK matters)
./gradlew :gateway-core:test

# 5. Build the debug APK
./gradlew :app:assembleDebug

# Expected artifact:
#   android-gateway/app/build/outputs/apk/debug/app-debug.apk

# 6. Lint and unit tests for the Android module
./gradlew :app:lintDebug :app:testDebugUnitTest
```

> **Do not treat the APK as working until step 5 actually produces it.**
> Nothing in this report asserts the Android module compiles. It has never
> been compiled anywhere.

**Expected first-compile risks**, given the module has never been through a
compiler: unresolved imports, Room KSP schema errors, view-binding class names
(`ActivityDiagnosticBinding` is generated from `activity_diagnostic.xml` — the
name must match), and `ksp { }` block placement inside `android { }`. These are
ordinary first-build fixes, not design problems, but they are **unbudgeted
work** an operator should expect.

### 2.6 Re-investigated 2026-08-23 — still blocked, one detail changed

V-BUILD was re-investigated on the owner's instruction. The conclusion is
unchanged — **no APK exists** — but the network picture is now more precise, and
one measurement in §2.3 has moved:

```
dl.google.com          curl: (56) CONNECT tunnel failed, response 403
maven.google.com       301  ->  https://dl.google.com/dl/android/maven2/...
services.gradle.org    200
repo.maven.apache.org  200
```

`maven.google.com` now completes a TLS connection where it previously returned
403 at CONNECT. That changes nothing in practice: it serves **only HTTP 301
redirects** to `dl.google.com`, which is still denied, so every artifact fetch
ends at the same wall. Reaching one host without the other is worth nothing.

Two further routes were checked and ruled out rather than assumed:

| Alternative | Finding | Verdict |
| --- | --- | --- |
| AGP from **Maven Central** | `com/android/tools/build/gradle/` lists versions up to **2.3.0** (2017); `8.7.3` returns **404**. `aapt2` is absent entirely | Not a source for a modern build |
| **Ubuntu-packaged SDK** (`apt install android-sdk`) | Candidate `28.0.2+9`; the only packaged platform is `android-sdk-platform-23` (Android 6.0), build-tools 28 | Six major versions short of `compileSdk 35` |

Downgrading the pins to what is reachable would produce a **different
application** than the one intended for the phone — a green build of something
else. The pins stay; the build happens elsewhere.

The exact toolchain, install steps, expected APK path and closure criteria are
now in
[`ANDROID_GATEWAY_BUILD_PREREQUISITES.md`](ANDROID_GATEWAY_BUILD_PREREQUISITES.md).

### 2.7 Kotlin plugin resolution failure, found on a real SDK machine

The owner reached plugin resolution on Windows 11 with a complete toolchain
(JDK 17.0.20, Gradle 8.11.1, SDK 35, build-tools 35.0.0, Kotlin 2.1.0,
KSP 2.1.0-1.0.29) and hit:

```
Error resolving plugin [id: 'org.jetbrains.kotlin.android', version: '2.1.0']
> The request for this plugin could not be satisfied because the plugin is
  already on the classpath with an unknown version, so compatibility cannot
  be checked.
```

**Cause: the root `build.gradle.kts` declared `alias(libs.plugins.kotlin.jvm)
apply false`.**

`apply false` suppresses *application*, not *loading*. The plugin was resolved
onto the root buildscript classpath, which every subproject inherits. The
non-obvious part is why that affected an *Android* plugin: both marker POMs
resolve to the same artifact —

```
org.jetbrains.kotlin.jvm.gradle.plugin:2.1.0     -> org.jetbrains.kotlin:kotlin-gradle-plugin:2.1.0
org.jetbrains.kotlin.android.gradle.plugin:2.1.0 -> org.jetbrains.kotlin:kotlin-gradle-plugin:2.1.0
```

and that jar (`kotlin-gradle-plugin-2.1.0-gradle85.jar`, the one named in the
owner's `--info` log) carries `META-INF/gradle-plugins` descriptors for **both**
`org.jetbrains.kotlin.jvm.properties` and
`org.jetbrains.kotlin.android.properties`. Loading it at the root for
`:gateway-core` therefore placed the Kotlin **Android** plugin on `:app`'s
classpath at an unknown version, so `:app`'s versioned request could not be
satisfied.

Verified two ways, not inferred:

1. Both marker POMs were fetched from Maven Central and shown to depend on the
   same artifact; the jar was downloaded and its plugin descriptors listed.
2. A minimal two-module reproduction (root declaring `kotlin.jvm … apply false`,
   a subproject requesting `kotlin.android` **with** a version) produced the
   owner's error verbatim, with no Android SDK and no AGP involved — proving the
   cause is the root declaration, not anything Android. Removing the root block
   made the same subproject resolve and apply the plugin, failing afterwards
   only with *"'kotlin-android' plugin requires one of the Android Gradle
   plugins"* — which `:app` does apply.

**Fix: the root build file now declares no plugins at all.** Each module
declares what it needs with the version from its catalog alias. See
[`ANDROID_GATEWAY_BUILD_PREREQUISITES.md`](ANDROID_GATEWAY_BUILD_PREREQUISITES.md)
§4.2.

This also reinforces the existing rule about the Android plugins: nothing goes
in the root, so `:gateway-core:test` still runs on a machine with no Android
toolchain.

**V-BUILD remains open.** This removes one blocker on the owner's machine; it
does not produce an APK, and no APK has been produced anywhere.

### 2.8 AndroidX opt-in missing

With plugin resolution fixed, the Windows build reached the Android module and
stopped at `:app:dataBindingMergeDependencyArtifactsDebug`:

```
Configuration :app:debugRuntimeClasspath contains AndroidX dependencies,
but the android.useAndroidX property is not enabled.
```

`android-gateway/gradle.properties` held four lines — JVM args, parallel,
caching, Kotlin code style — and **no `android.*` property at all**. There was
no conflicting or partial AndroidX configuration to reconcile: the file simply
predates the Android module ever being configured by AGP, and AndroidX is
opt-in.

Fixed by adding `android.useAndroidX=true`. **Jetifier was not enabled**: it
rewrites legacy `com.android.support:*` artifacts, and this dependency graph is
AndroidX-native (`androidx.*` plus `com.google.android.material`, itself
AndroidX). Turning it on would add a bytecode-rewriting pass over every
dependency for no benefit, and would insert a transformation between the
audited source of a library and what ships on the device. If a legacy artifact
ever appears, AGP names it and the decision can be revisited — recorded in
`gradle.properties`, not assumed.

### 2.9 The Kotlin "loaded multiple times" warning

The same build warns that the Kotlin Gradle Plugin is loaded in both `:app` and
`:gateway-core`. **The warning is accurate — it really is loaded twice — and it
is benign here.**

Gradle keys a plugin classloader on a project's whole resolved plugin
classpath. `:gateway-core` requests `{kotlin.jvm}`; `:app` requests
`{com.android.application, kotlin.android, ksp, kotlin.plugin.serialization}`.
Different classpaths, two classloaders. Reproduced both ways in a scratch
build: identical plugin sets at the same version produce **no** warning;
different sets at the same version produce it verbatim.

What the warning guards against is **version skew** — two incompatible KGP
instances in one build. That cannot occur here: both are `2.1.0`, from the same
artifact, pinned once in `libs.versions.toml`. The cost is a second
classloader — memory and configuration time.

Its suggested remedy (move the plugin to the root project) is precisely what
caused the resolution failure in §2.7, so it is **not** followed. A narrower
variant — root declaring only the Kotlin plugins with `apply false`, versions
dropped from the subprojects, AGP still only in `:app` — was tested and does
silence it. Left unapplied: a cosmetic warning does not justify re-touching
plugin resolution during build bring-up. Documented in
[`ANDROID_GATEWAY_BUILD_PREREQUISITES.md`](ANDROID_GATEWAY_BUILD_PREREQUISITES.md)
§4.4.

### 2.10 Build succeeded - and the first launch crashed

The APK built on Windows 11 and installed on an Android 13 handset. **V-BUILD is
closed.** It then crashed during process start:

```
FATAL EXCEPTION: main
java.lang.RuntimeException: Failed to parse XML configuration from
    network_security_config
Caused by: android.security.net.config.XmlConfigSource$ParserException:
    Invalid pin digest
Caused by: java.lang.IllegalArgumentException: bad base-64
```

**Cause: literal placeholders where certificate pins belong.**
`res/xml/network_security_config.xml` contained

```xml
<pin digest="SHA-256">REPLACE_WITH_CURRENT_SPKI_PIN</pin>
<pin digest="SHA-256">REPLACE_WITH_BACKUP_SPKI_PIN</pin>
```

Both are invalid base64 - `_` is outside the alphabet, and the first is also
not a multiple of 4 characters (29). Android decodes every `<pin>` digest while
*parsing* this file, which happens before the `Application` object is
constructed, so the process dies before a line of our code runs. A valid digest
must decode to exactly 32 bytes for SHA-256.

The deeper fault is a design one, not a typo: **pins were specified in two
places, and one of them cannot express "not configured yet."** The platform XML
requires a syntactically valid pin or nothing at all; there is no "unset". The
OkHttp layer already reads pins from `config.xml`, where blank is a perfectly
good way to say "no pin". Keeping both meant the unrunnable representation was
guaranteed to ship.

**Fix, without weakening anything:**

| Kept | How |
| --- | --- |
| TLS mandatory in every variant | `base-config cleartextTrafficPermitted="false"` unchanged |
| No cleartext, no debug override | No `debug-overrides` element exists, in any variant |
| System trust anchors only | Unchanged - a user-installed CA cannot intercept gateway traffic |
| Certificate pinning | Enforced in OkHttp (`CertificatePinner`), gated on `BuildConfig.PIN_CERTIFICATES`: off in debug, **on in release** |
| The two-pin model | `CertificatePinner` adds current + backup from `config.xml`; one pin is still refused as a fleet-wide single point of failure |

What changed: the placeholder `<pin-set>` and its `<domain-config>` were removed
from the XML. No pin value was invented, none was replaced with a dummy, and
nothing was disabled. The platform-level pin block remains in the file **as a
comment**, with the `openssl` command that generates a real pin, to be
uncommented when real pins exist - two independent pinning layers are better
than one, since the XML layer covers every HTTP stack in the process rather
than only OkHttp.

**Runtime prerequisites this exposes** (recorded rather than worked around):

1. **A release build with blank pins in `config.xml` ships unpinned.** TLS
   validation and the cleartext ban still hold, but any system-trusted CA would
   be accepted. Both pins must be filled, and the XML layer re-enabled, before
   a release is cut. Stated at the top of `config.xml`.
2. **A self-signed development certificate will not work.** Only the system CA
   store is trusted and there is no debug override - by design. The development
   cloud needs a publicly trusted certificate, or a tunnel through a host that
   has one.
3. Neither is a blocker for the current gateway launch, which makes no network
   call before reaching the diagnostic screen.

Tracked as **V-LAUNCH** in the verification register.

### 2.11 Second launch crash: Room on the main thread

With the pin placeholders gone, the network-security config parsed and the app
got as far as drawing its screen, then died:

```
FATAL EXCEPTION: main
java.lang.RuntimeException: Unable to resume activity {DiagnosticActivity}
Caused by: java.lang.IllegalStateException: Cannot access database on the main
    thread since it may potentially lock the UI for a long period of time.
  at androidx.room.RoomDatabase.assertNotMainThread
  at OutboxDao_Impl.sendableCount
  at RoomMessageStore.sendableCount        (GatewayDatabase.kt:188)
  at SyncCoordinator.localHealth           (SyncCoordinator.kt:261)
  at GatewayApplication.currentHealth      (GatewayApplication.kt:198)
  at DiagnosticActivity.refresh            (DiagnosticActivity.kt:57)
  at DiagnosticActivity.onResume           (DiagnosticActivity.kt:54)
```

**A real defect in our code, and Room is right.** `refresh()` read queue depth,
health and last-inbound time synchronously while painting the screen. A UI that
blocks on a database freezes whenever the database is busy - which, on this
device, is exactly when a queue is draining.

**The same bug sat in `GatewayForegroundService`**, one step further along:
`startForegroundCompat()` called `currentHealth()` and `pendingOutboundCount()`
from `onCreate`/`onStartCommand`, both main-thread. Fixing only the activity
would have moved the crash to the moment the service starts - which is
immediately after enrolment, and on every boot.

**Fixes**

| Component | Change |
| --- | --- |
| `DiagnosticActivity` | `refresh()` splits into `collectSnapshot()` on the existing background executor and `render()` on the main thread. Every value is formatted off-thread; the render method touches no storage. Adding a field to the screen can no longer reintroduce the crash |
| `GatewayForegroundService` | The notification is built from a cached `lastSafe`/`lastDetail` pair so `startForeground` stays synchronous and instant - it must be, or the OS kills the process - then health is read on the background executor and the notification updated in place via `NotificationManager.notify` with the same id |

**`allowMainThreadQueries()` was not used.** It is the one-line version of this
fix and it is the wrong one: it silences the check that just caught a real
defect, and leaves the UI free to block on storage.

The service's cached health starts at **not operating**. The shade must never
claim the gateway is running before anything has confirmed that it is - the
same fail-closed default the send path uses.

### 2.12 Static pre-build audit

Since the module cannot be compiled here, the mechanically checkable parts were
audited instead — view-binding fields against layout ids, manifest components
against real classes, every `R.*` reference against the resources that exist,
every version-catalog alias against the catalog, and the AGP/Gradle/JDK and
Kotlin/KSP compatibility pairs. **No defects were found.** Full table in the
prerequisites document §7.

This narrows the first-build risk; it does not remove it, and it closes
nothing. A static audit cannot see an unresolved import or a Room annotation the
processor rejects. **The APK is still unbuilt and `:app` is still unverified.**

---

## 3. Pinned toolchain versions

All versions are now exact pins in
[`android-gateway/gradle/libs.versions.toml`](../android-gateway/gradle/libs.versions.toml).
**No `+`, no version range, no `latest.release` anywhere in the project.**

| Component | Pinned version | Rationale |
| --- | --- | --- |
| **compileSdk** | **35** (Android 15) | Compile against what we target — no more |
| **targetSdk** | **35** (Android 15) | See below. Never auto-advanced |
| **minSdk** | **26** (Android 8.0) | Modern foreground-service and job-scheduling semantics. The device is ours, so older reach has no value |
| **Build-Tools** | **35.0.0** | Matches compileSdk |
| **Android Gradle Plugin** | **8.7.3** | Requires Gradle 8.9+ and JDK 17+ |
| **Kotlin** | **2.1.0** | KSP pin must match exactly |
| **KSP** | **2.1.0-1.0.29** | Room annotation processing |
| **Gradle** | **8.11.1** | Pinned by the wrapper (`gradlew`), added in this pass |
| **JDK (build)** | **17 minimum**; 21 used here | AGP 8.7 requires 17+ |
| **JVM bytecode target** | **17** | Both modules |

### 3.1 Why `targetSdk` is not chased

`targetSdk` is a **behavioural contract**, not a compatibility badge. Raising it
opts the app into new platform behaviour — background execution limits,
permission semantics, foreground-service rules.

For an unattended SMS gateway, a silent behavioural change is an outage nobody
notices until messages stop arriving. Android 15 already hard-restricts SMS
permissions for sideloaded apps; a future release could restrict further.

**Upgrade procedure:** change the pin in the catalog → rebuild → re-run the full
core suite → **re-run the physical device checklist** before the device carries
traffic again. Never automatically.

### 3.2 Wrapper added

`./gradlew` now pins Gradle itself, so the build no longer depends on whatever
Gradle happens to be installed. Verified working: `Gradle 8.11.1`, JVM 21.0.10.

---

## 4. Device-side safety review

Each scenario was traced through the code. **Six fail-open gaps were found and
fixed** (§5); the rest were already correct.

| # | Scenario | Before | After |
| --- | --- | --- | --- |
| 1 | **Accidental duplicate SMS** | Safe — atomic `insertIfAbsent`; queue row is the ledger | Unchanged. 5 tests |
| 2 | **SMS sent after expiration** | Safe — rejected on arrival and expired in queue | Unchanged |
| 3 | **SMS sent after device deactivation** | **UNSAFE** — `maySend` defaulted to `true`, so a device that rebooted while suspended resumed sending from its local queue | **Fixed (F-1).** Defaults to `false`; sending begins only after the cloud confirms `ACTIVE` in this session |
| 4 | **SMS sent after cloud auth failure** | **UNSAFE** — auth failure halted *polling* but not *sending*; queued messages kept going out | **Fixed (F-3).** A halted device disables sending |
| 5 | **SMS sent after permission revocation** | **UNSAFE** — no pre-send permission check; the send threw and was classified TRANSIENT, so it retried | **Fixed (F-2).** `SendGate` blocks selection |
| 6 | **SMS sent when SIM unavailable** | **UNSAFE** — same gap | **Fixed (F-2)** |
| 7 | **SMS sent after queue corruption** | Safe — unknown persisted state maps to `INDETERMINATE` (terminal, not sendable) | Unchanged |
| 8 | **SMS sent after process death** | Safe — `SENDING` rows become `SEND_INDETERMINATE`, never resent | Unchanged. 1 test |
| 9 | **SMS sent after device reboot** | **PARTLY UNSAFE** — pacing state was in-memory, so a reboot allowed an immediate full-window burst, the exact behaviour the Android guard punishes | **Fixed (F-5).** Pacer rehydrates from persisted send history |
| 10 | **Insecure fallback after TLS failure** | Safe — every failure becomes `Unreachable`; work stays queued; no fallback path exists | Unchanged |
| 11 | **Certificate pinning failure** | Safe — fails closed; two pins + expiry configured | Unchanged |
| 12 | **Cloud command injection** | Safe — bounded content-free enum; unknown values could not previously be logged | **Improved (F-7).** Unknown commands pass through to be logged, then ignored |
| 13 | **Unauthorized device registration** | **UNSAFE** — `enrol()` could be called on an already-enrolled device, overwriting its identity and orphaning its queue and ledger | **Fixed (F-6).** Refused unless explicitly reset |

### 4.1 A gap that remains open

**Orphaned `SENT` rows after a restart** (found and fixed as F-4): delivery
settlement previously iterated an **in-memory** set, so every row sent before a
process death stayed `SENT` forever — never terminal, never reported, invisible
to the cloud. Settlement is now a store query.

This one is worth calling out because it was silent: nothing failed, nothing
logged, and the only symptom would have been message statuses that never
arrived.

---

## 5. Code fixes applied

| ID | Fix | Files | Tests |
| --- | --- | --- | --- |
| **F-1** | `SendCoordinator.maySend` defaults to **false** | `SendCoordinator.kt` | 3 |
| **F-2** | New `SendGate` — device preconditions (permissions, SIM, telephony) checked on **every** send selection, not once at startup | `SendCoordinator.kt`, `GatewayApplication.kt` | 3 |
| **F-3** | A halted device disables sending, not just polling | `SyncCoordinator.kt` | covered by F-1 tests |
| **F-4** | Delivery settlement queries the store instead of an in-memory set | `DeliveryAggregator.kt`, `MessageStore.kt`, `GatewayDatabase.kt`, `SendPipeline.kt` | 2 |
| **F-5** | Pacing window rehydrated from persisted send history at startup | `SendCoordinator.kt`, `MessageStore.kt`, `GatewayDatabase.kt` | 2 |
| **F-6** | Re-enrolment refused on an already-enrolled device | `SyncCoordinator.kt` | — (Android layer) |
| **F-7** | Unknown cloud commands pass through to be logged rather than dropped in the codec | `JsonCodec.kt` | 1 (existing) |
| **F-9** | `sim_operator_name` and `sim_operator_numeric` reported in the heartbeat — carrier attribution as diagnostic metadata (FIX-C5, approved 2026-08-23). Pure normalizer in core; Android reads the two values that need no `READ_PHONE_STATE` | `CarrierMetadata.kt` *(new)*, `Dtos.kt`, `JsonCodec.kt`, `PlatformState.kt` | **17** |
| **F-8** | Diagnostic screen shows a **Test environment** block — carrier (as the SIM reports it), handset make/model/build, Android release + API + patch level, and SIM configuration — so one screenshot is the environment stamp a physical test result needs | `PlatformState.kt`, `DiagnosticActivity.kt`, `activity_diagnostic.xml` | — (Android layer, **uncompiled**) |

> **F-8 is unverified code.** Like the rest of `app/`, it has never been
> compiled — V-BUILD is open. It adds no permission: `simOperatorName` and
> `simOperator` are readable without `READ_PHONE_STATE`, and everything else
> comes from `Build`. It reads no MSISDN (V10 stands) and displays no customer
> or order data. `activeModemCount` is guarded for API < 30.
>
> Why it exists: stage-1 validation may run on a Globe or DITO SIM, and the
> single most likely way to corrupt this project's evidence base is for a
> non-SMART observation to be filed later as a SMART one. Making the carrier
> visible on the screen the tester already screenshots is the cheapest
> available defence against that.

### 5.1 Fixes NOT applied — owner decisions

| ID | Issue | Why not applied |
| --- | --- | --- |
| **FIX-C1** | `SEND_INDETERMINATE` is emitted but is not in the contract's `message_status` enum (§1.2) | Amending an approved contract is the owner's call. The cloud must accept the value; the alternative — dropping it — would violate AG-6.5 |
| **FIX-C2** | Self-test endpoint (`POST /v1/gateway/self-test`) is never called | Requires deciding what constitutes a self-test pass. Currently the operator performs it manually per the checklist |
| **FIX-C3** | `offline_duration_seconds` and `signal_strength_level` are stubs | Needs a connectivity-history and a signal listener; both are additive, neither is a safety issue |
| **FIX-C4** | Heartbeat on significant state change (AG-8.2) is not implemented | Only periodic heartbeats exist. Detection latency for a revoked permission is therefore up to one heartbeat interval |

> **FIX-C5 was approved by the owner on 2026-08-23 and is applied** as F-9
> above. The contract change is additive and stays within `/v1/`: see
> [`SMS_GATEWAY_API_CONTRACT.md`](SMS_GATEWAY_API_CONTRACT.md) §7.1, including
> its backward-compatibility table for gateways that predate the field.

---

## 6. Test results

```
./gradlew :gateway-core:test        →  BUILD SUCCESSFUL
```

| Suite | Tests | Result |
| --- | --- | --- |
| `AckLossDeduplicationTest` | 5 | pass |
| `OutboundIntakeTest` | 13 | pass |
| `BoundaryAndSecurityTest` | 13 | pass |
| `AuthAndRegistrationTest` | 12 | pass |
| `HealthAndHeartbeatTest` | 12 | pass |
| `DeliveryStatusTest` | 11 | pass |
| **`FailClosedTest`** | **10** | **pass** |
| **`CarrierMetadataTest`** *(new — FIX-C5)* | **17** | **pass** |
| `RecoveryTest` | 8 | pass |
| `InboundNormalizationTest` | 7 | pass |
| `PacingTest` | 5 | pass |
| **Total** | **113** | **0 failures** |

**Android module tests (`:app:testDebugUnitTest`, `:app:connectedAndroidTest`)
could not be run** — the module does not build here (§2).

> **What passing tests do and do not prove.** They prove the transport logic is
> correct against its specification. They prove nothing about Android platform
> behaviour, carrier behaviour, or whether the Android module compiles. No
> verification-register item is closed by a green test run.

---

## 7. Known limitations

1. **The Android APK has never been compiled anywhere.** Expect first-build
   fixes (§2.5).
2. **No instrumented or Robolectric tests exist** for the Android layer.
3. **Multi-SIM is modelled but not implemented**; `READ_PHONE_STATE` is not
   requested and `subscription_hint` is ignored.
4. **Inbound multipart reassembly only handles fragments arriving in a single
   broadcast.** Cross-broadcast reassembly is not implemented (V11).
5. **Heartbeat is periodic only** — no immediate report on state change
   (FIX-C4), so a revoked permission may take up to one interval to surface.
6. **`offline_duration_seconds` and `signal_strength_level` are stubs.**
7. **Prepaid balance is never read** (V9); reported as unavailable.
8. **The SIM discriminator is coarse** — operator/name/country, not ICCID, to
   avoid `READ_PHONE_STATE`. It will not detect a swap between two SIMs on the
   same operator (V-SIM).
9. **FCM is not implemented.** Latency is bounded by the poll interval.
10. **19 verification items remain open.** None was closed by this pass.

---

## 8. Verdict and next step

**Core transport logic: validated.** 113 tests, 0 failures, including ten new
fail-closed tests covering gaps this audit found.

**Android layer: unverified by build**, and cannot be verified here. This is an
environment restriction, stated plainly rather than worked around.

**Not ready for a physical device.** The gate is §2.5 — an operator with an
Android SDK must produce the APK and resolve any first-compile errors. Only
then does the device checklist become runnable.

**Recommended order:**

1. Build the APK on a machine with the Android SDK (§2.5). Fix compile errors.
2. Decide FIX-C1 (contract amendment for `SEND_INDETERMINATE`).
3. Run [`ANDROID_GATEWAY_DEVICE_CHECKLIST.md`](ANDROID_GATEWAY_DEVICE_CHECKLIST.md)
   on a dedicated phone with staff test numbers. **Stage 1 may use a non-SMART
   Philippine SIM (Globe or DITO)** — it validates Android, the software and
   the handset, and closes the carrier-independent register items only. Stamp
   every result with carrier, device model, Android version, SIM configuration
   and date in
   [`GATEWAY_TEST_ENVIRONMENT_LOG.md`](GATEWAY_TEST_ENVIRONMENT_LOG.md).
4. Send [`SMART_VERIFICATION_CHECKLIST.md`](SMART_VERIFICATION_CHECKLIST.md)
   §Operator-inquiry items to SMART **in writing**, and run stage 2 on the
   intended SMART SIM. **No Globe or DITO result closes a SMART item.**
5. Only after both: consider opening `SMS_ALLOW_SEND`.

`SMS_ALLOW_SEND` remains **closed**. No Pancake connection. No customer message
has been sent.
