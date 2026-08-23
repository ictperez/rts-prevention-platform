# Gateway Test Environment Log

**RTS Prevention Platform** — the record of *where* every physical test result
came from

| | |
| --- | --- |
| **Document version** | 1.1 |
| **Last updated** | 2026-08-23 |
| **Change in 1.1** | The heartbeat now reports the carrier (contract §7.1); run records cross-check it against the SIM actually inserted |
| **Runs recorded** | **0** |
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
| *(none yet — V-BUILD is open, so no APK exists to install)* | | | | | | | | |

---

## Runs

> No physical test run has taken place. The Android module has never been
> compiled — see
> [`ANDROID_GATEWAY_VALIDATION_REPORT.md`](ANDROID_GATEWAY_VALIDATION_REPORT.md)
> §2. **V-BUILD blocks every row in this log.**

---

## Coverage tracker

Fill in as runs accumulate. The point of this table is to make it obvious when
a conclusion is resting on a single handset or a single network.

| Environment dimension | Covered by | Gaps |
| --- | --- | --- |
| Carriers tested | — | SMART (required for stage 2), Globe, DITO |
| Handsets tested | — | The **production** handset must be one of them |
| Android versions tested | — | Android 15+ specifically, for restricted settings (V5, H-18) |
| SIM configurations tested | — | Dual-SIM behaviour is deferred (V13) |

### Questions this tracker is designed to make answerable

- *Was the production handset itself tested, or only a stand-in?*
- *Was any Android 15+ device tested, or is the restricted-settings finding
  from Android 14?*
- *Is any SMART-scoped claim resting on a Globe observation?* — the answer must
  always be **no**.
