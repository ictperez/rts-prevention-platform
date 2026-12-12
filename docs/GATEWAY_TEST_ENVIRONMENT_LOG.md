# Gateway Test Environment Log

**RTS Prevention Platform** — the record of *where* every physical test result
came from

| | |
| --- | --- |
| **Document version** | 1.2 |
| **Last updated** | 2026-12-10 |
| **Change in 1.1** | The heartbeat now reports the carrier (contract §7.1); run records cross-check it against the SIM actually inserted |
| **Change in 1.2** | First run recorded: RUN-2026-12-10-A, first launch on a vivo V2246 / Android 15 |
| **Runs recorded** | **1** |
| **Purpose** | Every physical observation of the Android gateway is stamped with its carrier, handset, Android build, SIM configuration and date, under a Run ID that verification items cite when they close |

---

## Why this log exists

A test result without its environment is an anecdote. "Delivery reports work"
is worthless; "delivery reports arrived within 40 s on Globe prepaid, on a
`<model>` running Android 14, single physical SIM in slot 1, on 2026-09-04" is
evidence — and it is evidence about **Globe**, which is exactly the distinction
this log is here to preserve.

Two things depend on it:

1. **Carrier attribution.** Stage-1 validation runs on a non-SMART Philippine
   SIM (Globe or DITO). Those results must never drift into being read as SMART
   results. The only reliable defence is that every result names its carrier at
   the point of recording.
2. **Device attribution.** Doze behaviour, OEM battery management, foreground
   service longevity and hardware-backed key storage are properties of *a
   handset*, not of Android in general. A pass on one phone is not a pass on
   another.

---

## The rule

> **Every physical test records: carrier, device make and model, Android
> version and build, SIM configuration, and test date.**
>
> A verification item closes by citing a **Run ID** in this log. An item closed
> without a Run ID is not closed.
>
> **A Globe or DITO run never closes a SMART-scoped item** — see
> [`ANDROID_GATEWAY_VERIFICATION_REGISTER.md`](ANDROID_GATEWAY_VERIFICATION_REGISTER.md)
> for the carrier scope of each item, and
> [`SMART_VERIFICATION_CHECKLIST.md`](SMART_VERIFICATION_CHECKLIST.md) for the
> items that only a SMART SIM or a written SMART answer can settle.

### The device reports its own carrier

Since contract §7.1, every heartbeat carries `sim_operator_name` and
`sim_operator_numeric`. **Cross-check them against the carrier written in the
run record.** If the two disagree, the run's attribution is wrong — stop and
resolve it before filing any result, rather than trusting the form.

Both fields `null` is a valid reading (the SIM exposes no operator name, or no
SIM is ready); it is not a failure and does not invalidate a run. It does mean
the carrier is recorded by the tester alone for that run, so state it
explicitly.

The device fields are diagnostic only. They do not steer routing, pacing or
failover, and nothing in this log's process should treat them as if they did.

### Run ID format

`RUN-YYYY-MM-DD-x` — the date the run started, plus a letter for runs on the
same date. Example: `RUN-2026-09-04-A`.

### Privacy

- Record the gateway SIM as **last 4 digits only**.
- Record staff test numbers as **role labels** (`staff-handset-1`), never as
  full numbers.
- **No customer number, name, address or order data** appears in this log, in
  any evidence attached to it, or in any screenshot filed against it.

---

## Run record template

Copy this block for each run. Fill in every field — `unknown` is an acceptable
entry; blank is not.

```
### RUN-YYYY-MM-DD-x

| Field | Value |
| --- | --- |
| Stage | Stage 1 (non-SMART, software validation) / Stage 2 (SMART SIM) |
| Carrier | Globe / DITO / SMART |
| Plan type | prepaid / postpaid |
| SIM registered under RA 11934 | yes / no / unknown |
| Gateway SIM (last 4 only) | |
| Device make & model | |
| Android version | |
| Build number | |
| Security patch level | |
| OEM skin / launcher | |
| SIM configuration | single/dual, physical/eSIM, gateway SIM slot |
| Other SIM present | none / carrier + slot |
| APK version & build | |
| Cloud environment | |
| Carrier reported by the device | `sim_operator_name` / `sim_operator_numeric` from a heartbeat |
| Reported carrier matches the SIM inserted | yes / no / both null (not readable) |
| `SMS_ALLOW_SEND` state | closed / open for staff numbers only |
| Staff test handsets | role labels + their carriers |
| Test date(s) | |
| Tester | |
| Checklist used | ANDROID_GATEWAY_DEVICE_CHECKLIST.md v_._ |
| Tests attempted | e.g. A–Z |
| Evidence location | where screenshots and logs are filed |

**Items closed by this run:**

| Item | Result | Carrier scope allowed this closure? |
| --- | --- | --- |
| | | yes / **no — recorded as indicative only** |

**Observations recorded as INDICATIVE ONLY (carrier-scoped, wrong carrier):**

| Item | What was observed | On which carrier | Why it closes nothing |
| --- | --- | --- | --- |
| | | | |

**Anomalies / deviations from the checklist:**

**Notes:**
```

---

## Run index

| Run ID | Stage | Carrier | Device | Android | Date | Tests | Items closed | Items indicative |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| [RUN-2026-12-10-A](#run-2026-12-10-a) | Stage 1 scope (SMART SIM present, no SMS sent) | SMART | vivo V2246 | 15 (API 35) | 2026-12-10 | Install, C2 first launch, SMS permission grant | V-LAUNCH | V5 (install over adb only) |

---

## Runs

### RUN-2026-12-10-A

| Field | Value |
| --- | --- |
| Stage | Stage 1 scope: software only. A SMART SIM was in the phone, but no SMS was sent and the device was never enrolled, so nothing carrier-scoped was exercised |
| Carrier | SMART, as shown by the app's environment stamp: `SMART (51503) PH` |
| Plan type | prepaid, per CLAUDE.md D3 (not re-confirmed in this run) |
| SIM registered under RA 11934 | yes (owner, 2026-12-12); whether to the owner or to the business not recorded |
| Gateway SIM (last 4 only) | not recorded. **Owner confirmed 2026-12-12: this SIM is the business's dedicated number and the intended gateway SIM for both testing and live.** Stage-2 (SMART) items can therefore be run on it, subject to the rules in `SMART_VERIFICATION_CHECKLIST.md` |
| Device make & model | vivo V2246 (app stamp) |
| Android version | Android 15 (API 35) (app stamp) |
| Build number | AP3A.240905.015.A2_MOD1 (app stamp, screenshot 2026-12-12) |
| Security patch level | 2026-03-01 (app stamp) |
| OEM skin / launcher | vivo (version not recorded) |
| SIM configuration | `2 modem(s) - SIM ready` (app stamp): dual-SIM capable handset; slot and second-SIM presence not recorded |
| Other SIM present | unknown |
| APK version & build | 0.1.0 (1), debug, built 2026-12-10 from `d38d28d`, SHA-256 `799494a51372f496399e69db16d3c9f761ee20bc373c74dbbe9c0b144d1741ad` |
| Cloud environment | none. Device not enrolled; cloud URL is still the placeholder |
| Carrier reported by the device | no heartbeat (not enrolled). The app's on-screen stamp reads `SMART (51503) PH` |
| Reported carrier matches the SIM inserted | not cross-checked against a heartbeat; on-screen stamp only |
| `SMS_ALLOW_SEND` state | closed. No cloud exists to enqueue anything |
| Staff test handsets | none used |
| Test date(s) | 2026-12-10 (install, first launch); 2026-12-12 (screenshot) |
| Tester | owner |
| Checklist used | ANDROID_GATEWAY_DEVICE_CHECKLIST.md v1.1, C2 only |
| Tests attempted | Install by tapping the APK in the file manager; install over adb; C2 first launch; granting SMS and notification permissions; C3 launch after reboot |
| Evidence location | Owner's verbal report (2026-12-10); one screenshot of the diagnostic screen's lower half, shared in the working session 2026-12-12 (no phone number visible). **No logcat filed** |

**Items closed by this run:**

| Item | Result | Carrier scope allowed this closure? |
| --- | --- | --- |
| V-LAUNCH | **Closed.** First launch passed; app stayed open after a reboot (owner's report, 2026-12-12); crash buffer before and after the reboot has no entry from the app; screenshot supplied. No full logcat from process start | yes, carrier-independent |

**Observations recorded as INDICATIVE ONLY:**

| Item | What was observed | On which carrier | Why it closes nothing |
| --- | --- | --- | --- |
| V5 | On Android 15, after an **adb** install, `SEND_SMS` and `RECEIVE_SMS` were granted from the app's own permission prompt with no "Allow restricted settings" step. The banner turned green, and green requires both permissions (`PlatformState.restrictedSettingsUnlocked = send && receive`) | n/a (carrier-independent) | adb is not the install path an operator would use in the field, and no screenshots of the sequence were filed. The file-manager path never reached the permission stage (see anomaly 1) |

**Anomalies / deviations from the checklist:**

1. **Google Play Protect blocked the file-manager install** with "App blocked to protect your device". This happened before any permission prompt. The likely cause is a sideloaded app declaring SMS permissions, but that is inferred, not confirmed. The install succeeded over adb instead. This bears on V5 and V6: tapping the APK on the phone may simply not be an available install method for this app.
2. **Expected red banner, got green.** The checklist expects the first launch to report NOT operating "(unenrolled, permissions missing)". With permissions granted and a SIM ready, `HealthEvaluator` reports `GATEWAY OPERATING` even though the device is **not enrolled**, because enrolment is not one of its checks. The label overstates the device's readiness. Recorded as a defect candidate; not fixed in this run. *Follow-up 2026-12-12: fixed in gateway 0.2.0 (commit ce37a60) — `NOT_ENROLLED` is a blocking health issue, so the banner is red until enrolment.*
3. **The device captured personal SMS before it was enrolled.** The screenshot shows six inbound SMS logged at 2026-12-12T10:56Z (bodies 132-175 characters, senders masked). `InboundCapture` spools every inbound SMS, sender and body in full, into `inbound_spool` whether or not the device is enrolled, and rows leave the spool only when the cloud acknowledges them. There is no retention limit. So everything this SIM receives from install onward would be uploaded at first enrolment. That is data the platform has no use for (CLAUDE.md §13.3 item 4, data minimisation). Recorded as a defect candidate; not fixed in this run. Software observation for V8: inbound receipt works on this handset. *Follow-up 2026-12-12: fixed in gateway 0.2.0 (commit ce37a60) — nothing is stored before enrolment, and on first start an unenrolled 0.2.0 deletes what 0.1.0 stored (these six messages included). After enrolment, replies received offline are still kept until the cloud acknowledges them.*
4. **Android version differs from the August install record.** `ANDROID_GATEWAY_BUILD_PREREQUISITES.md` records the August install on "an Android 13 handset". This run is Android 15. Either the handset was updated since, or it is a different handset. Not yet confirmed.

**Notes:**

- The August APK crashed during process start (validation report §2.10, §2.11). This build, which contains both fixes, reached the diagnostic screen and stayed open. That is the first time the gateway has run on real hardware.
- V-LAUNCH closed on 2026-12-12 after the reboot test and crash-buffer capture.
- Owner, 2026-12-12: the vivo V2246 is the gateway phone for testing **and** live until it is replaced; the SIM is already registered.

---

## Coverage tracker

Fill in as runs accumulate. The point of this table is to make it obvious when
a conclusion is resting on a single handset or a single network.

| Environment dimension | Covered by | Gaps |
| --- | --- | --- |
| Carriers tested | RUN-2026-12-10-A (SMART SIM present, no SMS traffic) | Any SMS traffic on any carrier; Globe and DITO |
| Handsets tested | RUN-2026-12-10-A (vivo V2246, **the production handset** for now, per owner) | The replacement handset, when chosen |
| Android versions tested | RUN-2026-12-10-A (Android 15, API 35) | V5 via the field install path; H-18 (survival across an OS update) |
| SIM configurations tested | RUN-2026-12-10-A (dual-modem handset, SIM ready; slot not recorded) | Dual-SIM behaviour is deferred (V13) |

### Questions this tracker is designed to make answerable

- *Was the production handset itself tested, or only a stand-in?*
- *Was any Android 15+ device tested, or is the restricted-settings finding
  from Android 14?*
- *Is any SMART-scoped claim resting on a Globe observation?* — the answer must
  always be **no**.
