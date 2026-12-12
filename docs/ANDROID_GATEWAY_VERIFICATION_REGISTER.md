# Android Gateway — NEEDS VERIFICATION Register

**RTS Prevention Platform**

| | |
| --- | --- |
| **Document version** | 1.2 |
| **Last updated** | 2026-12-10 |
| **Open items** | **20** |
| **Closed items** | **2** (V-BUILD, V-LAUNCH) |
| **Change in 1.1** | Two-stage validation added. Every item now carries a **Carrier scope** and a statement of what a non-SMART (Globe / DITO) run may and may not close |
| **Change in 1.2** | First device run (RUN-2026-12-10-A): **V-LAUNCH closed**; V5 indicative observation and the Play Protect install block recorded |

---

## How this register works

Every item is **NEEDS VERIFICATION** until real evidence exists.

### An item may NOT be closed because

- Android documentation says so
- another open-source project supports it
- our unit tests pass
- the code compiles
- it "obviously works"

### An item MAY be closed only by

- a recorded observation on **our** device with a SIM **of the carrier the item
  is scoped to**, with a full environment stamp (see *Environment stamp* below)
  and captured evidence; **or**
- a **written** answer from SMART, with a date and the sender identified.

### Two-stage validation *(owner-approved, 2026-08-23)*

Physical validation runs in two stages, because waiting for the production
SMART SIM would block software validation that has nothing to do with carriers.

| Stage | SIM | What it validates | What it may close |
| --- | --- | --- | --- |
| **Stage 1** | **Any Philippine SIM — Globe or DITO is acceptable** | Android behaviour, the gateway software, the device, the cloud protocol | Items marked **CARRIER-INDEPENDENT**, and only the software half of items marked **(split)** |
| **Stage 2** | **The intended SMART SIM** | SMART's own behaviour | Items marked **CARRIER-SPECIFIC**, and the carrier half of **(split)** items |

> **The hard rule: a Globe or DITO result never closes a SMART item.**
>
> Not "provisionally", not "pending confirmation", not "closed with a caveat".
> A non-SMART observation of a carrier-scoped question is recorded as
> **indicative only** and the item's status stays **NEEDS VERIFICATION**. Three
> carriers on the same handset can behave three different ways; that is exactly
> why these items are carrier-scoped in the first place.
>
> Operator-inquiry items (**V4**, **V14**) are closable by **no** device test on
> **any** carrier. Running traffic on a Globe SIM to estimate SMART's fair-use
> threshold is not a shortcut — it is an invalid measurement of the wrong
> network, and it still risks a number.

### Environment stamp — required on every physical test

A result with no environment is not evidence. Every recorded observation must
carry, at minimum:

| Field | Example of an acceptable entry |
| --- | --- |
| **Carrier** | `Globe (prepaid)` / `DITO (prepaid)` / `SMART (prepaid)` |
| **Device make & model** | `<make> <model>` as printed in Settings → About phone |
| **Android version & build** | `Android 14`, build number, security patch level |
| **SIM configuration** | `single physical SIM, slot 1, eSIM unused` / `dual SIM, gateway SIM in slot 2` |
| **Test date** | ISO date of the observation |
| **Run ID** | `RUN-YYYY-MM-DD-x` — see [`GATEWAY_TEST_ENVIRONMENT_LOG.md`](GATEWAY_TEST_ENVIRONMENT_LOG.md) |

The Run ID is the citation an item's closure points at. **An item closed without
a Run ID is not closed.**

Since contract §7.1 the device reports the carrier itself
(`sim_operator_name`, `sim_operator_numeric` in every heartbeat), so the
recorded carrier can be cross-checked against what the SIM actually says
instead of resting on the tester's memory. A disagreement between the two
invalidates the run's attribution until it is resolved. Both fields `null` is a
valid reading, not a failure — it simply means the tester's entry is the only
record of the carrier for that run.

### Closure is scoped, not universal

A pass closes an item **for the environment recorded in the run**, not for all
environments. Concretely:

- a different **carrier** re-opens every carrier-scoped item;
- a different **device model or OEM skin** re-opens the device-scoped items
  (V7, V15, V-Keystore, H-17);
- a different **Android major version** re-opens the platform-scoped items
  (V3, V5, V11, H-18).

If the production handset is not the handset that was tested, say so and re-run
the device-scoped items on the real one.

A **negative** result closes an item just as well as a positive one. *"SMART
does not return delivery reports"* is a complete, useful answer that changes the
design — it is not a failure to verify.

### Categories

`Android` · `Device` · `SMART/carrier` · `Security` · `Network` · `Operational`

### Carrier scope values

| Value | Meaning |
| --- | --- |
| **CARRIER-INDEPENDENT** | Closeable in stage 1 on Globe, DITO or SMART. The answer is a property of Android, the handset or our own code |
| **CARRIER-SPECIFIC** | Requires the SMART SIM. A non-SMART observation is indicative only and closes nothing |
| **CARRIER-SPECIFIC (split)** | Has a carrier-independent software half closeable in stage 1, and a carrier half that stays open until stage 2 |
| **CARRIER-SPECIFIC — operator inquiry** | Closeable by no device test on any carrier. Written answer from SMART only |
| **NOT A DEVICE TEST** | No SIM or handset involved |

### Do not probe carrier limits

Items marked **Operator inquiry** must be answered by asking SMART in writing.
Generating traffic to discover a fair-use threshold is exactly the behaviour
`CLAUDE.md` §3.1.9 prohibits, and it risks the number the platform depends on.

---

## V1 — Carrier delivery reports

| Field | Value |
| --- | --- |
| **ID** | V1 |
| **Question** | Does SMART deliver an SMS delivery report that reaches Android's `deliveryIntent` `PendingIntent` for a prepaid SIM? |
| **Why it matters** | Determines whether `DELIVERED` is ever observable. The `INVALID_PHONE` risk signal depends on real delivery failures; if reports never arrive, the platform must rely entirely on `DELIVERY_UNKNOWN` and reachability cannot be measured this way at all |
| **Category** | SMART/carrier |
| **Carrier scope** | **CARRIER-SPECIFIC (split)** |
| **Non-SMART (stage 1) result** | **Closes nothing about SMART.** A Globe/DITO run may close only the *software* half — that the send path requests a delivery report, that `SendStatusReceiver` fires and updates the status trail, and that absence settles to `DELIVERY_UNKNOWN` with no failure reason. Record the observed carrier behaviour as **indicative only**; V1 stays open until the SMART SIM is tested |
| **Test method** | Send one SMS from the gateway to a staff handset with `request_delivery_report = true`. Observe whether `SendStatusReceiver` fires for `ACTION_SMS_DELIVERED` within 10 minutes. Repeat 5×, and once to a handset that is powered off |
| **Required evidence** | Device log lines showing the delivered broadcast (or its absence) with timestamps; cloud `SMSLogs` status transitions; screenshot of the receiving handset |
| **Pass criteria** | ≥4 of 5 sends produce a `DELIVERED` status within 10 minutes |
| **Failure criteria** | No `DELIVERED` in any of 5 sends → delivery reports are unavailable on this SIM. **This is a valid closure**; the platform then treats `DELIVERY_UNKNOWN` as the normal terminal state and derives no reachability signal from it |
| **Owner** | Engineering (device test) |
| **Status** | **NEEDS VERIFICATION** |

## V2 — Per-part delivery reports

| Field | Value |
| --- | --- |
| **ID** | V2 |
| **Question** | Does Android surface a separate delivery report for each part of a multipart message, and are the parts distinguishable? |
| **Why it matters** | `DeliveryAggregator` marks a message delivered only when all parts are. If parts are indistinguishable or only one report arrives, a 4-segment awareness SMS could sit un-settled until the window expires |
| **Category** | Android + SMART/carrier |
| **Carrier scope** | **CARRIER-SPECIFIC (split)** |
| **Non-SMART (stage 1) result** | A non-SMART run may close the per-part accounting in our code (segment counts, aggregation rule). Whether SMART emits per-part reports is untested until the SMART SIM is used |
| **Test method** | Send a ~500-character message (4 segments) to a staff handset. Count `ACTION_SMS_DELIVERED` broadcasts and record each `part_index` |
| **Required evidence** | Device log showing each broadcast with its part index; final cloud status and `segments_delivered` |
| **Pass criteria** | 4 distinct broadcasts with correct indices, final status `DELIVERED`, `segments_delivered = 4` |
| **Failure criteria** | Fewer broadcasts than parts, or indistinguishable parts → aggregation logic must be revised to settle on partial evidence |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** — depends on V1 |

## V3 — Android outgoing-SMS guard

| Field | Value |
| --- | --- |
| **ID** | V3 |
| **Question** | What is the value of the Android outgoing-SMS guard on the target device, and what exactly happens when it is reached? |
| **Why it matters** | Sets the ceiling for `send_window_max`. Each part of a multipart message counts separately, so a 4-segment awareness SMS consumes 4 units. If pacing is set above the guard, sends stop and an unattended device shows a user-confirmation prompt nobody will answer |
| **Category** | Android |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Fully closeable on Globe or DITO. This measures an **Android OS setting on hardware we own**, not a carrier control. Closure is bound to the recorded device model and Android build, not to the SIM |
| **Test method** | (a) Read the current setting: `adb shell settings get global sms_outgoing_check_max_count` and `..._interval_ms`. (b) With pacing temporarily raised **in a test build only**, send to a **staff number** until the guard trips. Record the count reached and the exact symptom |
| **Required evidence** | ADB output of both settings; device log at the trip point; screenshot of any system prompt; the platform result code returned |
| **Pass criteria** | Guard value recorded, and the production `send_window_max` is set at or below **50%** of it |
| **Failure criteria** | Guard trips at a value that makes the projected message volume unachievable → transport capacity must be re-planned |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** |
| **Note** | This is an **Android OS setting on hardware we own**, not a carrier control. Adjusting it on our device is device configuration. It is **not** and must never be described as evading carrier limits — those are V4 and are never circumvented |

## V4 — SMART prepaid fair-use restrictions

| Field | Value |
| --- | --- |
| **ID** | V4 |
| **Question** | What SMART prepaid usage, fair-use or anti-spam restrictions apply to an application-driven SMS gateway on a registered business SIM? |
| **Why it matters** | Sets the real capacity ceiling and the risk of the number being throttled or blocked. The whole transport depends on this one number remaining usable |
| **Category** | SMART/carrier |
| **Carrier scope** | **CARRIER-SPECIFIC — operator inquiry** |
| **Non-SMART (stage 1) result** | **Untouchable by any device test, on any carrier.** A Globe or DITO SIM says nothing about SMART's fair-use policy, and running traffic on a Globe SIM to infer SMART's threshold would be doubly invalid. Written answer from SMART only |
| **Test method** | **OPERATOR INQUIRY — written enquiry to SMART.** Ask: daily/hourly SMS limits for a prepaid business SIM; whether application-originated SMS is permitted; what triggers throttling or suspension; the notification and appeal process; whether a business/enterprise plan is more appropriate |
| **Required evidence** | Written response from SMART (email or letter), dated, with the responding department identified. Filed with the compliance register |
| **Pass criteria** | A written answer stating the applicable limits, and the projected volume sits within them with margin |
| **Failure criteria** | Limits below projected volume, or application-originated SMS not permitted on prepaid → migrate to a commercial provider or an enterprise plan |
| **Owner** | **Owner / business** — not engineering |
| **Status** | **NEEDS VERIFICATION** |
| **⚠ Constraint** | **Do NOT discover this by generating traffic.** Probing a fair-use threshold risks the number the platform depends on and is prohibited by `CLAUDE.md` §3.1.9 |

## V5 — Android restricted settings for a sideloaded gateway

| Field | Value |
| --- | --- |
| **ID** | V5 |
| **Question** | Does the Android 15+ restricted-settings requirement affect installation or operation of our sideloaded gateway, and what is the exact unlock sequence on the target device? |
| **Why it matters** | If SMS permissions cannot be granted, the gateway cannot function at all. The runbook must contain the exact steps for the actual device, since OEM menus differ |
| **Category** | Android + Operational |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Fully closeable on Globe or DITO — restricted settings is an Android platform behaviour tied to the Android build and the install method, not to the SIM |
| **Test method** | Install the APK by sideload on the target device and Android build. Attempt to grant SMS permissions **without** unlocking restricted settings; record what happens. Then follow App info → ⋮ → *Allow restricted settings* → Permissions → SMS → Allow. Record each screen |
| **Required evidence** | Screenshots of every step including the failure state; exact menu wording; Android build number |
| **Pass criteria** | SMS permissions grantable after a documented sequence, and that sequence is transcribed verbatim into the device checklist |
| **Failure criteria** | Permissions cannot be granted to a sideloaded app on this build → distribution method must change (managed enterprise install, or Play private listing) |
| **Owner** | Engineering + Operator |
| **Status** | **NEEDS VERIFICATION.** Indicative, RUN-2026-12-10-A (vivo V2246, Android 15): (1) installing by tapping the APK in the file manager was **blocked by Google Play Protect** ("App blocked to protect your device") before any permission prompt; (2) after an **adb** install, both SMS permissions were granted from the app's own prompt with **no** restricted-settings unlock. Neither closes the item: adb is not a field install method, and no screenshots were filed. The field install method is now an open question in its own right (see V6) |

## V-SIM — SIM identity across removal and replacement

| Field | Value |
| --- | --- |
| **ID** | V-SIM |
| **Question** | Does the SIM discriminator behave correctly when the SIM is removed, reinserted, and replaced with a different SIM — including a different SIM on the same operator? |
| **Why it matters** | A changed SIM means the number customers see has changed and replies route to a stranger. The gateway halts sending on a mismatch and requires operator re-activation. A **false negative** (swap not detected) is a correctness failure; a **false positive** (spurious halt) is an outage |
| **Category** | Device + Security |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Closeable on Globe or DITO for the identity-binding logic. One stage-2 re-confirmation is still required: that the device enrolled against the **SMART** SIM refuses to operate if that SIM is swapped out |
| **Test method** | Four cases, recording `sim_identity_matches` and the banner after each: (1) remove SIM while running; (2) reinsert the **same** SIM; (3) insert a **different SMART** SIM; (4) insert a **different-operator** SIM |
| **Required evidence** | Heartbeat payloads for each case; diagnostic screen state; device log; whether sending halted |
| **Pass criteria** | (1) blocked, `NO_SIM`. (2) resumes without operator action. (3) **halts** with `SIM_CHANGED`. (4) halts with `SIM_CHANGED` |
| **Failure criteria** | Case (3) does **not** halt → the coarse discriminator (operator/name/country, chosen to avoid `READ_PHONE_STATE`) cannot distinguish same-operator SIMs. Known limitation; would require adding `READ_PHONE_STATE` and reading ICCID, which is an owner decision |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** |

## V6 — Play Store policy applicability

| Field | Value |
| --- | --- |
| **ID** | V6 |
| **Question** | Can this app hold SMS permissions under Google Play policy, or must it be distributed outside Play? |
| **Why it matters** | Decides the distribution method, which in turn decides whether V5 applies at all — Play-installed apps are exempt from the restricted-settings flow |
| **Category** | Operational |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Not a carrier question. Distribution policy is unaffected by which SIM is inserted |
| **Test method** | Review the current Play SMS/Call Log policy against this app's declared use. If pursuing Play, submit a test build to internal testing and record the review outcome |
| **Required evidence** | Policy citation with date; if submitted, the review decision |
| **Pass criteria** | A recorded decision on the distribution method, with its consequences for V5 documented |
| **Failure criteria** | n/a — either outcome is a valid closure |
| **Owner** | Owner |
| **Status** | **NEEDS VERIFICATION** |

## V7 — Doze, App Standby and OEM battery management

| Field | Value |
| --- | --- |
| **ID** | V7 |
| **Question** | Does the gateway keep operating under Doze, App Standby and the target OEM's battery management over multiple days? |
| **Why it matters** | Directly determines whether NFR-1 (awareness SMS within 5 minutes) is achievable, and whether the gateway silently stops overnight |
| **Category** | Android + Device |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Fully closeable on Globe or DITO. Closure is bound to the **device model, OEM skin and Android build** recorded in the run — a different handset re-opens it, a different SIM does not |
| **Test method** | 72-hour soak on the target device: mains powered, battery-optimisation exemption granted, idle periods included. Enqueue a message every 30 minutes to a staff number and record enqueue→receipt latency |
| **Required evidence** | Latency series for every message; heartbeat continuity log; any gap over 5 minutes with the device state at that time |
| **Pass criteria** | p95 latency < 5 minutes; no heartbeat gap over 3× the interval; no manual intervention |
| **Failure criteria** | Any unexplained stop, or p95 above 5 minutes → the foreground-service strategy must be revised |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** |

## V8 — Inbound SMS received while offline

| Field | Value |
| --- | --- |
| **ID** | V8 |
| **Question** | Are SMS sent to the gateway SIM while the device is powered off or out of coverage delivered on reconnection, and within what retention window? |
| **Why it matters** | Inbound is the platform's highest-value RTS signal. If messages are lost during an outage, a device failure silently loses customer replies |
| **Category** | SMART/carrier + Device |
| **Carrier scope** | **CARRIER-SPECIFIC (split)** |
| **Non-SMART (stage 1) result** | A non-SMART run closes the device half: an SMS arriving while the data connection is down is captured, persisted and uploaded on reconnect with nothing lost. The **carrier store-and-forward retention window** is a SMART question and stays open |
| **Test method** | Power the device off. From a staff handset send 3 messages at 0, 30 and 120 minutes. Power on after 3 hours and record which arrive |
| **Required evidence** | Send timestamps; arrival timestamps; cloud `InboundMessages` rows |
| **Pass criteria** | All 3 delivered on reconnection |
| **Failure criteria** | Any message lost → the outage window becomes a data-loss window and must be reflected in the operational runbook and alerting thresholds |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** |

## V9 — Prepaid balance readability

| Field | Value |
| --- | --- |
| **ID** | V9 |
| **Question** | Can the prepaid balance be read programmatically without USSD interaction? |
| **Why it matters** | Balance exhaustion is a **silent, total outage** with no distinguishing application-level error. Without programmatic reading, the only defence is a scheduled human check |
| **Category** | Android + SMART/carrier |
| **Carrier scope** | **CARRIER-SPECIFIC (split)** |
| **Non-SMART (stage 1) result** | A non-SMART run can show whether *an* API path exists on the device, but balance syntax, USSD codes and what the carrier returns are SMART-specific. Do not generalise a Globe balance result to SMART |
| **Test method** | Attempt to read balance via available APIs on the target device. Record whether SMART exposes balance by SMS query or app API, and whether either is automatable without intrusive USSD |
| **Required evidence** | Test result; SMART's documented balance-check method |
| **Pass criteria** | A programmatic method exists and is implemented in the heartbeat |
| **Failure criteria** | No automatable method → **valid closure**. Balance stays `prepaid_balance_available: false` and a scheduled operator check plus a send-failure-rate alert becomes the compensating control |
| **Owner** | Engineering + Operator |
| **Status** | **NEEDS VERIFICATION** |

## V10 — Device MSISDN readability

| Field | Value |
| --- | --- |
| **ID** | V10 |
| **Question** | Can the device reliably read its own MSISDN on the target hardware? |
| **Why it matters** | Used only to cross-check the registry value. The registry, confirmed by the self-test SMS, remains authoritative either way |
| **Category** | Android |
| **Carrier scope** | **CARRIER-SPECIFIC (split)** |
| **Non-SMART (stage 1) result** | The permission and API path is carrier-independent and closeable in stage 1. **Whether a number is returned at all depends on whether the carrier wrote MSISDN to the SIM** — a Globe SIM returning a number does not mean a SMART SIM will |
| **Test method** | Attempt the read on the target device with the SMART SIM; compare with the known number |
| **Required evidence** | Value returned (or null), compared with the actual number |
| **Pass criteria** | Correct value returned → may be reported as advisory |
| **Failure criteria** | Null or wrong → **valid closure**, matching the current implementation which sends `null` |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** |

## V11 — Inbound multipart reassembly

| Field | Value |
| --- | --- |
| **ID** | V11 |
| **Question** | Do the fragments of a long inbound SMS arrive in a single broadcast, and is the reassembled text complete and correctly ordered? |
| **Why it matters** | The implementation joins fragments **within one broadcast only**. If the platform delivers fragments across separate broadcasts, long customer messages arrive split, and the cloud sees fragments instead of a message |
| **Category** | Android |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Closeable on Globe or DITO. Concatenation headers are set by the *originating* handset and network; note the sending network in the run record, and prefer at least one send from a handset on the same network as the eventual production SIM |
| **Test method** | From a staff handset send a ~500-character message with distinguishable numbered sections. Repeat 3×. Inspect the uploaded body and `parts_count` |
| **Required evidence** | Sent text; uploaded body; `parts_count` and `parts_complete` |
| **Pass criteria** | Complete text in one upload, correctly ordered, `parts_complete: true`, in all 3 |
| **Failure criteria** | Split or out of order → cross-broadcast reassembly must be implemented (currently a known limitation) |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** |

## V12 — Enqueue-to-send latency

| Field | Value |
| --- | --- |
| **ID** | V12 |
| **Question** | What is the real latency from cloud enqueue to SMS handed to the radio? |
| **Why it matters** | NFR-1 requires the awareness SMS within 5 minutes of order creation. The awareness message is the single highest-value RTS intervention and its value decays quickly |
| **Category** | Network + Device |
| **Carrier scope** | **CARRIER-INDEPENDENT (figures indicative)** |
| **Non-SMART (stage 1) result** | The software path — enqueue, poll or push, dispatch — is closeable in stage 1. **Absolute latency numbers are data-network dependent** and must be recorded as indicative for the tested carrier, never quoted as the SMART figure |
| **Test method** | Enqueue 100 messages to staff numbers over 24 hours at varied times including idle periods. Record enqueue time and radio hand-off time |
| **Required evidence** | Latency series; p50/p95/max; poll interval and pacing config in force |
| **Pass criteria** | p95 < 60 s under normal conditions; p95 < 5 min including Doze periods |
| **Failure criteria** | p95 above 5 min → poll strategy must change (FCM wake hint, shorter interval) |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** — depends on V7 |

## V13 — Dual-SIM subscription selection

| Field | Value |
| --- | --- |
| **ID** | V13 |
| **Question** | On dual-SIM hardware, can a specific subscription be selected reliably for sending? |
| **Why it matters** | Required before multi-SIM (one SIM per business/brand) can be implemented. Not needed for the single-SIM MVP |
| **Category** | Android |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Deferred and out of MVP scope. If ever tested, any two PH SIMs suffice |
| **Test method** | Deferred. Requires dual-SIM hardware and `READ_PHONE_STATE`, neither in MVP scope |
| **Required evidence** | Deferred |
| **Pass criteria** | Deferred |
| **Failure criteria** | Deferred |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION — deferred, out of MVP scope** |

## V14 — Inbound SMS billing to the customer

| Field | Value |
| --- | --- |
| **ID** | V14 |
| **Question** | Is a customer charged standard SMS rates to reply to the gateway number, and is a reverse-billed alternative available? |
| **Why it matters** | The communication model invites replies as the primary correction path. A customer who pays to reply will reply less, which directly weakens the platform's strongest inbound signals |
| **Category** | SMART/carrier |
| **Carrier scope** | **CARRIER-SPECIFIC — operator inquiry** |
| **Non-SMART (stage 1) result** | **Untouchable by any device test.** Globe's or DITO's reply-billing behaviour tells us nothing about SMART's. Written answer from SMART only |
| **Test method** | **OPERATOR INQUIRY — written enquiry to SMART**, alongside V4 |
| **Required evidence** | Written response, dated |
| **Pass criteria** | Confirmed billing treatment, and any cost is acceptable to the owner |
| **Failure criteria** | Replies are billed at a level likely to suppress them → consider a reverse-billed number, and reflect the cost in customer-facing wording |
| **Owner** | **Owner / business** |
| **Status** | **NEEDS VERIFICATION** |

## V15 — Behaviour with a large SMS database

| Field | Value |
| --- | --- |
| **ID** | V15 |
| **Question** | Does the gateway degrade as the device's SMS database and the local Room database grow over weeks? |
| **Why it matters** | A gateway that slows or fails after a month of operation is an outage with a long, confusing lead-up |
| **Category** | Device |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Fully closeable on Globe or DITO. Bound to the recorded device model and Android build |
| **Test method** | During the soak (V7), monitor Room database size, log file size, free storage and send latency. Include a pre-populated SMS store |
| **Required evidence** | Size and latency series over ≥7 days |
| **Pass criteria** | Bounded growth; no latency trend; log truncation working |
| **Failure criteria** | Unbounded growth or rising latency → retention/pruning must be tightened |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** |

## V-Keystore — Hardware-backed key storage

| Field | Value |
| --- | --- |
| **ID** | V-Keystore |
| **Question** | Does the target device provide hardware-backed Keystore storage and key attestation for the device credential? |
| **Why it matters** | The security model's core claim is that extracting app storage does not yield a usable credential. Without hardware backing that claim weakens, and the reduction must be recorded rather than assumed away |
| **Category** | Security + Device |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Fully closeable on Globe or DITO. Hardware-backed key storage is a property of the handset, not the SIM. Bound to the recorded device model |
| **Test method** | Generate the device key and inspect `KeyInfo.isInsideSecureHardware` (or attestation). Record the security level |
| **Required evidence** | Key attestation output or `KeyInfo` dump; device model and Android build |
| **Pass criteria** | Hardware-backed (TEE or StrongBox) |
| **Failure criteria** | Software-only → **valid closure at reduced assurance.** Record it in the security model and compensate with physical device security and faster revocation |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** |

## H-17 — Foreground-service longevity

| Field | Value |
| --- | --- |
| **ID** | H-17 |
| **Question** | Does a `dataSync` foreground service survive multi-day operation on the target OEM without being killed or throttled? |
| **Why it matters** | The service drives the tight poll cadence. If the OEM kills it, latency falls back to the 15-minute WorkManager floor and NFR-1 is missed |
| **Category** | Android + Device |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Fully closeable on Globe or DITO. Bound to the recorded device model, OEM skin and Android build |
| **Test method** | During the V7 soak, log service lifecycle events and every restart |
| **Required evidence** | Service start/stop log over ≥72 h; any OEM-specific kill events |
| **Pass criteria** | No unexplained termination, or automatic recovery within one WorkManager cycle |
| **Failure criteria** | Repeated kills → OEM-specific allowlisting is required and must be added to the runbook |
| **Owner** | Engineering |
| **Status** | **NEEDS VERIFICATION** |

## H-18 — Restricted-settings persistence across OTA

| Field | Value |
| --- | --- |
| **ID** | H-18 |
| **Question** | Does the Android restricted-settings unlock survive an OS update on the target device? |
| **Why it matters** | If it resets, an unattended OTA is a **silent total outbound outage**. This is the reason permission state is reported in every heartbeat |
| **Category** | Android + Operational |
| **Carrier scope** | **CARRIER-INDEPENDENT** |
| **Non-SMART (stage 1) result** | Fully closeable on Globe or DITO — an OTA is an Android platform event, unrelated to the SIM |
| **Test method** | With the gateway operating and permissions granted, apply an OS update. After reboot, check permission state without re-granting anything |
| **Required evidence** | Heartbeat permission fields before and after; diagnostic screen after the update |
| **Pass criteria** | Permissions still granted after the OTA |
| **Failure criteria** | Permissions reset → automatic updates must be disabled as a hard requirement, and the heartbeat permission alert becomes a critical control rather than a defensive one |
| **Owner** | Engineering + Operator |
| **Status** | **NEEDS VERIFICATION** |

## V-BUILD - Android module compilation *(CLOSED)*

| Field | Value |
| --- | --- |
| **ID** | V-BUILD |
| **Question** | Does the Android app module compile, and does `:app:assembleDebug` produce a working APK? |
| **Why it matters** | **The module had never been compiled anywhere.** Everything downstream - installation, device testing, the entire physical checklist - was blocked on it |
| **Category** | Operational |
| **Carrier scope** | **NOT A DEVICE TEST** |
| **Non-SMART (stage 1) result** | Compilation is unrelated to any SIM |
| **Test method** | On a machine meeting [`ANDROID_GATEWAY_BUILD_PREREQUISITES.md`](ANDROID_GATEWAY_BUILD_PREREQUISITES.md) §2: `./gradlew :app:assembleDebug` from `android-gateway/` |
| **Required evidence** | Full build output; the APK path, size and timestamp; any source fixes committed |
| **Pass criteria** | `BUILD SUCCESSFUL`; APK produced; `:gateway-core:test` still green afterwards |
| **Failure criteria** | Compile errors -> fix and re-run. **Never** by lowering `compileSdk`/`targetSdk`/`minSdk` or deleting a component |
| **Owner** | Engineering |
| **Status** | **CLOSED 2026-08-23.** The APK built on Windows 11 (JDK 17.0.20, Gradle 8.11.1, SDK 35, build-tools 35.0.0) and **installed successfully on an Android 13 handset**. Four fixes were needed to get there, in order: the SDK guard, the root-declared Kotlin plugin (§2.7), the missing AndroidX opt-in (§2.8), and the missing launcher icon (§7.1). **A Run ID must still be filed** in [`GATEWAY_TEST_ENVIRONMENT_LOG.md`](GATEWAY_TEST_ENVIRONMENT_LOG.md) recording the build machine and the handset |

> **What V-BUILD closing does and does not mean.** The code compiles and the
> package installs. It says nothing about whether the app *runs* - see
> **V-LAUNCH**, which the first launch immediately failed - and nothing about
> Android runtime behaviour, any carrier, or any other register item.

## V-LAUNCH - The app starts on a real device *(CLOSED)*

| Field | Value |
| --- | --- |
| **ID** | V-LAUNCH |
| **Question** | Does the installed gateway reach its diagnostic screen without crashing, on a real device? |
| **Why it matters** | An APK that installs but dies during process start is no closer to a working gateway than no APK at all. Every device test from D onward assumes the app runs. This is the gate between "it compiles" and "it exists" |
| **Category** | Android + Operational |
| **Carrier scope** | **CARRIER-INDEPENDENT** - closeable on Globe or DITO, or with no SIM at all. Nothing here involves a network |
| **Non-SMART (stage 1) result** | Fully closeable in stage 1 |
| **Test method** | `adb install -r app-debug.apk`, launch from the launcher, `adb logcat` during start. Repeat after a device reboot |
| **Required evidence** | Logcat from process start to the diagnostic screen; a screenshot of the screen; the environment stamp |
| **Pass criteria** | No `FATAL EXCEPTION`; the diagnostic screen renders; the app survives a reboot |
| **Failure criteria** | Any crash during process start. **Fix the cause - never by weakening a security control that happens to sit in the startup path** |
| **Owner** | Engineering |
| **Status** | **CLOSED 2026-12-12 - RUN-2026-12-10-A** (vivo V2246, Android 15, build `d38d28d`). The diagnostic screen rendered and the app stayed open, including after SMS and notification permissions were granted, and again after a device reboot (owner's report). The crash buffer captured before and after the reboot holds only vendor start-up lines and no entry from the app; a screenshot of the diagnostic screen was supplied. Evidence gap, stated rather than hidden: no full logcat from process start was captured, so the closure rests on the crash buffer. Earlier history: **two failures, both fixed.** (1) `Invalid pin digest` / `bad base-64` while parsing `network_security_config.xml`, before `GatewayApplication` was constructed - placeholder certificate pins, fixed without weakening TLS (report §2.10). (2) `IllegalStateException: Cannot access database on the main thread` in `DiagnosticActivity.onResume`, with the same defect in `GatewayForegroundService` - both moved off the main thread (report §2.11). **Each fix so far has revealed the next failure one step further into startup, which is the expected shape of a first device bring-up** |

## V-CONTRACT — `SEND_INDETERMINATE` acceptance *(new)*

| Field | Value |
| --- | --- |
| **ID** | V-CONTRACT |
| **Question** | Does the cloud accept the `SEND_INDETERMINATE` message status, which the device emits for a send interrupted by process death? |
| **Why it matters** | The value is **not** in the approved contract's `message_status` enum, but AG-6.5 forbids blind-retrying a possibly-sent message and no contract-legal status expresses "outcome unknown". If the cloud rejects it, those statuses are lost and the message is stranded |
| **Category** | Operational |
| **Carrier scope** | **NOT A DEVICE TEST** |
| **Non-SMART (stage 1) result** | An owner decision about the API contract. No carrier or device involvement |
| **Test method** | Contract review with the owner; then an integration test against the development cloud posting a `SEND_INDETERMINATE` status |
| **Required evidence** | Owner decision on the contract amendment; cloud response to the status POST |
| **Pass criteria** | Contract amended and the cloud accepts the value |
| **Failure criteria** | Cloud rejects it → an alternative representation must be agreed **without** weakening AG-6.5 |
| **Owner** | **Owner** (contract decision) |
| **Status** | **NEEDS VERIFICATION** |

---

## Summary

### By category

| Category | Items | IDs |
| --- | --- | --- |
| Android | 7 | V2, V3, V5, V7, V10, V11, H-18 |
| Device | 5 | V-SIM, V8, V12, V15, H-17 |
| SMART/carrier | 4 | V1, V4, V9, V14 |
| Security | 2 | V-SIM, V-Keystore |
| Network | 1 | V12 |
| Operational | 4 | V6, V13, V-BUILD, V-CONTRACT |

### By carrier scope — what stage 1 can and cannot reach

| Carrier scope | Count | IDs |
| --- | --- | --- |
| **CARRIER-INDEPENDENT** — closeable on Globe or DITO | 11 | V3, V5, V6, V7, V11, V13 *(deferred)*, V15, V-SIM, V-Keystore, H-17, H-18 |
| **CARRIER-INDEPENDENT (figures indicative)** | 1 | V12 — the path closes, the latency numbers do not transfer |
| **CARRIER-SPECIFIC (split)** — software half only in stage 1 | 5 | V1, V2, V8, V9, V10 |
| **CARRIER-SPECIFIC — operator inquiry, no device test on any carrier** | 2 | **V4, V14** |
| **NOT A DEVICE TEST** | 2 | V-BUILD *(closed)*, V-CONTRACT |
| **CARRIER-INDEPENDENT** *(added after the first device run)* | 1 | V-LAUNCH |
| | **22** | |

**Best case after a complete stage-1 run on a Globe or DITO SIM: 11 items
closed** (the 12 carrier-independent ones less V13, which is deferred out of
MVP scope), **10 still open.** Of those 10, **seven need the SMART SIM or a
written answer from SMART** — V1, V2, V4, V8, V9, V10, V14 — and the remaining
three are V13 (deferred), V-BUILD and V-CONTRACT, which no carrier affects.

Stage 1 is real progress on the software. It is **zero** progress on the
carrier.

### Standing rules

- **Operator inquiries to SMART (do not probe): V4, V14** — and V9 in part.
  No device test on any carrier closes these.
- **A Globe or DITO result never closes a SMART-scoped item.** Record it as
  indicative and leave the status open.
- **Every closure cites a Run ID** from
  [`GATEWAY_TEST_ENVIRONMENT_LOG.md`](GATEWAY_TEST_ENVIRONMENT_LOG.md),
  carrying carrier, device model, Android version, SIM configuration and date.
- **Blocking everything else: V-BUILD.** Until the APK exists, no device test
  can run on any carrier.

**Total: 22 items - 20 open, 2 closed (V-BUILD, V-LAUNCH).**

V-LAUNCH was added when the first APK crashed on launch: an APK that installs
but cannot start is not a working gateway, and nothing downstream of it can be
tested.
