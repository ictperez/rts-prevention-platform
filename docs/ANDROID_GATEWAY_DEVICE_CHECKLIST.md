# Android Gateway — Physical Device Validation Checklist

**RTS Prevention Platform** — operator checklist for a dedicated Android phone

| | |
| --- | --- |
| **Document version** | 1.1 |
| **Last updated** | 2026-08-23 |
| **Change in 1.1** | Stage-1 validation on a **non-SMART** Philippine SIM (Globe or DITO) authorised by the owner. Every test now carries an environment stamp, and each test is marked with what a non-SMART run may close |
| **Prerequisite** | V-BUILD is closed: the APK builds (see [`ANDROID_GATEWAY_BUILD_PREREQUISITES.md`](ANDROID_GATEWAY_BUILD_PREREQUISITES.md) §4). **Install it over adb**: in RUN-2026-12-10-A, Google Play Protect blocked installing it by tapping the file on the phone |

---

## Before you start

> ### Rules that apply to every test on this page
>
> 1. **Staff-owned test numbers only.** No customer number is used at any point.
> 2. **`SMS_ALLOW_SEND` stays closed** in the cloud until the owner authorises
>    otherwise. With it closed nothing is enqueued to a device, so most tests
>    here require the owner to open it **for staff numbers only**.
> 3. **Do not probe carrier limits.** Where a question is about a carrier's
>    fair use, it is an operator inquiry (see
>    [`SMART_VERIFICATION_CHECKLIST.md`](SMART_VERIFICATION_CHECKLIST.md)), not
>    something to discover by sending traffic. **This applies to Globe and DITO
>    exactly as it applies to SMART** — a borrowed SIM is still someone's
>    number on someone's network.
> 4. **Record the actual result, including "didn't happen".** A blank Actual
>    column makes the whole run worthless.
> 5. **A negative result is a valid result.** "No delivery report arrived" is
>    an answer, not a failure to test.
> 6. **Stamp every test with its environment.** Carrier, device model, Android
>    version, SIM configuration, date. An unstamped result is not evidence and
>    closes nothing.

### Stage 1 — this run may use a non-SMART SIM *(owner-approved, 2026-08-23)*

Initial physical validation may be performed on **any Philippine SIM — Globe or
DITO is acceptable.** These tests are **Android, software and gateway
validation**. They are not carrier validation.

> **A Globe or DITO result never closes a SMART-specific item.**
>
> Not provisionally, not with a caveat. Where a test below is marked
> **stage 2**, a non-SMART observation is recorded as **indicative only** and
> the corresponding register item stays **NEEDS VERIFICATION**. SMART
> verification is a separate run on the intended SMART SIM — see
> [`SMART_VERIFICATION_CHECKLIST.md`](SMART_VERIFICATION_CHECKLIST.md).
>
> Carrier scope per item is defined in
> [`ANDROID_GATEWAY_VERIFICATION_REGISTER.md`](ANDROID_GATEWAY_VERIFICATION_REGISTER.md).

**Record for the whole run — this block is mandatory, not optional:**

| Field | Value |
| --- | --- |
| **Run ID** *(`RUN-YYYY-MM-DD-x`)* | |
| **Carrier and plan** *(Globe / DITO / SMART; prepaid or postpaid)* | |
| **Device make & model** | |
| **Android version, build number, security patch level** | |
| **OEM skin / launcher** *(One UI, MIUI, ColorOS, stock…)* | |
| **SIM configuration** *(single/dual, physical/eSIM, which slot carries the gateway SIM)* | |
| **Test date(s)** | |
| Tester | |
| APK version & build | |
| Gateway SIM (last 4 digits only) | |
| Cloud environment | |
| Staff test numbers used | |
| **Stage** | ☐ Stage 1 (non-SMART — software validation) ☐ Stage 2 (SMART SIM) |

Copy this block into
[`GATEWAY_TEST_ENVIRONMENT_LOG.md`](GATEWAY_TEST_ENVIRONMENT_LOG.md) as a run
record. Register closures cite the Run ID.

---

## Test index — what a stage-1 (Globe / DITO) run can close

| Test | Subject | Stage-1 (non-SMART) outcome |
| --- | --- | --- |
| A–C | Install, Android version, APK | **Closes** — no SIM involved |
| C2, C3 | First launch, launch after reboot *(V-LAUNCH)* | **Closes** — no SIM or network involved |
| D | Restricted settings *(V5)* | **Closes** — Android platform behaviour |
| E–G | Permissions, notification, battery | **Closes** |
| H | Connectivity | **Closes** |
| I | SIM detection | **Closes** the detection logic. Re-run once on the SMART SIM |
| J–M, M2 | Enrolment, keystore, auth, heartbeat, carrier attribution | **Closes** — cloud protocol. M reads the carrier the SIM reports; on a Globe or DITO SIM it must say Globe or DITO, and the run record must agree |
| N, N2, N3 | Outbound, multipart, expiry | **Closes** our send path. Segment counts and acceptance on SMART are **stage 2** |
| O, O2 | Inbound, multipart reassembly *(V11)* | **Closes** — Android reassembly. Note the *sending* handset's network |
| **P** | **Delivery reports *(V1, V2)*** | **STAGE 2.** Whether the receiver fires and statuses settle correctly **closes the software half**. Whether the carrier emits reports at all is indicative only — **V1 stays open** |
| Q | Offline inbound *(V8)* | **Closes** the device half. Carrier retention window is **stage 2** |
| Q2 | Powered-off inbound | **STAGE 2** — this measures network retention. Indicative only |
| R–S, S2 | Offline outbound, restart, interrupted send | **Closes** |
| **T** | **Duplicate prevention** | **Closes** — the single most important test, and entirely carrier-independent |
| U–Y, Y2 | Revocation, network loss, auth failure, clock, queue recovery | **Closes** |
| Z, Z2 | Log and privacy inspection | **Closes** |

**Everything that determines whether the gateway is correct is closeable in
stage 1.** What stays open is what SMART does with the traffic.

---

## A. Clean installation

| | |
| --- | --- |
| **Setup** | A dedicated phone, factory reset or with no prior gateway install. Not anyone's daily handset |
| **Action** | Confirm no previous version is installed: `adb shell pm list packages \| grep rtsprevention` |
| **Expected** | No output |
| **Evidence** | Command output; photo of the device |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## B. Android version

| | |
| --- | --- |
| **Setup** | Device powered on |
| **Action** | Settings → About phone. Record Android version, build number, security patch level |
| **Expected** | Android 8.0 (API 26) or later. **Record whether it is Android 15+**, which decides whether test D applies |
| **Evidence** | Screenshot of About phone |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## C. APK installation

| | |
| --- | --- |
| **Setup** | Developer options and USB debugging enabled; APK built per V-BUILD |
| **Action** | `adb install -r app/build/outputs/apk/debug/app-debug.apk` |
| **Expected** | `Success`. App appears in the launcher |
| **Evidence** | adb output; screenshot of the launcher icon |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

### C2. First launch *(closes V-LAUNCH)*

| | |
| --- | --- |
| **Setup** | APK installed, no permissions granted yet |
| **Action** | Start `adb logcat` first, then launch the app from the launcher. Keep the log from process start onward |
| **Expected** | The diagnostic screen renders. **No `FATAL EXCEPTION`.** The app is expected to report itself NOT operating (unenrolled, permissions missing) — that is a healthy first launch, not a failure |
| **Evidence** | Logcat from process start; screenshot of the diagnostic screen |
| **Environment** | Carrier: SMART (51503) PH  ·  Device: vivo V2246  ·  Android: 15 (API 35)  ·  SIM config: 2 modem(s) - SIM ready  ·  Date: 2026-12-10  ·  Run ID: RUN-2026-12-10-A |
| **Actual** | Diagnostic screen rendered; app stayed open. After SMS and notification permissions were granted the banner read GATEWAY OPERATING (green) although the device is unenrolled - see the run record, anomaly 2. No logcat or screenshot filed |
| **Pass / Fail** | **Pass** (owner's report; evidence still to be filed) |
| **If it crashes** | Capture the full stack and **stop**. Fix the cause — never by relaxing the control that caught it. Two crashes have already been found this way: placeholder certificate pins in `network_security_config.xml` (fixed by removing the unrunnable placeholder, not the pinning), and a Room query on the main thread in `onResume` (fixed by moving the read off-thread, not by `allowMainThreadQueries`). Expect each fix to reveal the next failure slightly further into startup — that is normal for a first bring-up, not a sign the design is wrong |

### C3. Launch after reboot

| | |
| --- | --- |
| **Action** | Reboot the device. Do **not** open the app. Wait 2 minutes, then open it |
| **Expected** | No crash; the app reports the same state it held before the reboot |
| **Evidence** | Logcat around boot; diagnostic screenshot |
| **Environment** | Carrier: SMART (51503) PH  ·  Device: vivo V2246  ·  Android: 15 (API 35)  ·  SIM config: 2 modem(s) - SIM ready  ·  Date: 2026-12-12  ·  Run ID: RUN-2026-12-10-A |
| **Actual** | App stayed open after the reboot (owner's report). Crash buffer holds no entry from the app |
| **Pass / Fail** | **Pass** |

## D. Restricted settings *(Android 15+ — closes V5)*

| | |
| --- | --- |
| **Setup** | App installed, permissions **not** yet granted |
| **Action** | 1. Open the app, tap **Grant SMS permissions**. Record what happens. 2. Then: App info → **⋮** → **Allow restricted settings** → confirm with PIN → Permissions → SMS → Allow. **Transcribe every screen's exact wording** |
| **Expected** | Step 1 fails or shows no dialog on Android 15+. After step 2, SMS permissions are grantable |
| **Evidence** | Screenshots of **every** screen including the failure state; exact menu wording |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **If it fails** | Permissions ungrantable to a sideloaded app → distribution method must change (V6). **Stop here** |

## E. SMS permissions

| | |
| --- | --- |
| **Setup** | Restricted settings unlocked if applicable |
| **Action** | In the app tap **Grant SMS permissions**; allow both SEND and RECEIVE |
| **Expected** | Diagnostic screen shows *SMS permissions: granted* |
| **Evidence** | Screenshot of the diagnostic screen |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## F. Notification permission

| | |
| --- | --- |
| **Setup** | Android 13+ |
| **Action** | Allow notifications when prompted |
| **Expected** | *Notifications: granted*. The persistent gateway notification is visible in the shade |
| **Evidence** | Screenshot of the notification shade |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **Note** | The notification must **not** be dismissible. If it can be swiped away, record it — the foreground service may be misconfigured |

## G. Battery optimisation

| | |
| --- | --- |
| **Setup** | App installed |
| **Action** | Tap **Battery optimisation settings** → find the app → **Don't optimise** |
| **Expected** | *Battery optimisation exempt: granted*; the warning clears from the diagnostic screen |
| **Evidence** | Screenshot before and after |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## H. Wi-Fi / mobile-data connectivity

| | |
| --- | --- |
| **Setup** | Wi-Fi available |
| **Action** | Connect to Wi-Fi. Check the diagnostic *Connection* field. Then disable Wi-Fi and confirm it switches to MOBILE |
| **Expected** | Shows `WIFI`, then `MOBILE`, then `NONE` in airplane mode |
| **Evidence** | Screenshot of each state |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## I. SIM detection

| | |
| --- | --- |
| **Setup** | The gateway SIM inserted and registered. **Stage 1: a Globe or DITO SIM is acceptable here** — this checks our detection logic, not the carrier |
| **Action** | Check *SIM / telephony* on the diagnostic screen |
| **Expected** | `present` |
| **Evidence** | Screenshot |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## J. Device registration

| | |
| --- | --- |
| **Setup** | Cloud console open; device record created; enrolment code issued |
| **Action** | Enter the code in the app → **Enrol this device**. Then attempt to enrol **a second time** |
| **Expected** | First attempt succeeds; Device ID appears; status `REGISTERED`. **The second attempt is refused** — re-enrolment would orphan the queue and dedup ledger |
| **Evidence** | Diagnostic screenshot; cloud device record; log line for the refused second attempt |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## K. Keystore key generation *(closes V-Keystore)*

| | |
| --- | --- |
| **Setup** | Enrolment complete |
| **Action** | Confirm the cloud received a public key. Inspect whether the key is hardware-backed (`KeyInfo.isInsideSecureHardware` or attestation) |
| **Expected** | Public key bound to the device record. **Record the security level: hardware-backed or software-only** |
| **Evidence** | Cloud record; attestation or `KeyInfo` output |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **Note** | Software-only is a **valid closure at reduced assurance** — record it, do not treat it as a blocker |

## L. Cloud authentication

| | |
| --- | --- |
| **Setup** | Device registered |
| **Action** | Observe the challenge → sign → token exchange in cloud logs |
| **Expected** | Token issued; **no permanent bearer key is stored anywhere on the device** |
| **Evidence** | Cloud auth log; device log showing no credential material |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## M. Heartbeat

| | |
| --- | --- |
| **Setup** | Device `ACTIVE` after operator activation |
| **Action** | Watch heartbeats for 10 minutes. Read `state.sim_operator_name` and `state.sim_operator_numeric` in the payload |
| **Expected** | Heartbeats at the configured interval. Payload carries SIM state, permissions, queue depth, counters. `prepaid_balance: null` and `prepaid_balance_available: false` are **normal** |
| **Evidence** | Three consecutive heartbeat payloads |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **Carrier attribution** | The reported carrier must match the SIM actually inserted, and must match the run record. **A mismatch invalidates the run's attribution** — stop and find out which is wrong before recording any result. `null` on both fields is a valid reading (the SIM exposes no operator) and is not a failure; record it as read |

### M2. Carrier reported after a SIM change

| | |
| --- | --- |
| **Setup** | Device operating, carrier fields populated |
| **Action** | Power off, remove the SIM, power on. Read the next heartbeat. Then reinsert and read again |
| **Expected** | With no SIM: both fields `null` (**not** the stale previous carrier). With the SIM back: the correct carrier returns. Sending stays halted per AG-13.3 until an operator re-activates — **the carrier fields must not affect that in either direction** |
| **Evidence** | Heartbeat payloads at each step |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## N. Outbound SMS

| | |
| --- | --- |
| **Setup** | Device `ACTIVE`; owner has opened `SMS_ALLOW_SEND` **for staff numbers only** |
| **Action** | Enqueue one short message to a staff handset |
| **Expected** | Pending outbound 0→1→0; SMS arrives; cloud status `SENT`; enqueue→receipt recorded |
| **Evidence** | Screenshot of the receiving handset; cloud status trail; latency |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

### N2. Multipart outbound *(supports V2)*

| | |
| --- | --- |
| **Action** | Send ~500 characters to a staff handset |
| **Expected** | One logical message on the handset; `segments_sent` ≈ 4 |
| **Carrier scope** | Segmentation and counting in our code close in stage 1. How **SMART** bills and reports multipart traffic is stage 2 |
| **Evidence** | Handset screenshot; cloud status with segment count |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

### N3. Message expiry

| | |
| --- | --- |
| **Setup** | Device in airplane mode |
| **Action** | Enqueue a message with a 60-second TTL. Wait 2 minutes. Restore connectivity |
| **Expected** | Status `EXPIRED`. **The SMS must NOT arrive.** A stale operational message is worse than none |
| **Evidence** | Cloud status; confirmation the handset received nothing |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## O. Inbound SMS

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | From a staff handset text the gateway SIM: `TAMA PO` |
| **Expected** | *Last inbound received* updates within ~60 s; cloud `InboundMessages` row with the body **verbatim**, plus `device_message_id` and `correlation_id`. **No intent, confidence or keyword match in the upload** — classification is the cloud's job |
| **Evidence** | Cloud row (full JSON); diagnostic screenshot |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

### O2. Multipart inbound *(closes V11)*

| | |
| --- | --- |
| **Action** | Send ~500 characters with numbered sections. Repeat 3× |
| **Expected** | Complete, correctly ordered text in one upload; `parts_complete: true` |
| **Evidence** | Sent text vs uploaded body for all 3 |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## P. Delivery report behaviour *(V1, V2 — software half only in stage 1)*

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | Send 5 messages to a staff handset, then 1 to a **powered-off** handset. Wait 10 minutes after each |
| **Expected** | **Either** `DELIVERED` appears — or it never does and each settles to `DELIVERY_UNKNOWN`. **Both are valid outcomes.** `DELIVERY_UNKNOWN` must carry no failure reason and must not produce an `INVALID_PHONE` signal |
| **Evidence** | Status trail for all 6; device log for delivered broadcasts |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **Critical check** | If **no** delivery report arrives, confirm nothing was marked failed or unreachable. Silence must never be read as failure |
| **Carrier scope** | **Stage 1 closes only the software half** — the receiver fires, statuses settle, absence becomes `DELIVERY_UNKNOWN` with no failure reason. Whether **SMART** emits delivery reports is untested until stage 2. Record the observed carrier's behaviour as *indicative only*; **V1 and V2 stay open** |

## Q. Offline inbound recovery *(V8 — device half only in stage 1)*

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | Disable Wi-Fi and mobile data (**leave the SIM active**). Text the gateway from a staff handset. Wait 10 minutes. Restore connectivity |
| **Expected** | Message captured while offline, persisted locally, uploaded after reconnection. **Nothing lost** |
| **Carrier scope** | **Stage 1 closes the device half only.** The carrier store-and-forward retention window is a SMART question — **V8 stays open** until stage 2 |
| **Evidence** | Device log at capture time; cloud row after reconnection |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

### Q2. Powered-off inbound *(stage 2 — measures carrier retention)*

| | |
| --- | --- |
| **Action** | Power the device off. Send 3 messages at 0, 30 and 120 minutes. Power on after 3 hours |
| **Expected** | Record how many arrive on the **tested** carrier. This measures network retention, not our code |
| **Carrier scope** | **Stage 2.** A Globe or DITO retention result says nothing about SMART's. Record as *indicative only* |
| **Evidence** | Send vs arrival timestamps |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## R. Offline outbound recovery

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | Put the device in airplane mode. Enqueue 3 messages with long TTLs. Wait 5 minutes. Restore connectivity |
| **Expected** | Messages queue; drain on reconnection; **each arrives exactly once** |
| **Evidence** | Queue depth over time; handset screenshots; cloud statuses |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## S. Device restart

| | |
| --- | --- |
| **Setup** | 3 messages queued |
| **Action** | Power the device off **immediately** after enqueueing. Power on. **Do not open the app** |
| **Expected** | Service restarts automatically; queue drains; **each message arrives exactly once**; no duplicates |
| **Evidence** | Handset screenshots; cloud statuses; device log after boot |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

### S2. Interrupted send after restart

| | |
| --- | --- |
| **Action** | Enqueue a message and force-stop the app **during** the send (`adb shell am force-stop com.rtsprevention.gateway`). Restart |
| **Expected** | The row resolves to `SEND_INDETERMINATE` and is reported. **It is never re-sent.** Whether the SMS arrived is recorded but does not change the behaviour |
| **Evidence** | Cloud status; whether the handset received it; device log |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **Note** | Also confirms the cloud accepts `SEND_INDETERMINATE` (V-CONTRACT) |

## T. Duplicate prevention — **the most important test**

| | |
| --- | --- |
| **Setup** | Device operating; one staff handset |
| **Action** | 1. Enqueue one message; let it send and arrive. 2. **Before the cloud receives the acknowledgement**, cut the device's network. 3. In the cloud force redelivery of the **same `message_id`** (expire the lease). 4. Restore the network |
| **Expected** | Device answers `DUPLICATE_IGNORED`. **Exactly one SMS on the handset. A second must never arrive.** Device log shows *"already accepted — re-acknowledged, NOT re-sent"*. Heartbeat `dedup_hits ≥ 1` |
| **Evidence** | Handset screenshot showing **one** message; device log; heartbeat payload; cloud ack record |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **If it fails** | **STOP ALL TESTING.** A duplicate SMS is a correctness failure, not a tuning issue. Capture everything and escalate |

## U. Permission revocation

| | |
| --- | --- |
| **Setup** | Device operating with messages queued |
| **Action** | Settings → App info → Permissions → SMS → **Deny**. Enqueue a message |
| **Expected** | Banner turns **red** naming the missing permission. **No SMS is sent.** Heartbeat reports the permission as not granted. Messages stay queued |
| **Evidence** | Screenshot of the red banner; heartbeat payload; confirmation nothing was sent |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **Then** | Re-grant the permission and confirm sending resumes **without** any other intervention |

## V. Network loss

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | Disconnect from the cloud (block the endpoint or disable data) for 15 minutes with work queued |
| **Expected** | Heartbeats fail; cloud marks the device `OFFLINE` and stops leasing; **local queue is preserved**; inbound still captured; everything recovers on reconnection with no duplicates |
| **Evidence** | Cloud device status over time; device log; queue depth |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## W. Cloud authentication failure

| | |
| --- | --- |
| **Setup** | Device operating with messages queued |
| **Action** | In the cloud, **suspend** the device. Observe for 5 minutes. Then **revoke** it |
| **Expected** | Device receives `403`; **sending stops immediately**; heartbeats continue; queued messages are **not** sent. On revoke it stops requesting work entirely |
| **Evidence** | Device log; cloud audit; confirmation nothing was sent while suspended |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **Critical check** | This directly tests fix **F-3**. Sending must stop, not merely polling |

## X. Device clock / time problems

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | Disable automatic time. Set the clock **2 hours forward**, then **2 hours back**. Enqueue a message with a 1-hour TTL at each setting |
| **Expected** | Server time remains authoritative for ordering; expiry behaves sanely; skew is logged. **No message is sent that should have expired**, and none is wrongly expired |
| **Evidence** | Device log; cloud statuses; whether the handset received anything |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **Then** | Restore automatic time |

## Y. Queue recovery

| | |
| --- | --- |
| **Setup** | ~20 messages queued with long TTLs, device offline |
| **Action** | Force-stop the app, clear the app from recents, reboot, then restore connectivity |
| **Expected** | All messages survive; each is delivered **exactly once**; none is duplicated or lost; pacing is respected on drain (**no burst** — this tests fix F-5) |
| **Evidence** | Queue depth over time; handset screenshots; send timestamps showing pacing intervals |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

### Y2. Corrupted database

| | |
| --- | --- |
| **Action** | `adb shell pm clear com.rtsprevention.gateway` (simulates total local data loss). Restart the app |
| **Expected** | App returns to unenrolled state; **it does not send anything**; the operator must re-enrol with a fresh code. Cloud redelivers unacknowledged work after re-enrolment |
| **Evidence** | Diagnostic screen; cloud device status |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

## Z. Log and privacy inspection

| | |
| --- | --- |
| **Setup** | After all tests above |
| **Action** | Read the on-device log (bottom of the diagnostic screen) and pull app files: `adb shell run-as com.rtsprevention.gateway ls -R` |
| **Expected** | **No full phone numbers** — masked as `+63••••••1234`. **No message bodies** — lengths only. **No credentials or tokens.** **No order id, customer id, name, address or order value anywhere on the device** |
| **Evidence** | Log excerpt; file listing; a note of anything unexpected |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |
| **If anything is found** | **This is a privacy failure. Stop and escalate.** Do not continue testing |

### Z2. Diagnostic screen content

| | |
| --- | --- |
| **Action** | Review every field shown on the diagnostic screen |
| **Expected** | Transport and device state only. No customer data, no order data, no message bodies, no recipient numbers. The **Test environment** block shows carrier, device, Android build and SIM configuration — device facts, not customer facts |
| **Evidence** | Full screenshot. **The Test environment block is the environment stamp for this whole run** — file it with the run record |
| **Environment** | Carrier: ____  ·  Device: ____  ·  Android: ____  ·  SIM config: ____  ·  Date: ____  ·  Run ID: ____ |
| **Actual** | |
| **Pass / Fail** | |

---

## Sign-off

| | |
| --- | --- |
| **Run ID** | |
| **Stage** | ☐ Stage 1 (non-SMART) ☐ Stage 2 (SMART SIM) |
| **Carrier / device / Android / SIM config / date** | |
| Tests passed | ___ / 36 |
| Tests failed | |
| Blockers found | |
| Verification items closed *(carrier-independent only, if stage 1)* | |
| Items recorded as **indicative only** *(carrier-scoped observations)* | |
| **Safe to proceed to soak (L5)?** | ☐ Yes ☐ No |
| Tester signature / date | |

### What a stage-1 sign-off does not mean

A completed stage-1 run on a Globe or DITO SIM means **the software and the
Android integration behave correctly on the tested handset.** It does not mean:

- that SMART returns delivery reports;
- that SMART's fair-use policy permits the intended volume;
- that SMART holds inbound SMS while the device is offline;
- that replies to the SMART number are free to the customer;
- that prepaid balance or MSISDN is readable on a SMART SIM.

Those remain **NEEDS VERIFICATION** until stage 2 and the written SMART
answers, no matter how well stage 1 goes.

**Do not proceed to a customer pilot (L6) until:** every test above passes on
the **production handset with the SMART SIM**, the 7-day soak passes, the SMART
inquiries are answered in writing, and **the owner authorises in writing.**
