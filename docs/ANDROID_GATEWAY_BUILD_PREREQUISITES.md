# Android Gateway — Build Prerequisites

**RTS Prevention Platform** — what a machine needs to compile the gateway APK

| | |
| --- | --- |
| **Document version** | 1.4 |
| **Last updated** | 2026-08-23 |
| **Change in 1.1** | §4.2 — why no plugin may be declared in the root build file (the Kotlin JVM / Kotlin Android shared-artifact trap) |
| **Change in 1.2** | §4.3 AndroidX opt-in and the Jetifier decision; §4.4 the Kotlin "loaded multiple times" warning |
| **Change in 1.3** | §7.1 - the missing launcher icon the static audit skipped, and the fix |
| **Change in 1.4** | V-BUILD closed; §5b runtime prerequisites, after the first launch crashed on placeholder certificate pins |
| **Applies to** | `android-gateway/` — the `:app` module |
| **Verification item** | **V-BUILD — CLOSED 2026-08-23.** The APK builds on Windows and installs on an Android 13 handset. **V-LAUNCH** is now the open item: the first launch crashed, and the fix awaits re-test |

---

## 1. Why this document exists

The `:app` module has never been compiled anywhere. Not on CI, not on a
developer machine, not in the environment these documents were written in. Its
2,300-odd lines of Android adapter code are **unverified by build**, and every
device test depends on an APK that does not yet exist.

The obstacle is not the code and not the configuration. It is that the
development environment cannot reach Google's hosts, so neither the Android
Gradle Plugin nor the Android SDK can be downloaded (§5). Any machine with
ordinary internet access closes this in minutes.

---

## 2. Exact requirements

Every version below is pinned in `android-gateway/gradle/libs.versions.toml`
and the Gradle wrapper. Nothing here is a floating or "latest" version.

| Component | Required version | Where it is pinned | Why this version |
| --- | --- | --- | --- |
| **JDK** | **17** (21 also works) | `compileOptions`, `javaTarget = "17"` | AGP 8.7 requires JDK 17+. Both modules target JVM 17 bytecode |
| **Gradle** | **8.11.1** | `gradle/wrapper/gradle-wrapper.properties` | AGP 8.7.3 requires Gradle 8.9+. Use the wrapper — do not run a system Gradle |
| **Android Gradle Plugin** | **8.7.3** | `libs.versions.toml → androidGradlePlugin` | Supports `compileSdk 35`; the last 8.7.x patch |
| **Kotlin** | **2.1.0** | `libs.versions.toml → kotlin` | Must match KSP exactly |
| **KSP** | **2.1.0-1.0.29** | `libs.versions.toml → ksp` | Room's annotation processor. The prefix must equal the Kotlin version |
| **Android SDK Platform** | **API 35** (Android 15) | `compileSdk`, `targetSdk` | `targetSdk` is a behavioural contract — see the rationale at the top of `libs.versions.toml` |
| **Android SDK Build-Tools** | **35.0.0** | `libs.versions.toml → buildTools` | Matches the platform |
| **Minimum device API** | **26** (Android 8.0) | `minSdk` | Modern foreground-service and job-scheduling semantics |
| **Android SDK Platform-Tools** | any current | — | `adb`, for installing and for the device checklist |

**Disk:** roughly 6–8 GB for the SDK, Gradle distribution and dependency caches.

### 2.1 Do not "fix" a build failure by lowering these

If the SDK on the build machine tops out below API 35, install API 35 — do not
drop `compileSdk`. The pins are a behavioural contract for an unattended device
that sends real SMS; changing them to make a build pass changes what the app
does on the phone, and the change would be invisible in a green build. The
upgrade procedure (change the pin, rebuild, re-run the core suite, then re-run
the physical device checklist) is documented in `libs.versions.toml` and applies
to downgrades just as much.

---

## 3. Installing the toolchain

### 3.1 JDK

```bash
java -version        # want 17.x or 21.x
# Debian/Ubuntu: sudo apt install openjdk-17-jdk
# macOS:         brew install openjdk@17
```

### 3.2 Android SDK — Android Studio

Install Android Studio, then **SDK Manager**:

- *SDK Platforms* → **Android 15 (API 35)**
- *SDK Tools* → **Android SDK Build-Tools 35.0.0**, **Android SDK Platform-Tools**

Android Studio writes `local.properties` itself on first sync.

### 3.3 Android SDK — command line, no IDE

```bash
# 1. Command-line tools (requires dl.google.com — see §5)
mkdir -p "$HOME/android-sdk/cmdline-tools"
cd "$HOME/android-sdk/cmdline-tools"
curl -O https://dl.google.com/android/repository/commandlinetools-linux-11076708_latest.zip
unzip commandlinetools-linux-11076708_latest.zip
mv cmdline-tools latest

# 2. Point the environment at it
export ANDROID_HOME="$HOME/android-sdk"
export PATH="$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/platform-tools:$PATH"

# 3. Install exactly the pinned components
sdkmanager --install "platforms;android-35" "build-tools;35.0.0" "platform-tools"
sdkmanager --licenses      # accept
```

The command-line tools archive filename changes between releases; take the
current Linux link from the Android developer downloads page rather than
assuming the one above is still published.

### 3.4 Tell the build where the SDK is

Either export `ANDROID_HOME` (or `ANDROID_SDK_ROOT`), **or** create
`android-gateway/local.properties`:

```properties
sdk.dir=/absolute/path/to/android-sdk
```

`local.properties` is machine-specific and is **git-ignored** — never commit it.

> **This is not optional plumbing.** `settings.gradle.kts` includes `:app` only
> when it can find an SDK, so that `:gateway-core:test` still runs on a machine
> with no Android toolchain. With no SDK visible, `:app` does not exist as a
> Gradle project and `./gradlew :app:assembleDebug` fails with
> *"project 'app' not found"* — which is the guard talking, not a broken build
> file.

---

## 4. Building

All commands run from `android-gateway/` — **the Gradle build root is that
directory, not the repository root.** There is no `gradlew` at the repository
root.

```bash
cd android-gateway

./gradlew projects                      # :app must be listed
./gradlew :gateway-core:test            # 113 tests, no SDK required
./gradlew :app:assembleDebug            # the APK
```

**Expected APK path on success:**

```
android-gateway/app/build/outputs/apk/debug/app-debug.apk
```

Then, and only then:

```bash
adb install -r app/build/outputs/apk/debug/app-debug.apk
```

### 4.1 First-build expectations

This is a **first compile of code that has never been through a compiler.**
Expect to fix errors — unresolved imports, a Room annotation the processor
rejects, a Kotlin nullability mismatch. That is ordinary, and it is exactly what
V-BUILD is for. What matters is that the fixes are real fixes:

- **Do not** delete a component or comment out code to reach a green build.
- **Do not** relax `compileSdk`, `targetSdk` or `minSdk` (§2.1).
- **Do not** add a dependency that is not already in `libs.versions.toml`
  without recording why.
- **Do** re-run `:gateway-core:test` afterwards — the core suite is the
  regression net for anything that reaches across the module boundary.

Two places to look first if the build fails in a way that is not a plain source
error:

| Symptom | Likely cause |
| --- | --- |
| `project 'app' not found` | No SDK visible — §3.4 |
| Plugin `com.android.application` not found | No access to Google's Maven — §5 |
| `Installed Build Tools revision … is corrupted` | Re-install `build-tools;35.0.0` |
| KSP/Room version complaint | Kotlin and KSP prefixes must match exactly (§2) |
| *"plugin is already on the classpath with an unknown version"* | A plugin was declared in the **root** `build.gradle.kts` — see §4.2 |
| *"contains AndroidX dependencies, but the android.useAndroidX property is not enabled"* | `android.useAndroidX=true` missing from `gradle.properties` — see §4.3 |
| *"Kotlin Gradle plugin was loaded multiple times in different subprojects"* | Expected here, and benign — see §4.4 |

### 4.2 Never declare a plugin in the root `build.gradle.kts`

A plugin named in the root `plugins { }` block is resolved and loaded onto the
root buildscript classpath **even with `apply false`** — `apply false` suppresses
application, not loading. Subprojects inherit that classpath, and a subproject
that then requests the same plugin *with a version* fails:

```
Error resolving plugin [id: 'org.jetbrains.kotlin.android', version: '2.1.0']
> The request for this plugin could not be satisfied because the plugin is
  already on the classpath with an unknown version, so compatibility cannot
  be checked.
```

This bit the project once already, and the reason is not obvious: the Kotlin
**JVM** and Kotlin **Android** plugin ids ship in the *same artifact*. Both
`org.jetbrains.kotlin.jvm` and `org.jetbrains.kotlin.android` marker POMs
resolve to `org.jetbrains.kotlin:kotlin-gradle-plugin`, whose jar carries
`META-INF/gradle-plugins` descriptors for both ids. So declaring the JVM plugin
at the root for `:gateway-core` silently put the **Android** plugin on `:app`'s
classpath at an unknown version, and `:app`'s own versioned request could no
longer be satisfied.

The rule that follows: **each module declares the plugins it needs, with the
version from its catalog alias, and the root declares none.** That also keeps
the Android plugins out of the shared classpath, which is what lets
`:gateway-core:test` run on a machine with no Android toolchain at all.

If a future change needs a plugin in more than one module, declare it in each
module — do not centralise it in the root.

### 4.3 AndroidX is opt-in

`android.useAndroidX=true` must be present in
`android-gateway/gradle.properties`. AGP does not assume it; without it the
build stops at the first Android task:

```
Configuration :app:debugRuntimeClasspath contains AndroidX dependencies,
but the android.useAndroidX property is not enabled.
```

Every Android dependency in this project is an `androidx.*` artifact, plus
`com.google.android.material`, which is AndroidX-native. **Jetifier is
deliberately not enabled** — it exists to rewrite legacy `com.android.support:*`
artifacts, of which this project has none. Enabling it would add a
bytecode-rewriting pass over every dependency for no benefit, and would put a
transformation step between the audited source of a library and what ships on
the device.

If a future dependency drags in a legacy support-library artifact, AGP names it
in the error. Prefer replacing that dependency; enable Jetifier only if there is
genuinely no AndroidX-native alternative, and record the reason in
`gradle.properties`.

### 4.4 The Kotlin "loaded multiple times" warning is expected

```
The Kotlin Gradle plugin was loaded multiple times in different subprojects,
which is not supported and may break the build.
The Kotlin plugin was loaded in the following projects: ':app', ':gateway-core'
```

**This is accurate, not spurious — the plugin really is loaded twice** — and it
is benign in this project. Why:

- Gradle keys a plugin classloader on the *whole* resolved classpath of a
  project's `plugins { }` block, not on individual plugin coordinates.
- `:gateway-core` requests `{kotlin.jvm}`. `:app` requests
  `{com.android.application, kotlin.android, ksp, kotlin.plugin.serialization}`.
  Different classpaths, so the Kotlin Gradle Plugin is loaded into two
  classloaders.
- Reproduced both ways: two subprojects requesting the *same* plugin set at the
  same version produce **no** warning; two requesting *different* sets at the
  same version produce it.

The failure mode the warning guards against is **version skew** — two
incompatible KGP instances in one build. That cannot happen here: both are
`2.1.0`, from the same artifact, pinned in one place in `libs.versions.toml`.
The cost is a second classloader: some memory and configuration time, nothing
more.

**Do not "fix" it by moving plugin declarations to the root project.** The
warning's own advice is exactly what caused the resolution failure in §4.2.

If the warning ever needs to go — it is cosmetic, so this is optional — the
correct form is narrow: declare **only the Kotlin plugins** at the root with
`apply false`, and drop the version from the subprojects' requests. AGP must
still be declared only in `:app`, or the whole build starts demanding Google's
Maven and `:gateway-core:test` stops working on a machine with no Android
toolchain. That variant was tested and does silence the warning; it is left
unapplied because a cosmetic warning is not worth re-touching plugin resolution
during build bring-up.

---

## 5. Network access the build needs

The build fetches from three hosts. **All three must be reachable**, including
redirect targets:

| Host | Serves | Notes |
| --- | --- | --- |
| `services.gradle.org` | The Gradle 8.11.1 distribution | Wrapper download |
| `repo.maven.apache.org` | Kotlin, OkHttp, kotlinx-serialization, JUnit | Maven Central |
| `maven.google.com` **and `dl.google.com`** | AGP, AndroidX, Room, WorkManager, and the SDK itself | **`maven.google.com` only issues HTTP 301 redirects to `dl.google.com`** — allowing one without the other achieves nothing |

### 5.1 The blocker in the development environment (2026-08-23)

Measured, not assumed:

```
dl.google.com          curl: (56) CONNECT tunnel failed, response 403
maven.google.com       301 → https://dl.google.com/dl/android/maven2/...
services.gradle.org    200
repo.maven.apache.org  200
```

The egress proxy's own diagnostics record the denial:

```json
{ "kind": "connect_rejected",
  "detail": "gateway answered 403 to CONNECT (policy denial or upstream failure)",
  "host": "dl.google.com:443" }
```

So both halves of the toolchain are unobtainable here:

1. **AGP 8.7.3** resolves only from Google's Maven, which redirects to the
   blocked host. Maven Central carries `com.android.tools.build:gradle` only up
   to **2.3.0** (2017) — useless for a modern build, and not a substitute.
2. **The SDK** (`platforms;android-35`, `build-tools;35.0.0`) is served only
   from `dl.google.com`. Ubuntu's packaged `android-sdk` (28.0.2) provides
   platform **API 23** and build-tools **28** — six major versions short.

There is no workaround that produces a genuine APK here, and a build that
*looked* green after downgrading to what is reachable would be a different
application than the one that will run on the phone.

---

## 5b. Runtime prerequisites - what the APK needs to actually start

Building is not running. The first APK installed cleanly and then died during
process start, so these are recorded as prerequisites in their own right.

| Prerequisite | Why | State |
| --- | --- | --- |
| **No placeholder certificate pins in `network_security_config.xml`** | Android base64-decodes every `<pin>` while parsing the file, *before* the `Application` object exists. A placeholder is not a "to-do" - it is a guaranteed crash on every launch | **Fixed.** The platform pin block is commented out until real pins exist |
| **Real pins in `config.xml` before any release build** | Pinning is enforced in OkHttp from those values, on in release. Blank pins in a release build ship **unpinned** - TLS validation and the cleartext ban still hold, but any system-trusted CA would be accepted | **Outstanding.** Required before a release, not before development testing |
| **A publicly trusted certificate on the development cloud** | Only the system CA store is trusted and there is deliberately no debug override, so a self-signed development certificate will be rejected. Use a real certificate, or tunnel through a host that has one | **Outstanding.** Needed when the device first talks to a cloud, not to launch the app |

None of these can be resolved by relaxing a security control. If the app will
not start because of one, the fix is the configuration, not the control.

## 6. What closes V-BUILD

**Only a real APK.** Specifically:

1. `./gradlew :app:assembleDebug` reports `BUILD SUCCESSFUL` on a machine
   meeting §2;
2. `app/build/outputs/apk/debug/app-debug.apk` exists, and its size and
   timestamp are recorded;
3. any source fixes needed along the way are committed, with
   `./gradlew :gateway-core:test` still passing;
4. the result is recorded against a Run ID in
   [`GATEWAY_TEST_ENVIRONMENT_LOG.md`](GATEWAY_TEST_ENVIRONMENT_LOG.md).

A successful build closes **V-BUILD only**. It says nothing about Android
runtime behaviour, nothing about any carrier, and closes no other item in
[`ANDROID_GATEWAY_VERIFICATION_REGISTER.md`](ANDROID_GATEWAY_VERIFICATION_REGISTER.md).
It does unblock stage-1 physical testing, which is where the real answers are.

> **Building the APK does not enable sending.** `SMS_ALLOW_SEND` stays closed;
> with it closed the cloud enqueues nothing, so an installed gateway has
> nothing to send. Opening it is a separate, owner-authorised step for staff
> numbers only.

---

## 7. Static pre-build audit *(2026-08-23)*

Since the module cannot be compiled here, the mechanically checkable parts were
checked instead. **This is not a substitute for compiling** — it catches a
narrow class of errors and proves nothing about the rest.

| Check | Result |
| --- | --- |
| View-binding fields used in Kotlin vs `@+id` in `activity_diagnostic.xml` | All present |
| Manifest components resolve to real classes | All present |
| `R.string`, `R.xml`, `R.drawable`, `R.layout` references resolve | All present (`stat_sys_upload` is the framework drawable, `android.R`) |
| `@mipmap/ic_launcher` (manifest `android:icon`) | **Was missing — the audit skipped it, and the real build caught it.** See below |
| Version-catalog aliases used in build scripts are all defined | All defined |
| Kotlin/KSP version prefixes match | `2.1.0` / `2.1.0-1.0.29` — match |
| AGP ↔ Gradle ↔ JDK compatibility | 8.7.3 ↔ 8.11.1 ↔ 17+ — compatible |
| `buildFeatures { buildConfig; viewBinding }` enabled for the code that uses them | Both enabled |
| Dynamic versions anywhere in the build | None |
| `PendingIntent` mutability flags on API 31+ | `FLAG_IMMUTABLE` set on both |
| Foreground-service type declared in manifest and passed at `startForeground` | `dataSync`, both places |

### 7.1 What this audit missed

The first real build failed at `:app:processDebugResources` with:

```
AAPT: error: resource mipmap/ic_launcher
(aka com.rtsprevention.gateway:mipmap/ic_launcher) not found
```

The manifest referenced a launcher icon that did not exist — there was no
`mipmap` directory at all. **The audit did not catch it because the audit
excluded `ic_launcher` by name**, on the assumption that launcher icons are
boilerplate supplied by the project template. This project never went through a
template.

The exclusion is removed. Re-run with no exclusions, every resource reference in
`app/src/main` now resolves; the only remaining hit is
`android.R.drawable.stat_sys_upload`, a framework drawable.

The wider lesson for anyone reading a green audit: **a static check is only as
honest as its exclusion list.** An exclusion added for convenience is a place
where the check stops looking, and it will not announce itself.

Fixed by adding an adaptive icon — `mipmap-anydpi-v26/ic_launcher.xml` with two
vector drawables. Only the `anydpi-v26` variant exists, which is sufficient
because `minSdk` is 26: every device this app can install on supports adaptive
icons, so five density buckets of PNGs would be dead weight for an app that
ships to one handset.

---

One item to look at during the first real build, flagged but deliberately **not
changed** without a compiler to check it against: `ksp { arg(...) }` sits inside
the `android { }` block in `app/build.gradle.kts`. Kotlin DSL resolves it
through the outer project receiver, so it is expected to work, but if the build
script fails to compile there, moving that block to the top level is the fix.
