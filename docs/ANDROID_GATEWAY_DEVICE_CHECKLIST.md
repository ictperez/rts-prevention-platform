# Android Gateway — Physical Device Validation Checklist

**RTS Prevention Platform** — operator checklist for a dedicated Android phone

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-23 |
| **Prerequisite** | **V-BUILD must be closed first.** The APK does not yet exist — see [`ANDROID_GATEWAY_VALIDATION_REPORT.md`](ANDROID_GATEWAY_VALIDATION_REPORT.md) §2 |

---

## Before you start

> ### Rules that apply to every test on this page
>
> 1. **Staff-owned test numbers only.** No customer number is used at any point.
> 2. **`SMS_ALLOW_SEND` stays closed** in the cloud until the owner authorises
>    otherwise. With it closed nothing is enqueued to a device, so most tests
>    here require the owner to open it **for staff numbers only**.
> 3. **Do not probe carrier limits.** Where a question is about SMART's fair
>    use, it is an operator inquiry (see
>    [`SMART_VERIFICATION_CHECKLIST.md`](SMART_VERIFICATION_CHECKLIST.md)), not
>    something to discover by sending traffic.
> 4. **Record the actual result, including "didn't happen".** A blank Actual
>    column makes the whole run worthless.
> 5. **A negative result is a valid result.** "No delivery report arrived" is
>    an answer, not a failure to test.

**Record for the whole run:**

| Field | Value |
| --- | --- |
| Date / tester | |
| Device make & model | |
| Android version & build number | |
| APK version & build | |
| SIM (last 4 digits only) | |
| Cloud environment | |
| Staff test numbers used | |

---

## A. Clean installation

| | |
| --- | --- |
| **Setup** | A dedicated phone, factory reset or with no prior gateway install. Not anyone's daily handset |
| **Action** | Confirm no previous version is installed: `adb shell pm list packages \| grep rtsprevention` |
| **Expected** | No output |
| **Evidence** | Command output; photo of the device |
| **Actual** | |
| **Pass / Fail** | |

## B. Android version

| | |
| --- | --- |
| **Setup** | Device powered on |
| **Action** | Settings → About phone. Record Android version, build number, security patch level |
| **Expected** | Android 8.0 (API 26) or later. **Record whether it is Android 15+**, which decides whether test D applies |
| **Evidence** | Screenshot of About phone |
| **Actual** | |
| **Pass / Fail** | |

## C. APK installation

| | |
| --- | --- |
| **Setup** | Developer options and USB debugging enabled; APK built per V-BUILD |
| **Action** | `adb install -r app/build/outputs/apk/debug/app-debug.apk` |
| **Expected** | `Success`. App appears in the launcher |
| **Evidence** | adb output; screenshot of the launcher icon |
| **Actual** | |
| **Pass / Fail** | |

## D. Restricted settings *(Android 15+ — closes V5)*

| | |
| --- | --- |
| **Setup** | App installed, permissions **not** yet granted |
| **Action** | 1. Open the app, tap **Grant SMS permissions**. Record what happens. 2. Then: App info → **⋮** → **Allow restricted settings** → confirm with PIN → Permissions → SMS → Allow. **Transcribe every screen's exact wording** |
| **Expected** | Step 1 fails or shows no dialog on Android 15+. After step 2, SMS permissions are grantable |
| **Evidence** | Screenshots of **every** screen including the failure state; exact menu wording |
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
| **Actual** | |
| **Pass / Fail** | |

## F. Notification permission

| | |
| --- | --- |
| **Setup** | Android 13+ |
| **Action** | Allow notifications when prompted |
| **Expected** | *Notifications: granted*. The persistent gateway notification is visible in the shade |
| **Evidence** | Screenshot of the notification shade |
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
| **Actual** | |
| **Pass / Fail** | |

## H. Wi-Fi / mobile-data connectivity

| | |
| --- | --- |
| **Setup** | Wi-Fi available |
| **Action** | Connect to Wi-Fi. Check the diagnostic *Connection* field. Then disable Wi-Fi and confirm it switches to MOBILE |
| **Expected** | Shows `WIFI`, then `MOBILE`, then `NONE` in airplane mode |
| **Evidence** | Screenshot of each state |
| **Actual** | |
| **Pass / Fail** | |

## I. SIM detection

| | |
| --- | --- |
| **Setup** | Registered SMART SIM inserted |
| **Action** | Check *SIM / telephony* on the diagnostic screen |
| **Expected** | `present` |
| **Evidence** | Screenshot |
| **Actual** | |
| **Pass / Fail** | |

## J. Device registration

| | |
| --- | --- |
| **Setup** | Cloud console open; device record created; enrolment code issued |
| **Action** | Enter the code in the app → **Enrol this device**. Then attempt to enrol **a second time** |
| **Expected** | First attempt succeeds; Device ID appears; status `REGISTERED`. **The second attempt is refused** — re-enrolment would orphan the queue and dedup ledger |
| **Evidence** | Diagnostic screenshot; cloud device record; log line for the refused second attempt |
| **Actual** | |
| **Pass / Fail** | |

## K. Keystore key generation *(closes V-Keystore)*

| | |
| --- | --- |
| **Setup** | Enrolment complete |
| **Action** | Confirm the cloud received a public key. Inspect whether the key is hardware-backed (`KeyInfo.isInsideSecureHardware` or attestation) |
| **Expected** | Public key bound to the device record. **Record the security level: hardware-backed or software-only** |
| **Evidence** | Cloud record; attestation or `KeyInfo` output |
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
| **Actual** | |
| **Pass / Fail** | |

## M. Heartbeat

| | |
| --- | --- |
| **Setup** | Device `ACTIVE` after operator activation |
| **Action** | Watch heartbeats for 10 minutes |
| **Expected** | Heartbeats at the configured interval. Payload carries SIM state, permissions, queue depth, counters. `prepaid_balance: null` and `prepaid_balance_available: false` are **normal** |
| **Evidence** | Three consecutive heartbeat payloads |
| **Actual** | |
| **Pass / Fail** | |

## N. Outbound SMS

| | |
| --- | --- |
| **Setup** | Device `ACTIVE`; owner has opened `SMS_ALLOW_SEND` **for staff numbers only** |
| **Action** | Enqueue one short message to a staff handset |
| **Expected** | Pending outbound 0→1→0; SMS arrives; cloud status `SENT`; enqueue→receipt recorded |
| **Evidence** | Screenshot of the receiving handset; cloud status trail; latency |
| **Actual** | |
| **Pass / Fail** | |

### N2. Multipart outbound *(supports V2)*

| | |
| --- | --- |
| **Action** | Send ~500 characters to a staff handset |
| **Expected** | One logical message on the handset; `segments_sent` ≈ 4 |
| **Evidence** | Handset screenshot; cloud status with segment count |
| **Actual** | |
| **Pass / Fail** | |

### N3. Message expiry

| | |
| --- | --- |
| **Setup** | Device in airplane mode |
| **Action** | Enqueue a message with a 60-second TTL. Wait 2 minutes. Restore connectivity |
| **Expected** | Status `EXPIRED`. **The SMS must NOT arrive.** A stale operational message is worse than none |
| **Evidence** | Cloud status; confirmation the handset received nothing |
| **Actual** | |
| **Pass / Fail** | |

## O. Inbound SMS

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | From a staff handset text the gateway SIM: `TAMA PO` |
| **Expected** | *Last inbound received* updates within ~60 s; cloud `InboundMessages` row with the body **verbatim**, plus `device_message_id` and `correlation_id`. **No intent, confidence or keyword match in the upload** — classification is the cloud's job |
| **Evidence** | Cloud row (full JSON); diagnostic screenshot |
| **Actual** | |
| **Pass / Fail** | |

### O2. Multipart inbound *(closes V11)*

| | |
| --- | --- |
| **Action** | Send ~500 characters with numbered sections. Repeat 3× |
| **Expected** | Complete, correctly ordered text in one upload; `parts_complete: true` |
| **Evidence** | Sent text vs uploaded body for all 3 |
| **Actual** | |
| **Pass / Fail** | |

## P. Delivery report behaviour *(closes V1)*

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | Send 5 messages to a staff handset, then 1 to a **powered-off** handset. Wait 10 minutes after each |
| **Expected** | **Either** `DELIVERED` appears — or it never does and each settles to `DELIVERY_UNKNOWN`. **Both are valid outcomes.** `DELIVERY_UNKNOWN` must carry no failure reason and must not produce an `INVALID_PHONE` signal |
| **Evidence** | Status trail for all 6; device log for delivered broadcasts |
| **Actual** | |
| **Pass / Fail** | |
| **Critical check** | If **no** delivery report arrives, confirm nothing was marked failed or unreachable. Silence must never be read as failure |

## Q. Offline inbound recovery *(closes V8)*

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | Disable Wi-Fi and mobile data (**leave the SIM active**). Text the gateway from a staff handset. Wait 10 minutes. Restore connectivity |
| **Expected** | Message captured while offline, persisted locally, uploaded after reconnection. **Nothing lost** |
| **Evidence** | Device log at capture time; cloud row after reconnection |
| **Actual** | |
| **Pass / Fail** | |

### Q2. Powered-off inbound

| | |
| --- | --- |
| **Action** | Power the device off. Send 3 messages at 0, 30 and 120 minutes. Power on after 3 hours |
| **Expected** | Record how many arrive. **Any result is a valid closure** — this measures network retention, not our code |
| **Evidence** | Send vs arrival timestamps |
| **Actual** | |
| **Pass / Fail** | |

## R. Offline outbound recovery

| | |
| --- | --- |
| **Setup** | Device operating |
| **Action** | Put the device in airplane mode. Enqueue 3 messages with long TTLs. Wait 5 minutes. Restore connectivity |
| **Expected** | Messages queue; drain on reconnection; **each arrives exactly once** |
| **Evidence** | Queue depth over time; handset screenshots; cloud statuses |
| **Actual** | |
| **Pass / Fail** | |

## S. Device restart

| | |
| --- | --- |
| **Setup** | 3 messages queued |
| **Action** | Power the device off **immediately** after enqueueing. Power on. **Do not open the app** |
| **Expected** | Service restarts automatically; queue drains; **each message arrives exactly once**; no duplicates |
| **Evidence** | Handset screenshots; cloud statuses; device log after boot |
| **Actual** | |
| **Pass / Fail** | |

### S2. Interrupted send after restart

| | |
| --- | --- |
| **Action** | Enqueue a message and force-stop the app **during** the send (`adb shell am force-stop com.rtsprevention.gateway`). Restart |
| **Expected** | The row resolves to `SEND_INDETERMINATE` and is reported. **It is never re-sent.** Whether the SMS arrived is recorded but does not change the behaviour |
| **Evidence** | Cloud status; whether the handset received it; device log |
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
| **Actual** | |
| **Pass / Fail** | |

## W. Cloud authentication failure

| | |
| --- | --- |
| **Setup** | Device operating with messages queued |
| **Action** | In the cloud, **suspend** the device. Observe for 5 minutes. Then **revoke** it |
| **Expected** | Device receives `403`; **sending stops immediately**; heartbeats continue; queued messages are **not** sent. On revoke it stops requesting work entirely |
| **Evidence** | Device log; cloud audit; confirmation nothing was sent while suspended |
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
| **Actual** | |
| **Pass / Fail** | |

### Y2. Corrupted database

| | |
| --- | --- |
| **Action** | `adb shell pm clear com.rtsprevention.gateway` (simulates total local data loss). Restart the app |
| **Expected** | App returns to unenrolled state; **it does not send anything**; the operator must re-enrol with a fresh code. Cloud redelivers unacknowledged work after re-enrolment |
| **Evidence** | Diagnostic screen; cloud device status |
| **Actual** | |
| **Pass / Fail** | |

## Z. Log and privacy inspection

| | |
| --- | --- |
| **Setup** | After all tests above |
| **Action** | Read the on-device log (bottom of the diagnostic screen) and pull app files: `adb shell run-as com.rtsprevention.gateway ls -R` |
| **Expected** | **No full phone numbers** — masked as `+63••••••1234`. **No message bodies** — lengths only. **No credentials or tokens.** **No order id, customer id, name, address or order value anywhere on the device** |
| **Evidence** | Log excerpt; file listing; a note of anything unexpected |
| **Actual** | |
| **Pass / Fail** | |
| **If anything is found** | **This is a privacy failure. Stop and escalate.** Do not continue testing |

### Z2. Diagnostic screen content

| | |
| --- | --- |
| **Action** | Review every field shown on the diagnostic screen |
| **Expected** | Transport and device state only. No customer data, no order data, no message bodies, no recipient numbers |
| **Evidence** | Full screenshot |
| **Actual** | |
| **Pass / Fail** | |

---

## Sign-off

| | |
| --- | --- |
| Tests passed | ___ / 30 |
| Tests failed | |
| Blockers found | |
| Verification items closed | |
| **Safe to proceed to soak (L5)?** | ☐ Yes ☐ No |
| Tester signature / date | |

**Do not proceed to a customer pilot (L6) until:** every test above passes, the
7-day soak passes, the SMART inquiries are answered, and **the owner authorises
in writing.**
