# Order Lifecycle

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Design. No application code exists. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md) §5. Where they conflict, `CLAUDE.md` wins. |

---

## Contents

1. [Model](#1-model)
2. [The complete flow](#2-the-complete-flow)
3. [State reference](#3-state-reference)
4. [Transition table](#4-transition-table)
5. [Risk overlay](#5-risk-overlay)
6. [State × automation × template matrix](#6-state--automation--template-matrix)
7. [The intervention window](#7-the-intervention-window)
8. [Event handling rules](#8-event-handling-rules)
9. [Vendor status mapping](#9-vendor-status-mapping)
10. [Inbound SMS flow](#10-inbound-sms-flow)
11. [Edge cases](#11-edge-cases)

---

## 1. Model

An order carries **two independent fields**:

| Field | Values | Meaning |
| --- | --- | --- |
| `lifecycle_state` | The 16 positional states below | *Where the order is* |
| `rts_risk_level` | `NONE` `LOW` `MEDIUM` `HIGH` `CRITICAL` | *How likely it is to come back* |

They are separate because they answer different questions and change
independently. An order can be `IN_TRANSIT` and `CRITICAL`, or `ORDER_CREATED`
and `NONE`. Collapsing risk into the lifecycle would mean an at-risk order loses
track of where it actually is — and the correct intervention depends entirely on
position. Holding dispatch is possible at `ORDER_PACKED` and meaningless at
`OUT_FOR_DELIVERY`.

`RTS_RISK` from the specification's list is therefore a **trigger name**, fired
when `rts_risk_level` crosses a threshold upward — not a state.

---

## 2. The complete flow

```
╔═══════════════════════════════════════════════════════════════════════════════╗
║  PANCAKE — order source of truth                                              ║
╚═══════════════════════════════════════╤═══════════════════════════════════════╝
                                        │ webhook (U3) or poller
                                        ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  ORDER DETECTION                                                              ║
║  verify signature · bound size · validate schema · dedupe source_event_id      ║
╚═══════════════════════════════════════╤═══════════════════════════════════════╝
                                        ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  ORDER STORAGE                                          ► ORDER_CREATED       ║
║  normalize · upsert Orders/OrderItems/Customers · Pancake wins on divergence   ║
╚═══════════════════════════════════════╤═══════════════════════════════════════╝
                                        ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  ORDER AWARENESS                                        ► (state unchanged)   ║
║  ORDER_CONFIRMATION SMS — name · order no. · summary · COD total · address    ║
║  "If everything is correct, you don't need to do anything."                   ║
║  Invites a reply · carries the review link · CREATE_REVIEW_LINK               ║
║  ★ PREVENTION VALUE: HIGHEST — nothing has been spent yet                     ║
╚═══════════════════════════════════════╤═══════════════════════════════════════╝
                                        ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  CUSTOMER VERIFICATION — CUSTOMER-INITIATED, NOT REQUIRED                     ║
║  Reply by SMS, open the form, or do nothing. All three are normal.            ║
╚════════╤════════════════════════╤════════════════════════════╤════════════════╝
         │ confirms               │ requests correction        │ does nothing
         │ (SMS reply OR form)    │ (SMS reply OR form)        │
         ▼                        ▼                            ▼
 ► ORDER_REVIEWED    ► ORDER_CORRECTION_REQUESTED      NO RISK SIGNAL
   NOT_CONFIRMED             │                         proceeds normally
   cleared                   ▼                         ┌──────────────────────┐
                                                       │ EXCEPTION: only if   │
                                                       │ the platform ACTIVELY│
                                                       │ asked (incomplete    │
                                                       │ address, bad phone,  │
                                                       │ high value, high     │
                                                       │ risk) does the order │
                                                       │ enter                │
                                                       │ ORDER_REVIEW_REQUIRED│
                                                       │ and a reminder +     │
                                                       │ ACTIVE_REVIEW_       │
                                                       │ UNANSWERED apply.    │
                                                       └──────────────────────┘
         │        ╔═══════════════════════════════════╗          │
         │        ║  CUSTOMER CORRECTION              ║          │
         │        ║  stored as intent, never applied  ║          │
         │        ║  staff / AI-with-approval review  ║          │
         │        ║  ► ORDER_CORRECTION_APPROVED      ║          │
         │        ║  gated Pancake write + audit      ║          │
         │        ╚═══════════════╤═══════════════════╝          │
         └────────────────────────┼─────────────────────────────-┘
                                  ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  PROCESSING                                             ► ORDER_PROCESSING    ║
║  ★ last low-cost cancellation point                                           ║
╚═══════════════════════════════════════╤═══════════════════════════════════════╝
                                        ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  PACKING                                                ► ORDER_PACKED        ║
║  ⚠ RISK GATE — HIGH/CRITICAL should not pass unreviewed                       ║
╚═══════════════════════════════════════╤═══════════════════════════════════════╝
                                        ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  COURIER HANDOVER                                       ► COURIER_HANDOVER    ║
║  waybill active · Shipments created · COURIER_RECEIVED SMS                    ║
║  ⚠⚠ POINT OF NO RETURN — from here, freight is spent either way               ║
╚═══════════════════════════════════════╤═══════════════════════════════════════╝
                                        ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  IN TRANSIT                                             ► IN_TRANSIT          ║
╚═══════════════════════════════════════╤═══════════════════════════════════════╝
                                        ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  OUT FOR DELIVERY                                       ► OUT_FOR_DELIVERY    ║
║  ★ highest-value coordination message: be available, prepare exact payment    ║
║  ⚠ From here we communicate and guide; we DO NOT control the courier.         ║
║    Never promise a delivery time, reschedule or route the courier has not     ║
║    confirmed.                                                                 ║
╚═══════════════════════════════════════╤═══════════════════════════════════════╝
                                        ▼
╔═══════════════════════════════════════════════════════════════════════════════╗
║  DELIVERY ATTEMPT                                       ► DELIVERY_ATTEMPT    ║
╚════════════════╤══════════════════════════════════════╤═══════════════════════╝
                 ▼                                      ▼
        ► DELIVERED  (terminal)              ► DELIVERY_FAILED
                 │                                      │
                 │                                      ▼
                 │                    ╔═════════════════════════════════════════╗
                 │                    ║  RTS PREVENTION                          ║
                 │                    ║  recalculate → threshold → intervention  ║
                 │                    ║  RESCHEDULE_DELIVERY                     ║
                 │                    ║  RECOVER_FAILED_DELIVERY                 ║
                 │                    ║  LAST_CHANCE_CONTACT                     ║
                 │                    ╚════════╤═══════════════════╤════════════╝
                 │                    recovered│                   │attempts spent
                 │                             ▼                   ▼
                 │                      (retry attempt)         ► RTS
                 │                             │                   │
                 │                             ▼                   ▼
                 └──────────────────────► DELIVERED            RTSCases
                                               │
                                               ▼
                                      ► RTS_PREVENTED
                          (derived: risk ≥ MEDIUM + ≥1 intervention + DELIVERED)
```

**Read this diagram for its economics, not just its arrows.** Prevention value
falls off a cliff at `COURIER_HANDOVER`. Before it, a cancelled order costs a
picking reversal. After it, every outcome costs freight — the only question is
whether it costs freight once or twice.

---

## 3. State reference

| # | State | Set by | Terminal | Prevention actions still available |
| --- | --- | --- | --- | --- |
| 1 | `ORDER_CREATED` | Ingest | No | Everything — awareness, verification, cancellation at near-zero cost |
| 2 | `ORDER_CONFIRMED` | Pancake / platform | No | Verification, correction, cancellation |
| 3 | `ORDER_REVIEW_REQUIRED` | Automation — **only when the platform actively needs action** | No | Reminder, phone verification, cancellation |
| 4 | `ORDER_REVIEWED` | **Inbound SMS reply** or WebCake form | No | Coordination (risk substantially reduced) |
| 5 | `ORDER_CORRECTION_REQUESTED` | **Inbound SMS reply** or WebCake form | No | **Hold dispatch until resolved** |
| 6 | `ORDER_CORRECTION_APPROVED` | Staff / AI+approval | No | Resume normal flow |
| 7 | `ORDER_PROCESSING` | Pancake | No | Correction, cancellation (still cheap) |
| 8 | `ORDER_PACKED` | Pancake | No | Hold dispatch, cancel (picking reversal only) |
| 9 | `COURIER_HANDOVER` | Pancake / J&T | No | Coordination only; recall is expensive |
| 10 | `IN_TRANSIT` | J&T | No | Coordination, reschedule |
| 11 | `OUT_FOR_DELIVERY` | J&T | No | Availability confirmation, payment preparation. **From here the platform is responsible for status communication and customer guidance — it does not control the courier** |
| 12 | `DELIVERY_ATTEMPT` | J&T | No | Real-time contact if the rider reports a problem |
| 13 | `DELIVERY_FAILED` | J&T | No | **Reschedule — the recovery window is open but short** |
| 14 | `DELIVERED` | J&T | **Yes** | None needed |
| 15 | `RTS` | J&T | **Yes** | None — record the case and learn from it |
| 16 | `RTS_PREVENTED` | Platform (derived) | **Yes** | — |

`ORDER_CANCELLED` is **not** in this list. Real orders get cancelled, and an
early cancellation is a prevention *success* rather than a loss. This is open
decision **D7** in `CLAUDE.md` §22.1 and needs the owner's ruling before Phase 2
freezes the state set.

---

## 4. Transition table

Source values: `PANCAKE` · `JNT` · `PLATFORM` · `CUSTOMER` · `STAFF` · `AI`.

| From | To | Trigger | Source | Guard |
| --- | --- | --- | --- | --- |
| — | `ORDER_CREATED` | Order ingested | `PANCAKE` | Not already ingested (dedupe) |
| `ORDER_CREATED` | `ORDER_REVIEW_REQUIRED` | Platform **actively requests** action | `PLATFORM` | One of the §4.1 triggers fires (incomplete address, invalid phone, high value, high risk). **Not the default path** |
| `ORDER_CREATED` | `ORDER_CONFIRMED` | Seller/customer confirmation | `PANCAKE`/`CUSTOMER` | — |
| `ORDER_CREATED` / `ORDER_CONFIRMED` | `ORDER_REVIEWED` | **Customer replies `ORDER_INFORMATION_CORRECT` by SMS** | `CUSTOMER` | Intent resolved against a fresh `ORDER_DETAILS_CONFIRMATION` context |
| any pre-dispatch | `ORDER_REVIEWED` | Customer confirms on the form | `CUSTOMER` | Token valid, unexpired, unused, matches order |
| any pre-dispatch | `ORDER_CORRECTION_REQUESTED` | Customer submits a correction **by form or by SMS reply** | `CUSTOMER` | Token guards for the form; classified correction intent for SMS |
| `ORDER_REVIEWED` | `ORDER_CORRECTION_REQUESTED` | Later correction (form or inbound SMS) | `CUSTOMER` | Order not yet handed over |
| `ORDER_CORRECTION_REQUESTED` | `ORDER_CORRECTION_APPROVED` | Approval recorded | `STAFF`/`AI` | Approver holds the permission; AI only for whitelisted fields with an approval reference |
| `ORDER_CORRECTION_REQUESTED` | `ORDER_REVIEWED` | Correction rejected, original confirmed | `STAFF` | Reason recorded |
| `ORDER_CONFIRMED` / `ORDER_REVIEWED` / `ORDER_CORRECTION_APPROVED` | `ORDER_PROCESSING` | Fulfilment begins | `PANCAKE` | **No unresolved correction request** |
| `ORDER_PROCESSING` | `ORDER_PACKED` | Packed | `PANCAKE` | — |
| `ORDER_PACKED` | `COURIER_HANDOVER` | Waybill created / handed over | `PANCAKE`/`JNT` | **No open `HOLD_DISPATCH` intervention** |
| `COURIER_HANDOVER` | `IN_TRANSIT` | First network scan | `JNT` | — |
| `IN_TRANSIT` | `OUT_FOR_DELIVERY` | Assigned to a rider | `JNT` | — |
| `OUT_FOR_DELIVERY` | `DELIVERY_ATTEMPT` | Attempt recorded | `JNT` | — |
| `DELIVERY_ATTEMPT` | `DELIVERED` | Successful delivery | `JNT` | — |
| `DELIVERY_ATTEMPT` | `DELIVERY_FAILED` | Failed attempt | `JNT` | Increment `attempt_count` |
| `DELIVERY_FAILED` | `OUT_FOR_DELIVERY` | Re-attempt scheduled | `JNT` | Attempts remain |
| `DELIVERY_FAILED` | `RTS` | Return initiated | `JNT` | Attempts exhausted or refused |
| `IN_TRANSIT` / `OUT_FOR_DELIVERY` | `RTS` | Return without a recorded attempt | `JNT` | Record the anomaly — a return with no attempt is worth investigating |
| `DELIVERED` | `RTS_PREVENTED` | Derivation job | `PLATFORM` | Risk reached ≥ `MEDIUM` **and** ≥1 intervention exists |

### 4.1 When `ORDER_REVIEW_REQUIRED` fires

Under the no-click awareness model ([`INBOUND_SMS.md`](INBOUND_SMS.md) §4.2),
this state is **no longer on the default path**. Most orders never enter it.
It fires only where the platform genuinely needs the customer to act:

| Trigger | Why action is genuinely needed |
| --- | --- |
| `INCOMPLETE_ADDRESS` | Undeliverable as written |
| `INVALID_PHONE` | Rider cannot make contact |
| Order value above a configured threshold | Loss exposure justifies the friction |
| Risk already `HIGH` / `CRITICAL` from other signals | Confirmation is worth the ask |
| Prior RTS from this customer *(pending `D10` — fairness review required)* | History-based |

**Only in this state** do `ORDER_REVIEW_REMINDER` and the
`ACTIVE_REVIEW_UNANSWERED` risk signal apply. Everywhere else, silence is normal
and carries no penalty — the platform told the customer it would not.

**Forbidden transitions.** Anything out of `DELIVERED`, `RTS` or
`RTS_PREVENTED` except the single derivation above. A regression attempt is
recorded as a `SystemEvent` and rejected — never applied.

---

## 5. Risk overlay

`rts_risk_level` evolves independently and is recalculated on every relevant
event.

```
   lifecycle ──▶ CREATED  REVIEW_REQ  PROCESSING  HANDOVER  IN_TRANSIT  ATTEMPT  FAILED
                    │         │           │          │          │          │        │
   risk level       ▼         ▼           ▼          ▼          ▼          ▼        ▼
   CRITICAL                                                                      ████
   HIGH                              ▓▓▓▓                                   ▓▓▓▓▓
   MEDIUM                  ▒▒▒▒▒▒▒▒▒▒                    ▒▒▒▒▒▒▒
   LOW           ░░░░░░░░░░                    ░░░░░░░░░
   NONE          ────────────────────────────────────────────────────────────

   ▲ risk rises when: SMS undeliverable, address incomplete, correction
     pending, cancellation requested, did-not-order, unavailable, delivery
     failed, an ACTIVE review request went unanswered
   ▼ risk falls when: customer confirms by SMS or form, correction applied,
     reschedule confirmed, awareness SMS confirmed delivered

   NOT a risk signal: the customer simply not replying. The awareness SMS
   tells them they need not, so silence carries no penalty.
```

Threshold crossings fire `RTS_RISK` **once per level per order**, not on every
recalculation — otherwise a recalculating order would generate an intervention
storm.

| Level | Default response |
| --- | --- |
| `NONE` | Normal flow |
| `LOW` | Monitor; standard messaging |
| `MEDIUM` | Targeted coordination message; fire `RTS_RISK` |
| `HIGH` | Intervention + human task |
| `CRITICAL` | Urgent intervention; consider holding dispatch |

---

## 6. State × automation × template matrix

| State | Trigger | Template | Actions | Prevention purpose |
| --- | --- | --- | --- | --- |
| `ORDER_CREATED` | `ORDER_CREATED` | `ORDER_CONFIRMATION` | `SEND_SMS`, `CREATE_REVIEW_LINK` | Awareness; recognition without a click; catch "I didn't order this" at hour zero |
| `ORDER_REVIEW_REQUIRED` **(exception path only)** | — | `ORDER_REVIEW` | `SEND_SMS` | Ask for the specific thing the platform needs |
| (window elapsed, **review-required orders only**) | review-window-elapsed | `ORDER_REVIEW_REMINDER` | `SEND_SMS`, then raise `ACTIVE_REVIEW_UNANSWERED` | Recover orders where a question went unanswered |
| (inbound reply) | inbound-message-received | — | `LOG_EVENT`, risk update | **Confirmation or correction by SMS — the primary customer path** |
| `ORDER_CONFIRMED` | `ORDER_CONFIRMED` | — | `LOG_EVENT` | Clear risk signals |
| `ORDER_REVIEWED` | `ORDER_REVIEWED` | — | `LOG_EVENT` | Clear `NOT_CONFIRMED`, `REVIEW_*` |
| `ORDER_CORRECTION_REQUESTED` | `ORDER_CORRECTION_REQUESTED` | — | `CREATE_TASK`, `CREATE_RTS_INTERVENTION` | **Hold dispatch until resolved** |
| `ORDER_PROCESSING` | `ORDER_PROCESSING` | `ORDER_PROCESSING` | `SEND_SMS` | Expectations; last easy cancellation |
| `ORDER_PACKED` | `ORDER_PACKED` | `ORDER_PACKED` | `SEND_SMS` | Commitment reinforcement |
| `COURIER_HANDOVER` | `COURIER_HANDOVER` | `COURIER_RECEIVED` | `SEND_SMS` | Introduce courier + tracking; prevents "unknown parcel" refusals |
| `IN_TRANSIT` | `IN_TRANSIT` | `IN_TRANSIT` | `SEND_SMS` | Arrival window awareness |
| `OUT_FOR_DELIVERY` | `OUT_FOR_DELIVERY` | `OUT_FOR_DELIVERY` | `SEND_SMS` | **Be available; prepare exact payment** |
| `DELIVERY_FAILED` | `DELIVERY_FAILED` | `DELIVERY_FAILED` | `SEND_SMS`, `CREATE_RTS_INTERVENTION` | Reschedule before attempts run out |
| (risk crossing) | `RTS_RISK` | `RTS_WARNING` | `SEND_SMS`, `CREATE_RTS_INTERVENTION`, `CREATE_TASK` | Last-chance intervention |
| `DELIVERED` | `DELIVERED` | `DELIVERED` | `SEND_SMS`, `LOG_EVENT` | Closure; dispute reduction |
| `RTS` | `RTS` | — | `LOG_EVENT`, create `RTSCase` | Learn: was it preventable? |

Every row above is configuration, not code. The table is the *expected* initial
configuration, not a hard-coded behaviour.

---

## 7. The intervention window

```
  cost of preventing RTS at each stage
  ────────────────────────────────────────────────────────────────────────────
  ORDER_CREATED        ▏ near zero — one SMS, maybe a cancellation
  ORDER_REVIEW_REQ     ▏ near zero — the customer fixes it themselves
  ORDER_PROCESSING     ▎ small — picking reversal
  ORDER_PACKED         ▌ small — repack
  COURIER_HANDOVER     ████ freight committed
  IN_TRANSIT           █████ freight + coordination effort
  OUT_FOR_DELIVERY     ██████ freight + rider time
  DELIVERY_FAILED      █████████ freight + failed attempt + retry cost
  RTS                  ████████████████ outbound + return + handling + dead stock
  ────────────────────────────────────────────────────────────────────────────
```

**The design consequence:** the platform must concentrate its effort *left* of
`COURIER_HANDOVER`. A verification message that lands within minutes of order
creation is worth more than any number of tracking notifications. The stages
after handover are damage limitation — necessary, but a second line of defence.

---

## 8. Event handling rules

### 8.1 Idempotency

Deduplicate on `(order_id, target_state, source_event_id)`. A duplicate is a
no-op recorded as a duplicate, never a silent discard — silent discards hide
webhook storms and provider bugs.

### 8.2 Out-of-order events

Courier events arrive out of order routinely. Rules:

1. Never regress a terminal state.
2. If an event implies a state already passed, record it as a
   backfill — do not move the order backwards.
3. If a later state arrives before an earlier one, apply the later state and
   record the gap as an anomaly.
4. **Never "fix" an anomaly by inventing the missing transition.** The gap is
   information: it usually means a mapping error or a feed problem.

### 8.3 Late events after terminal

Record as a `SystemEvent`, attach to the shipment history, do not change state.
An `RTS` arriving after `DELIVERED` is a data-quality signal worth alerting on.

### 8.4 Correlation

Every transition carries the correlation ID of the stimulus that caused it, so a
customer interaction can be reconstructed end to end months later.

---

## 9. Vendor status mapping

Vendor status vocabularies are **UNKNOWN** (`U4` for Pancake, `U6` for J&T).
Mapping is therefore a **configurable table**, never a hard-coded `switch`:

```
  vendor status string  →  lifecycle state  →  confidence  →  notes
  ─────────────────────────────────────────────────────────────────
  (populated only from official documentation, with source and date)
```

Rules:

1. An unmapped status maps to `UNKNOWN` and raises a `SystemEvent` for mapping
   review. It is **never** forced into the nearest-looking state.
2. Raw vendor status is stored alongside the mapped value in `ShipmentEvents`,
   so a mapping error is always recoverable by re-mapping history.
3. Mapping changes are versioned; historical events keep the mapping that was
   applied at the time.

---

## 10. Inbound SMS flow

The lifecycle also advances from what customers tell the platform directly.

```
  INBOUND SMS
      │
      ▼
  CUSTOMER IDENTIFICATION ── E.164 normalize → match
      │                       no match → quarantine (stored, never discarded)
      ▼
  ORDER IDENTIFICATION ── 1. explicit reference in the text
      │                   2. order of the most recent outbound message
      │                   3. the single active order
      │                   ambiguous → flagged, routed to staff, NOT guessed
      ▼
  CONVERSATION ── thread per customer, scoped to order where known
      │
      ▼
  CLASSIFICATION ── Layer 0 safety overrides (OPT_OUT, DID_NOT_ORDER) →
      │             exact keyword → pattern → contextual resolution → AI →
      │             human. Method, confidence and matched terms recorded.
      ▼
  HUMAN / AI ACTION ── staff view with order context; AI drafts within its tools
      │
      ▼
  RTS INTERVENTION
```

### 10.1 Intent → lifecycle effect

| Intent | Lifecycle effect | Intervention |
| --- | --- | --- |
| **`ORDER_INFORMATION_CORRECT`** | **→ `ORDER_REVIEWED`** | None — **clears `NOT_CONFIRMED`. The no-click model's primary confirmation path** |
| `DID_NOT_ORDER` | → `ORDER_CORRECTION_REQUESTED` (cancellation) | `HOLD_DISPATCH`, then `CANCEL_ORDER` — **human-approved** |
| `CANCELLATION_REQUEST` | → `ORDER_CORRECTION_REQUESTED` **if still pre-handover** | `HOLD_DISPATCH`, then `CANCEL_ORDER` — human-approved. Post-handover: human review only |
| `ADDRESS_CORRECTION` | → `ORDER_CORRECTION_REQUESTED` | `COMPLETE_ADDRESS`; hold if pre-dispatch |
| `PHONE_CORRECTION` | → `ORDER_CORRECTION_REQUESTED` | `VERIFY_CONTACT` |
| **`RECIPIENT_CORRECTION`** | → `ORDER_CORRECTION_REQUESTED` | Human review — for COD it changes who pays at the door |
| `CUSTOMER_UNAVAILABLE` | None | `RESCHEDULE_DELIVERY` — **never promises a courier reschedule** |
| `DELIVERY_SCHEDULING` | None | Capture preference; task if actionable |
| **`CALL_REQUEST`** | None | Staff task, prioritised by risk level |
| `ORDER_STATUS` / `TRACKING_REQUEST` | None | Reply with **latest known** status; never estimates a time the courier has not given |
| `OPT_OUT` | None | **Immediate suppression**, zero AI in the path. **Not an RTS signal** |
| `GENERAL_QUESTION` / `OTHER` | None | Staff queue |
| **`UNKNOWN` / `NEEDS_HUMAN_REVIEW`** | None | Staff queue — **no automated action of any kind** |

**The asymmetry to notice.** `DID_NOT_ORDER` arriving at hour two is worth more
than every downstream tracking event combined: it converts a certain return into
a cancellation before any freight is committed. This is why the inbound pipeline
is built never to drop a message.

---

## 11. Edge cases

| Case | Handling |
| --- | --- |
| Order deleted or voided in Pancake | Ingest detects absence, records a `SystemEvent`, cancels pending automations. **D7** covers the state question |
| Duplicate orders from one customer | Detected as a risk signal candidate (not yet approved); surfaced to staff, never auto-cancelled |
| Customer opts out mid-journey | All non-exempt messaging stops. Delivery proceeds. Coordination shifts to phone calls by staff |
| Phone number changes after handover | Correction recorded; courier may not accept an update — record the limitation rather than implying it worked |
| Multiple orders, one phone number | Order identification uses the ranked strategy; ambiguity is recorded, not guessed |
| Review token used twice | First state-changing submission wins; the second is refused and rate-limited. Re-viewing may be allowed within the window |
| Courier reports `RTS` with no failed attempt | Applied, and flagged as an anomaly worth investigating with the courier |
| Risk rises after handover | Coordination and reschedule interventions only; `HOLD_DISPATCH` is no longer meaningful |
| Correction approved after dispatch | Audited, applied where possible, and explicitly recorded as post-dispatch — the customer must not be told it was applied if it was not |
| Sheets unavailable during a transition | Transition queues; ordering preserved by correlation and sequence; nothing is dropped |
