# SMART Verification Checklist

**RTS Prevention Platform** — carrier-dependent behaviour

| | |
| --- | --- |
| **Document version** | 1.1 |
| **Last updated** | 2026-08-23 |
| **Status** | **No SMART-specific behaviour is confirmed anywhere in this project.** |
| **Change in 1.1** | States explicitly that stage-1 validation on a Globe or DITO SIM closes **nothing** on this page |

---

## The rule this document exists to enforce

> **Nothing about SMART's behaviour may be assumed, inferred from Android
> documentation, or copied from another project's claims.**

Every item here is either:

- a **device test** — observed on our device **with the SMART SIM**, dated and
  evidenced; or
- an **operator inquiry** — answered by SMART **in writing**.

### ⛔ A Globe or DITO result closes nothing on this page

Initial physical validation may be run on a non-SMART Philippine SIM — Globe or
DITO — and that is useful work: it validates Android, the gateway software and
the handset. See
[`ANDROID_GATEWAY_DEVICE_CHECKLIST.md`](ANDROID_GATEWAY_DEVICE_CHECKLIST.md).

**None of it applies here.** Every item on this page is scoped to SMART, and a
result from another network is not weaker evidence for it — it is **evidence
about a different network**. Globe returning a delivery report tells us Globe
returns delivery reports.

So, concretely:

- A non-SMART observation may be **recorded** in the tables below in a row
  clearly marked `INDICATIVE — <carrier>`, for comparison only.
- It **never** changes a status from **NEEDS VERIFICATION**.
- It **never** appears in the sign-off as a closed item.
- Nothing downstream — no design decision, no risk-model behaviour, no
  operational assumption — may be justified by it.

Anything already known about Android *mechanism* from stage 1 (that our
receiver fires, that statuses settle, that nothing is marked failed on silence)
belongs to the Android register items, not to these carrier questions.

### Every recorded result carries its environment

Carrier, device make and model, Android version and build, SIM configuration
and test date — on every row, every time. See
[`GATEWAY_TEST_ENVIRONMENT_LOG.md`](GATEWAY_TEST_ENVIRONMENT_LOG.md). A result
without that stamp is not evidence, and an item cannot be closed against it.

### ⚠️ Do not probe carrier limits by generating traffic

Discovering a fair-use threshold by sending until something breaks would risk
the single number the entire transport depends on, and is prohibited by
`CLAUDE.md` §3.1.9. Where the question is "what will SMART allow", the method is
**ask**, not **try**.

The one exception is **V3**, which measures an *Android OS setting on hardware
we own* — not a carrier control. That distinction is stated in the test itself
and must not be blurred. Because V3 is an OS setting, **it is the one item here
that a stage-1 Globe or DITO run does close** — for the tested handset and
Android build.

This prohibition applies to Globe and DITO too. A borrowed SIM is still a real
number on a real network with a real fair-use policy; "it's only the test SIM"
is not a licence to generate traffic until something breaks.

---

## Summary

| ID | Question | Method | SIM required | Owner | Status |
| --- | --- | --- | --- | --- | --- |
| **V1** | Does SMART deliver a delivery report to Android's `PendingIntent`? | Device test | **SMART only** | Engineering | **NEEDS VERIFICATION** |
| **V3** | What happens when Android's SMS sending limit is reached? | Device test *(OS setting, not carrier)* | Any PH SIM — **Globe/DITO closes it** | Engineering | **NEEDS VERIFICATION** |
| **V4** | What SMART prepaid fair-use restrictions apply? | **Operator inquiry — do not probe** | **No SIM closes it** | Owner | **NEEDS VERIFICATION** |
| **V5** | Does Android restricted-settings affect our sideloaded gateway? | Device test | Any PH SIM — **Globe/DITO closes it** | Engineering | **NEEDS VERIFICATION** |
| **V-SIM** | Does SIM identity behave correctly on removal and replacement? | Device test | Any PH SIM for the logic; one SMART re-confirmation | Engineering | **NEEDS VERIFICATION** |
| **V8** | Are SMS held and delivered after an offline period? | Device test | **SMART** for the retention window | Engineering | **NEEDS VERIFICATION** |
| **V9** | Is prepaid balance readable programmatically? | Device test + inquiry | **SMART only** | Both | **NEEDS VERIFICATION** |
| **V14** | Are inbound replies billed to the customer? | **Operator inquiry** | **No SIM closes it** | Owner | **NEEDS VERIFICATION** |

V3 and V5 appear here because they were first raised as carrier questions and
turned out not to be. They are listed for traceability; their closure belongs
to the stage-1 device run, not to a SMART session.

---

## V1 — Delivery reports

**Question.** Does SMART deliver an SMS delivery report that reaches Android's
`deliveryIntent` `PendingIntent` on a prepaid SIM?

**Why it matters.** This is the only mechanism by which the platform could ever
observe `DELIVERED`. The implementation already treats absence as
`DELIVERY_UNKNOWN` — a normal terminal state producing no `INVALID_PHONE`
signal — precisely because the answer is unknown.

### Procedure — device test

1. Gateway `ACTIVE`, `SMS_ALLOW_SEND` open **for staff numbers only**.
2. Send **5** single-segment messages to a staff handset, spaced 2 minutes.
3. For each, record whether `ACTION_SMS_DELIVERED` fires within 10 minutes.
4. Send **1** message to a handset that is **powered off**; power it on after
   30 minutes and record what happens.
5. Send **1** message to an **invalid** number (a correctly formatted PH mobile
   number that is not in service) and record the result.

### Recording table

**Carrier of record for this table:** ______  ·  **Device:** ______  ·  **Android:** ______  ·  **SIM config:** ______  ·  **Date:** ______  ·  **Run ID:** ______

> Any row observed on a non-SMART SIM must be labelled `INDICATIVE — <carrier>` and closes nothing.

| # | Sent at | Target state | `SENT` at | `DELIVERED` at | Final status | Notes |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | | powered on | | | | |
| 2 | | powered on | | | | |
| 3 | | powered on | | | | |
| 4 | | powered on | | | | |
| 5 | | powered on | | | | |
| 6 | | powered **off** | | | | |
| 7 | | invalid number | | | | |

**Pass:** ≥4 of tests 1–5 produce `DELIVERED` within 10 minutes.

**Valid negative closure:** none of 1–5 produce `DELIVERED`. This means SMART
does not return delivery reports to the handset on this SIM. **Record it and
close the item** — it is a real answer, and it means the platform must never
derive reachability from delivery reports.

**Critical check either way:** confirm that a message with no delivery report
settled to `DELIVERY_UNKNOWN` with **no failure reason**, and produced **no**
`INVALID_PHONE` signal in the cloud.

---

## V3 — Android SMS sending limit

**Question.** What is the outgoing-SMS guard value on our device, and what
exactly happens when it is reached?

> **This measures an Android OS setting on hardware we own.** It is not a
> carrier control and this test is not an attempt to find SMART's limits — that
> is V4, and V4 is answered by asking. The two must not be conflated in any
> report.

### Procedure — device test

1. Read the current values:
   ```
   adb shell settings get global sms_outgoing_check_max_count
   adb shell settings get global sms_outgoing_check_interval_ms
   ```
2. Record both. Note that **each part of a multipart message counts
   separately**.
3. In a **test build only**, raise `send_window_max` above the observed guard.
4. Send single-segment messages to **one staff number** until the guard trips.
   Record the count reached and the exact symptom (system prompt, platform
   error code, silent stop).
5. Restore the production pacing configuration.

### Recording

**Carrier of record for this table:** ______  ·  **Device:** ______  ·  **Android:** ______  ·  **SIM config:** ______  ·  **Date:** ______  ·  **Run ID:** ______

> Any row observed on a non-SMART SIM must be labelled `INDICATIVE — <carrier>` and closes nothing.

| Field | Value |
| --- | --- |
| `sms_outgoing_check_max_count` | |
| `sms_outgoing_check_interval_ms` | |
| Messages sent before the guard tripped | |
| Symptom observed | |
| Platform result code returned | |
| Did an unattended device recover on its own? | |

**Pass:** the value is recorded and production `send_window_max` is set at or
below **50%** of it.

**Note for the implementation:** `ERROR_LIMIT_EXCEEDED` is classified
**permanent**, not transient, precisely so the gateway does not retry into the
guard. Confirm that behaviour is what you observe.

---

## V4 — SMART prepaid fair-use restrictions

**Question.** What usage, fair-use or anti-spam restrictions apply to
application-driven SMS from a registered business prepaid SIM?

**⚠️ OPERATOR INQUIRY. Do not attempt to discover this by sending traffic.**

### Draft enquiry to SMART

> We operate a registered business SIM used to send transactional order
> notifications to our own customers, and to receive their replies. Messages
> are sent from an application on a company-owned handset. We are not sending
> marketing or bulk promotional content.
>
> We would like written confirmation of:
>
> 1. Any daily or hourly limit on SMS sent from a prepaid SIM.
> 2. Whether application-originated SMS from a company handset is permitted
>    under the terms of service.
> 3. What behaviour triggers throttling, filtering or suspension.
> 4. Whether we would be notified before any restriction is applied, and what
>    the appeal or restoration process is.
> 5. Whether an enterprise or business messaging plan would be more appropriate
>    for this use, and what it provides.
> 6. Whether inbound SMS to this number is charged to the sender at standard
>    rates, and whether a reverse-billed option exists. *(V14)*

### Recording

**Carrier of record for this table:** ______  ·  **Device:** ______  ·  **Android:** ______  ·  **SIM config:** ______  ·  **Date:** ______  ·  **Run ID:** ______

> Any row observed on a non-SMART SIM must be labelled `INDICATIVE — <carrier>` and closes nothing.

| Field | Value |
| --- | --- |
| Enquiry sent (date, channel) | |
| SMART department / contact | |
| Response received (date) | |
| Daily / hourly limit stated | |
| App-originated SMS permitted? | |
| Throttling triggers | |
| Notification & appeal process | |
| Enterprise plan recommended? | |
| **Response filed at** | |

**Pass:** a written response exists, and projected volume sits within the stated
limits **with margin**.

**Failure:** stated limits are below projected volume, or app-originated SMS is
not permitted on prepaid → the transport decision must be revisited (commercial
provider or enterprise plan). This is a **business** decision, not an
engineering workaround.

---

## V5 — Restricted settings and our sideloaded gateway

**Question.** Does the Android restricted-settings requirement affect
installation or operation of our sideloaded gateway, and what is the exact
sequence on this device?

**Why it matters.** If SMS permissions cannot be granted the gateway cannot
function. And the unlock reportedly **can reset after an OS update** (H-18),
which would be a silent total outage.

### Procedure — device test

1. Sideload the APK onto the target device.
2. **Before** unlocking restricted settings, attempt to grant SMS permissions.
   Record exactly what happens — dialog, no dialog, greyed-out option.
3. Unlock: App info → **⋮** → **Allow restricted settings** → confirm.
4. Grant SMS permissions.
5. **Transcribe the exact menu wording** for the runbook — OEM menus differ.
6. Apply an available OS update and re-check permissions **without re-granting**
   *(this also feeds H-18)*.

### Recording

**Carrier of record for this table:** ______  ·  **Device:** ______  ·  **Android:** ______  ·  **SIM config:** ______  ·  **Date:** ______  ·  **Run ID:** ______

> Any row observed on a non-SMART SIM must be labelled `INDICATIVE — <carrier>` and closes nothing.

| Field | Value |
| --- | --- |
| Android version / build | |
| Behaviour before unlock | |
| Exact menu path observed | |
| Permissions grantable after unlock? | |
| Survived an OS update? | |
| Screenshots captured | |

**Pass:** permissions grantable via a documented sequence, transcribed into the
device checklist.

**Failure:** ungrantable to a sideloaded app → distribution must change (V6),
which is a blocker for the whole deployment.

---

## V-SIM — SIM identity across removal and replacement

**Question.** Does the SIM discriminator behave correctly when the SIM is
removed, reinserted, and replaced?

**Why it matters.** A changed SIM means the number customers see has changed and
replies route to a stranger — and it may indicate theft. The gateway halts
sending on a mismatch and requires operator re-activation. A false negative is a
correctness failure; a false positive is an outage.

**Known limitation being tested.** The discriminator uses operator, operator
name and country — deliberately **not** ICCID, to avoid requesting
`READ_PHONE_STATE`. It may therefore fail to distinguish two SMART SIMs.

### Procedure — device test

| # | Action | Expected | Actual |
| --- | --- | --- | --- |
| 1 | Remove the SIM while running | Blocked; `NO_SIM`; red banner; **no sends** | |
| 2 | Reinsert the **same** SIM | Resumes; no operator action needed | |
| 3 | Insert a **different SMART** SIM | **Halts** with `SIM_CHANGED`; requires operator re-activation | |
| 4 | Insert a **different-operator** SIM | Halts with `SIM_CHANGED` | |
| 5 | Reinsert the original and re-activate | Resumes only after operator action | |

**Pass:** all five behave as expected.

**Failure — case 3 does not halt:** the coarse discriminator cannot distinguish
same-operator SIMs. **Record it as a known limitation.** The fix requires
`READ_PHONE_STATE` and ICCID, which expands the permission set and is an
**owner decision**, not an engineering default.

---

## V8 — Offline inbound retention

**Question.** Are SMS sent while the gateway is powered off or out of coverage
delivered on reconnection, and for how long are they held?

### Procedure — device test

1. Power the device off.
2. From a staff handset send messages at **0**, **30** and **120** minutes.
3. Power on after **3 hours**.
4. Record which arrive and when.

| # | Sent at | Arrived? | Arrived at | In cloud? |
| --- | --- | --- | --- | --- |
| 1 | T+0 | | | |
| 2 | T+30m | | | |
| 3 | T+120m | | | |

**Pass:** all three delivered on reconnection.

**Valid negative closure:** some lost → the network's retention window is
shorter than the test. **Record the observed window.** It defines how long a
device outage can last before customer replies start disappearing, which is an
alerting threshold, not a code change.

---

## V9 — Prepaid balance readability

**Question.** Can the prepaid balance be read without intrusive USSD?

**Why it matters.** Balance exhaustion is a **silent, total outage** — sends
simply fail with no distinguishing error.

### Procedure

1. Attempt any programmatic read on the device.
2. Ask SMART what balance-check methods exist (SMS query, app API, USSD).
3. Determine whether any is automatable on an unattended device.

**Pass:** an automatable method exists and is wired into the heartbeat.

**Valid negative closure:** none exists. The heartbeat keeps reporting
`prepaid_balance_available: false` — which is **normal, not an error** — and the
compensating controls are a scheduled operator balance check plus an alert on
consecutive send failures. Both belong in the runbook.

---

## V14 — Inbound reply billing

**Question.** Is a customer charged to reply to the gateway number?

**⚠️ OPERATOR INQUIRY.** Include with V4 (item 6 of the draft enquiry).

**Why it matters.** The communication model invites replies as the **primary**
correction path — a customer can fix a wrong address by replying, with no link
involved. A customer who pays to reply will reply less, which directly weakens
the platform's strongest inbound signals (`DID_NOT_ORDER`,
`ADDRESS_CORRECTION`).

| Field | Value |
| --- | --- |
| Standard rate to reply | |
| Reverse-billed option available? | |
| Cost / lead time if so | |
| **Owner decision** | |

**If replies are billed at a level likely to suppress them:** consider a
reverse-billed number, and reflect the cost honestly in customer-facing wording
rather than inviting replies the customer must pay for without warning.

---

## Sign-off

**Environment of the SMART session** *(mandatory — an unstamped result closes
nothing)*

| Field | Value |
| --- | --- |
| Run ID | |
| Carrier and plan | **SMART** — prepaid / postpaid: |
| Device make & model | |
| Android version, build, patch level | |
| SIM configuration *(slot, physical/eSIM, dual-SIM state)* | |
| SIM registered under *(RA 11934 registration confirmed)* | ☐ Yes |
| Test date(s) | |
| Tester | |

| Item | Method | SIM used | Evidence filed | Date | Result | Closed? |
| --- | --- | --- | --- | --- | --- | --- |
| V1 | Device test | **must read SMART** | | | | ☐ |
| V3 | Device test | any PH SIM | | | | ☐ |
| V4 | **Inquiry** | n/a | | | | ☐ |
| V5 | Device test | any PH SIM | | | | ☐ |
| V-SIM | Device test | any + SMART re-confirm | | | | ☐ |
| V8 | Device test | **must read SMART** | | | | ☐ |
| V9 | Both | **must read SMART** | | | | ☐ |
| V14 | **Inquiry** | n/a | | | | ☐ |

If the *SIM used* column does not say SMART on a row that requires it, the row
is **not** closed — whatever the result column says.

**Until every row is closed, all SMART-dependent behaviour remains NEEDS
VERIFICATION**, and no claim about SMART may appear in any project document,
report or customer-facing statement. A successful stage-1 run on Globe or DITO
does not change that sentence in any way.
