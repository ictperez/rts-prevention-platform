# RTS Prevention Strategy

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Design. No application code exists. Weights uncalibrated. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md) §2, §10, §11. Where they conflict, `CLAUDE.md` wins. |

---

## Contents

1. [The thesis](#1-the-thesis)
2. [Why orders become RTS](#2-why-orders-become-rts)
3. [The prevention model](#3-the-prevention-model)
4. [The risk model](#4-the-risk-model)
5. [Signal catalogue](#5-signal-catalogue)
6. [Levels and thresholds](#6-levels-and-thresholds)
7. [Intervention playbooks](#7-intervention-playbooks)
8. [Timing](#8-timing)
9. [Measurement and attribution](#9-measurement-and-attribution)
10. [Calibration loop](#10-calibration-loop)
11. [Guardrails](#11-guardrails)
12. [Fairness](#12-fairness)
13. [What this strategy does not claim](#13-what-this-strategy-does-not-claim)

---

## 1. The thesis

**Most RTS is predictable before the parcel is handed to the courier.**

The signals exist early: the customer never confirmed the order, the address is
missing a barangay, the phone number bounces an SMS, the customer replied "I
didn't order this". Each of these is observable *hours to days* before the
courier attempts delivery — and each is cheap to act on at the moment it appears
and expensive to act on later.

The platform's job is therefore not to report returns. It is to:

1. **surface** the orders carrying those signals,
2. **explain** why each one is flagged,
3. **act** on them while acting is still cheap, and
4. **learn** from what happened.

> **This is not an SMS blaster.** A system that reliably sends eleven
> notifications per order and prevents no returns has failed. Every feature must
> answer: *how does this help prevent an order from becoming RTS?*

---

## 2. Why orders become RTS

Grouped by what the platform can actually do about each cause.

| Cause | Preventable? | Where it is caught | Lever |
| --- | --- | --- | --- |
| Customer doesn't recognize the order | **Yes — cheaply** | Awareness SMS, hour zero — **the order summary is what triggers recognition, so it must survive truncation** | Awareness |
| Duplicate or accidental order | **Yes — cheaply** | Awareness + verification | Awareness |
| Fake or fraudulent order | **Yes** | No confirmation + no reachability | Verification |
| Wrong or incomplete address | **Yes** | Verification form; address completeness check | Verification |
| Wrong or unreachable phone | **Yes** | SMS undeliverable; failed contact | Verification |
| Customer changed their mind | **Partly** | Inbound `CANCELLATION_REQUEST` | Intervention |
| Customer not home at attempt | **Yes** | Coordination + inbound `UNAVAILABLE` | Coordination |
| No cash ready on arrival | **Yes** | `OUT_FOR_DELIVERY` message states the exact amount | Coordination |
| Price surprise on arrival | **Yes** | COD total shown at hour zero | Awareness |
| Delivery expectation mismatch | **Partly** | Transit and arrival messaging | Coordination |
| Courier failed to attempt properly | **Partly** | Attempt data + customer reports | Intervention |
| Genuine refusal (product, buyer's remorse) | **No** | — | Cancel early rather than ship |

The last row is important and often misunderstood: an order the customer no
longer wants is **not** a prevention failure. Cancelling it before dispatch is a
*success* — it avoids double freight on a parcel that was never going to be
accepted.

---

## 3. The prevention model

### 3.1 Four levers

| Lever | Mechanism | When | Targets |
| --- | --- | --- | --- |
| **Awareness** | The customer knows the order exists, its contents and its cost | Immediately after creation | Unrecognized, duplicate, price-surprise |
| **Verification** | The customer corrects address, phone, items — **by replying or by opening the link, only if something is wrong** | Before `ORDER_PROCESSING` | Bad address, bad phone, fraud |
| **Coordination** | The customer knows when it arrives and can signal availability | `IN_TRANSIT` → `OUT_FOR_DELIVERY` | Not home, no cash |
| **Intervention** | A human or AI acts on a specific at-risk order | Any risk threshold crossing | Everything else |

### 3.2 Defence in depth

```
  Layer 1  AWARENESS         every order          cheapest, broadest
  Layer 2  VERIFICATION      customer-initiated   catches data errors
                             (reply or link)      at zero friction cost
  Layer 3  RISK DETECTION    every order          continuous, explainable
  Layer 4  INTERVENTION      flagged orders only  expensive, targeted
  Layer 5  RECOVERY          failed deliveries    last line, lowest yield
```

Each layer catches what the previous missed. The economics run strictly
downward: layer 1 costs one SMS per order; layer 5 costs freight already spent
plus operator time, and succeeds least often.

**The strategic implication:** invest in layers 1–3 first. A platform that
implements layer 5 brilliantly and layer 1 poorly will lose money.

---

## 4. The risk model

### 4.1 Non-negotiable: explainability

> **Build an explainable RTS risk model. Do not create an opaque AI-only risk
> score.**

Every score decomposes into the signals that produced it, and an operator must
be able to read, in plain language, why an order is flagged. Not a preference —
a requirement, for four reasons:

1. **Actionability.** A score with no reason cannot be acted on. "This order is
   0.83 risky" tells an agent nothing; "no confirmation, review link unopened
   twice, address missing barangay" tells them exactly what to do.
2. **Tunability.** You cannot improve what you cannot attribute.
3. **Fairness and dispute handling.** Decisions affecting customers must be
   explicable.
4. **Compliance.** Automated-decision transparency (`CLAUDE.md` §13.3.10).

### 4.2 Form

A **transparent additive model**:

```
  score = Σ ( weight(signal) × value(signal) × decay(age(signal)) )
```

- **Weights are configuration**, not code — retuning must not need a deploy.
- **Every contributing signal is persisted with the score**, including its
  weight and its contribution.
- **The model version travels with every score**, so a score computed in March
  remains explainable after an April retune.
- **Scoring is a pure function**: `score(order, signals, config) → {score,
  level, reasons[], model_version}`. No I/O, no ambient clock, no randomness.

### 4.3 Where AI fits

AI may **contribute a signal** — for example, classifying an inbound message as
`UNAVAILABLE` — and that signal enters the additive model like any other, with
its own weight and reason code.

**AI never produces the score.** The moment the score becomes a model output,
every property above is lost.

---

## 5. Signal catalogue

> ### ⚠️ Weights below are PROPOSED PLACEHOLDERS, not calibrated values.
>
> They encode a starting hypothesis about relative importance. They are not
> measurements and must not be presented as such. Calibration requires outcome
> data the project does not yet have (`U12`: baseline RTS rate and volume are
> **UNKNOWN**).

### 5.1 Pre-dispatch signals — the highest-value group

> **⚠️ Revised for the no-click awareness model.** Under
> [`INBOUND_SMS.md`](INBOUND_SMS.md) §1, the awareness SMS tells the customer
> *"if everything is correct, you don't need to do anything."* The platform
> therefore **must not treat doing nothing as evidence of risk** — that would be
> incoherent and unfair, and it would bury genuinely at-risk orders under a
> flagged population of satisfied customers who followed the instruction.
> The engagement signals below were removed for that reason. See §5.7.

| Reason code | Observation | Weight | Why it predicts RTS | Clears when |
| --- | --- | --- | --- | --- |
| `NOT_CONFIRMED` | No **positive** confirmation from seller process or customer | **Low** *(reduced)* | Weak on its own now that confirmation is optional; meaningful only alongside other signals | Order confirmed, or customer replies `ORDER_INFORMATION_CORRECT` |
| `INVALID_PHONE` | Fails validation, unreachable, or **SMS delivery receipt reports failure** | **High** | If the platform can't reach them, neither can the rider. **Objective — needs nothing from the customer** | Valid number confirmed |
| `INCOMPLETE_ADDRESS` | Missing required components | **High** | Riders cannot deliver to an incomplete address. Platform-side check | Address completed |
| `ADDRESS_CORRECTION_PENDING` | Correction requested, not yet applied | **Critical if dispatched** | Shipping to a known-wrong address is a self-inflicted return | Correction applied |
| `CONTACT_CORRECTION_PENDING` | Phone correction requested, not yet applied | **High** | The number on the waybill is known to be wrong | Correction applied |
| `RECIPIENT_CORRECTION_PENDING` | Recipient correction requested, not yet applied | Medium-high | For COD, the wrong recipient means the wrong person is asked for money | Correction applied |
| `ACTIVE_REVIEW_UNANSWERED` | **The platform actively asked for action** (`ORDER_REVIEW_REQUIRED`, per [`INBOUND_SMS.md`](INBOUND_SMS.md) §4.2) and received nothing | Medium | Applies **only** where a question was genuinely asked — never to routine awareness messages | Any customer response |

### 5.2 Explicit customer signals — the strongest predictors

| Reason code | Observation | Weight | Why | Clears when |
| --- | --- | --- | --- | --- |
| `CANCELLATION_REQUESTED` | Customer asked to cancel | **Critical** | Shipping anyway guarantees a return | Cancelled, or explicitly retracted |
| `DID_NOT_ORDER` | Customer denies placing it | **Critical** | Fraudulent or duplicate — near-certain refusal | Investigated and resolved |
| `CUSTOMER_UNAVAILABLE` | Customer states unavailability | High | A stated absence will defeat the attempt | Reschedule confirmed |
| `COMMS_INDICATE_DIFFICULTY` | Message content indicates delivery difficulty | Medium-high | Access, location, timing problems recur | Problem resolved |

> These four are the reason inbound SMS is treated as core infrastructure rather
> than a support convenience. They are the only signals where the customer tells
> you the outcome in advance.
>
> **Under the no-click model this group carries more weight than before.** With
> engagement signals removed, what the customer *says* is now the platform's
> primary source of pre-dispatch intelligence — which is why the inbound pipeline
> ([`INBOUND_SMS.md`](INBOUND_SMS.md)) moved from supplementary to load-bearing.

### 5.3 Delivery-phase signals

| Reason code | Observation | Weight | Why | Clears when |
| --- | --- | --- | --- | --- |
| `DELIVERY_FAILED_ONCE` | One failed attempt | High | The second attempt usually fails for the same reason | Delivered |
| `DELIVERY_FAILED_REPEAT` | Two or more failures | **Critical** | Attempts are finite; RTS is now the default path | Delivered |
| `NO_RESPONSE_TO_CRITICAL` | No response to important delivery notifications | Medium | Silence at the coordination stage predicts absence | Any response |

### 5.4 Negative (risk-reducing) signals

Explicitly modelled. A model that only ever adds risk will flag everything.

| Reason code | Observation | Effect |
| --- | --- | --- |
| `CUSTOMER_CONFIRMED_DETAILS` | **Customer replied affirmatively by SMS** (`ORDER_INFORMATION_CORRECT`) | Clears `NOT_CONFIRMED` |
| `ORDER_REVIEWED` | Customer confirmed details on the form | Clears `NOT_CONFIRMED`, `ACTIVE_REVIEW_UNANSWERED` |
| `RESCHEDULE_CONFIRMED` | Workable time agreed | Clears `CUSTOMER_UNAVAILABLE` |
| `CORRECTION_APPLIED` | Correction landed in Pancake, or was applied manually | Clears the matching `*_CORRECTION_PENDING` |
| `SMS_DELIVERED` | Delivery receipt confirms the awareness SMS reached the handset | Prevents `INVALID_PHONE` from firing |

**A resolved signal is removed, not offset.** Adding a negative weight to
cancel a positive one leaves both in the reason list and makes the explanation
incoherent to the operator reading it.

> **`CUSTOMER_CONFIRMED_DETAILS` is the no-click model's replacement for the
> form click.** A customer who texts back *"tama po"* has confirmed just as
> genuinely as one who tapped a link — at a fraction of the friction. It is
> reached through the inbound pipeline, which is why that pipeline is now
> load-bearing rather than supplementary.

> **Deferred, not discarded.** `READY_TO_RECEIVE` and `DELIVERY_PROBLEM` were
> removed from the intent catalogue in this revision. `READY_TO_RECEIVE` was the
> model's clearest delivery-phase risk-*reducing* signal, and nothing else
> captures "I am home, send it". Reinstatement is recommended once real inbound
> data shows how often customers express it — recorded as Q1 in
> [`INBOUND_SMS_INTENT_CATALOG.md`](INBOUND_SMS_INTENT_CATALOG.md) §13.

### 5.5 Removed signals and why

| Reason code | Status | Why removed |
| --- | --- | --- |
| `REVIEW_LINK_UNOPENED` | **Removed** | The customer is explicitly told a click is unnecessary. Penalising them for believing us is incoherent, and it floods the flagged population with satisfied customers |
| `REVIEW_REMINDER_IGNORED` | **Removed as a general signal** | Survives only as `ACTIVE_REVIEW_UNANSWERED`, which applies where the platform genuinely asked a question |

**What replaced them is better, not merely smaller.** `INVALID_PHONE` driven by
delivery receipts and `INCOMPLETE_ADDRESS` driven by validation are *objective
platform-side facts*. Link-click behaviour was a proxy for engagement, and
engagement was itself a weak proxy for intent to accept a parcel. The model lost
two soft signals and gained two hard ones.

**One caveat, stated plainly.** Removing these signals lowers the platform's
ability to flag a *silent* customer whose order is genuinely wrong in a way the
platform cannot see — a subtly wrong address that passes completeness checks,
say. That case now surfaces only at the delivery attempt. It is an accepted
cost of not over-messaging, and it is a reason the `INCOMPLETE_ADDRESS`
validation rules deserve real investment.

### 5.6 Signals under consideration — NOT APPROVED

Require owner review before implementation; several carry fairness risk:

customer RTS history · order value vs the customer's own history · zone/area
base rate (**fairness risk — see §12**) · time-of-day and order channel · item
category · first-time vs repeat customer · duplicate-order detection.

### 5.7 Decay

Old signals lose weight over time. A failed attempt three weeks ago on a
since-rescheduled order should not dominate today's score. Decay is
per-signal-class and configurable; explicit customer statements
(`DID_NOT_ORDER`, `CANCELLATION_REQUESTED`) decay slowly or not at all, because
a customer who didn't order it still didn't order it.

---

## 6. Levels and thresholds

| Level | Meaning | Default response | Operator cost |
| --- | --- | --- | --- |
| `NONE` | No active signals | Normal flow | Zero |
| `LOW` | Minor signals | Monitor; standard messaging | Zero |
| `MEDIUM` | Meaningful risk | Targeted coordination message; fire `RTS_RISK` | Automated |
| `HIGH` | Likely RTS without action | Intervention + human task | ~5 min |
| `CRITICAL` | Near-certain RTS | Urgent intervention; consider holding dispatch | ~15 min + approval |

Thresholds are configuration (`RISK_SCORE_THRESHOLD_*`). Crossing fires
`RTS_RISK` **once per level per order** — otherwise a recalculating order
generates an intervention storm and the queue becomes noise.

**Threshold-setting is an operations-capacity decision, not a modelling one.**
If `HIGH` produces more interventions than staff can work, the threshold is
wrong regardless of what the model says — an intervention nobody works is not
an intervention.

---

## 7. Intervention playbooks

Each maps reason codes to a concrete, tracked action.

### 7.1 `CONFIRM_INTENT`
**Triggers:** `NOT_CONFIRMED`, `ACTIVE_REVIEW_UNANSWERED`
**When:** Pre-dispatch · **Cost:** Very low · **Expected yield:** Moderate
**Action:** Re-send the review link; if still silent, an agent calls before
dispatch. **Success:** Confirmation, correction, or an early cancellation —
all three are wins. **Failure:** Still silent → decision to ship or hold is an
explicit, recorded judgement, not a default.

### 7.2 `VERIFY_CONTACT`
**Triggers:** `INVALID_PHONE` · **When:** Any · **Cost:** Low · **Yield:** High
**Action:** Try the alternate number; check inbound history; ask Pancake-side
contact records. **Why it works:** An unreachable customer is unreachable for
the rider too — the failure is already determined unless the number is fixed.

### 7.3 `COMPLETE_ADDRESS`
**Triggers:** `INCOMPLETE_ADDRESS` · **When:** Pre-dispatch · **Cost:** Low ·
**Yield:** High
**Action:** Send the review link focused on the address; ask for landmark,
unit/house number, and barangay. **Note:** Barangay-level detail matters far
more in PH addressing than postcode.

### 7.4 `HOLD_DISPATCH`
**Triggers:** `CANCELLATION_REQUESTED`, `DID_NOT_ORDER`,
`ADDRESS_CORRECTION_PENDING` · **When:** Before `COURIER_HANDOVER` ·
**Cost:** Low · **Yield:** **Very high**
**Action:** Block handover pending resolution. **Gated, human-approved, fully
audited** — it mutates Pancake. **This is the single highest-value intervention
in the system:** it converts a certain double-freight loss into a picking
reversal.

### 7.5 `CANCEL_ORDER`
**Triggers:** `DID_NOT_ORDER`, confirmed cancellation · **Cost:** Low ·
**Yield:** Very high
**Action:** Cancel cleanly rather than ship a certain return. Gated,
human-approved, audited.
**Framing that matters:** a cancelled order is **not** lost revenue in the RTS
ledger. That revenue was never going to be collected. It is avoided cost.

### 7.6 `RESCHEDULE_DELIVERY`
**Triggers:** `CUSTOMER_UNAVAILABLE`, `DELIVERY_FAILED_ONCE` · **When:**
Pre-delivery / post-failure · **Cost:** Medium · **Yield:** Moderate-high
**Action:** Capture a workable window, coordinate with the courier where
possible. **Constraint:** what J&T actually supports for rescheduling is
**UNKNOWN (U5/U7)** — do not design around a capability nobody has confirmed.

### 7.7 `RECOVER_FAILED_DELIVERY`
**Triggers:** `DELIVERY_FAILED_ONCE`, `COMMS_INDICATE_DIFFICULTY` · **Cost:** Medium ·
**Yield:** Moderate
**Action:** Contact immediately after failure, establish the cause, fix it
before the next attempt. **Timing is everything** — the window between a failed
attempt and the next one is short, and it is the last cheap moment.

### 7.8 `LAST_CHANCE_CONTACT`
**Triggers:** `CRITICAL` at final attempt · **Cost:** High · **Yield:** Low
**Action:** Direct contact — call, not SMS — before the return is initiated.
**Honest assessment:** low success rate. Included because the alternative is
certain loss, not because it works often.

---

## 8. Timing

```
  prevention value by hour since order creation
  ──────────────────────────────────────────────────────────────────
  H+0    ████████████████████  awareness SMS — customer learns it exists
  H+2    ██████████████████    review link opened, corrections possible
  H+12   ███████████████       reminder still lands before packing
  H+24   ██████████            confirmation call still cheap
  D+2    ██████                packed; corrections cost a repack
  D+3    ███                   handed to courier — freight committed
  D+4    ██                    in transit — coordination only
  D+5    ██                    out for delivery — availability only
  D+6    █                     failed attempt — short recovery window
  D+8    ▏                     RTS initiated — nothing left to do
  ──────────────────────────────────────────────────────────────────
```

Two rules follow directly:

1. **Speed beats sophistication.** An awareness SMS within five minutes
   (NFR-1) is worth more than a better risk model that runs nightly.
2. **Detection latency is intervention latency.** Risk must be recalculated on
   every event (NFR-2), because a threshold crossed at 3pm and noticed at
   midnight has already cost the window.

---

## 9. Measurement and attribution

### 9.1 Primary metric

`RTS rate = RTS orders / dispatched orders`, per cohort and period.

**Baseline is UNKNOWN (U12).** Until the current rate and volume are known, no
target can be set and no improvement can be claimed. Establishing the baseline
is Phase 1 work and blocks any impact assertion.

### 9.2 Leading indicators

Verification rate · confirmation rate · correction rate and
correction-before-dispatch rate · inbound response rate to coordination
messages · first-attempt success rate · failed-delivery recovery rate ·
interventions created/actioned/resolved · `RTS_PREVENTED` count.

### 9.3 `RTS_PREVENTED` is a claim, not a measurement

An order that was at risk and then delivered **may have been delivered anyway.**
The platform therefore:

- records the intervention and the outcome **separately**, never collapsing them
  into a single "prevented" flag;
- supports holdout/control cohorts once volume permits, so effect size can be
  *estimated* rather than asserted (**D9 open**);
- **never reports `RTS_PREVENTED` as a financial saving without stating the
  attribution method.**

### 9.4 Honest attribution ladder

| Level | Method | Strength |
| --- | --- | --- |
| 0 | Count of at-risk-then-delivered orders | **Weak — no counterfactual** |
| 1 | Compare to the pre-platform base rate | Weak — confounded by everything else |
| 2 | Compare intervened vs non-intervened at similar risk | Moderate — selection bias remains |
| 3 | **Randomized holdout at a risk level** | **Strong** |
| 4 | Holdout by intervention type | Strongest; needs volume |

Start at 0, be explicit that it is level 0, and move up as volume allows. A
level-0 number presented as a level-3 result is the most likely way this project
misleads its own owner.

---

## 10. Calibration loop

```
  order ──▶ signals ──▶ score ──▶ intervention ──▶ outcome
     ▲                                                 │
     └──────────── weight adjustment ◀─────────────────┘
```

**Inputs:** `RTSRiskScores` (what was believed and when), `RTSInterventions`
(what was done), `RTSCases.missed_signals` (which signals were present but
under-weighted on orders that shipped and came back), terminal states.

**Process:** quarterly, or after ~200 RTS cases, whichever is sooner. Compare
predicted risk against actual outcomes; identify under- and over-weighted
signals; propose new weights; **test against historical data before applying**;
bump the model version; keep old scores explainable under their original version.

**What would falsify the design.** If signals show no correlation with outcomes
after meaningful volume, the model is wrong and must be rebuilt — not
patched with an opaque classifier. Say so plainly if it happens.

---

## 11. Guardrails

Prevention must not cost more than it saves, in money or in customer goodwill.

| Guardrail | Why | Response if breached |
| --- | --- | --- |
| **SMS opt-out rate** | Over-messaging destroys the channel permanently | Reduce frequency; review templates |
| **Complaint rate** | Trust damage outlives any RTS gain | Review content and timing |
| **Cost per delivered order** | Prevention that costs more than the return is a loss | Retune thresholds |
| **Messages per order** | Direct proxy for annoyance | Enforce caps centrally |
| **Intervention queue depth** | Unworked interventions are theatre | Raise thresholds to match capacity |
| **False-positive rate at CRITICAL** | Holding good orders is its own cost | Recalibrate |

**The failure mode to watch for.** The easiest way to make the primary metric
look good is to message everyone constantly and hold anything uncertain. That
raises opt-outs, delays good orders, and burns operator time — and the RTS
number may still improve, which is what makes it dangerous. The guardrails exist
to make that trade visible.

---

## 12. Fairness

Signals must describe **this order and this customer's own behaviour**.

**Prohibited:** risk features that proxy for protected or socio-economic
characteristics — including scoring by barangay or postcode alone. Area-level
statistics, if ever used, must be advisory to a human, never auto-suppressing,
and must be reviewed with the owner before implementation.

**Why this is in a prevention document and not only a compliance one:** area
base rates would probably *work* as a predictor. That is exactly the problem —
it would systematically deprioritize customers by where they live, on evidence
that has nothing to do with their own conduct. The platform would be encoding a
map of income into a delivery decision.

**Practical rules:** every signal must be explainable to the customer it affects
without embarrassment; no signal may be the sole basis of an automated
suppression; and reason text must be phrased so accidental disclosure is neither
harmful nor accusatory.

---

## 13. What this strategy does not claim

Stated plainly, because overclaiming here is how the project loses the owner's
trust:

1. **The weights are not calibrated.** They are hypotheses (§5).
2. **The baseline is unknown.** No improvement can be quantified yet (`U12`).
3. **`RTS_PREVENTED` is not a measurement** without a control cohort (§9.3).
4. **Not all RTS is preventable.** Genuine refusals exist; the win there is
   cancelling early, not delivering anyway.
5. **The intervention playbooks are untested** — expected yields are judgement,
   not data.
6. **Courier capabilities are UNKNOWN.** Rescheduling may not be supported at
   all (`U5`, `U7`).
7. **Compliance is unverified** (`U11`) and constrains what messaging is
   permitted.

Every one of these becomes measurable once the platform runs. None of them
should be asserted before then.
