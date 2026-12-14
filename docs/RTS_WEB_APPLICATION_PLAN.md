# RTS Web Application — Audit and Plan

| | |
| --- | --- |
| **Document version** | 1.4 |
| **Last updated** | 2026-08-27 |
| **Scope** | The web application that *is* the product. The Android gateway is transport underneath it |
| **Status** | Audit complete; slices 1-7 implemented in `web/`. The web application is now the gateway backend |

---

## 1. Current architecture

```
   ┌──────────────────────────────────────────────────────┐
   │  RTS WEB APPLICATION          web/   SLICES 1-7 EXIST│
   │  Dashboard · Orders · Customers · Messages · Templates│
   │  Automations · Interventions · Conversations · Changes│
   │  Safety     ·  /review/{token} (public, own layout)  │
   │  Lifecycle engine · Risk model · Automation engine   │
   │  Classifier · Action policy · Review tokens          │
   │  Change requests · Immutable audit · Repositories    │
   │  /v1 gateway API: enrol · challenge · token · heartbeat│
   │                       │                              │
   │                 SmsTransport (port)                  │
   └───────────────────────┬──────────────────────────────┘
                 ┌─────────┴──────────┐
                 ▼                    ▼
        FakeSmsTransport      Gateway API  ── BUILT in web/
        in-memory, EXISTS     enrol/auth/heartbeat
                                       │
                              ┌────────┴─────────┐
                              │ cloud/  EXISTS   │  Kotlin bootstrap,
                              │ 4 endpoints, 32  │  not deployed
                              │ tests, undeployed│
                              └────────┬─────────┘
                                       ▼
                          android-gateway/  EXISTS, RUNS
                          APK installed on an Android 13 handset
                                       ▼
                                  SMART SIM ▶ customer
```

| Component | State |
| --- | --- |
| `android-gateway/` | Built, installed, running. 113 core tests. Cannot enrol - nothing to enrol against |
| `cloud/` | The **executable specification**, kept and not deployed. The PHP was ported from it and reproduces its behaviour test for test |
| `web/` | Slices 1-6: domain, risk model, templates, automation engine, inbound classification, interventions, conversations, review tokens, the customer form, change requests and audit. Eleven operator screens plus one public page, 586 tests |
| Pancake / J&T | Not started. Every capability still **UNKNOWN** (CLAUDE.md §22.2) |

**The relationship in one sentence:** the web application decides *what to say and when*; the gateway decides *nothing* and only carries it.

## 2. RTS web application MVP

Taken from what the specification requires, not from what would be nice:

| Capability | Spec | In MVP? |
| --- | --- | --- |
| Ingest and hold orders and customers | §4.2, §16.2 | **Yes** |
| Order lifecycle with idempotent, out-of-order-tolerant transitions | §5.4 | **Yes** |
| Explainable additive risk model with reason codes | §10 | **Yes** |
| Awareness SMS at order creation, no click required | §6.3 | **Yes** |
| Inbound SMS captured, raw body preserved | §9.2 | **Yes** |
| Deterministic keyword classification before any AI | §9.3 | **Yes** |
| Interventions: a tracked action on a specific at-risk order | §11 | **Yes** - this is the product |
| Editable SMS templates | §7.1 | **Yes** |
| Automation engine with conditions as data | §8 | **Yes** |
| WebCake correction form + tokens | §17 | Slice 6 ✅ |
| Pancake / J&T integration | §14, §15 | Blocked on UNKNOWNs |
| AI virtual assistant | §18 | Phase 7, explicitly last |
| Operator console for the gateway | — | Not required by any spec |

## 3. Domain model

Entities the specification names, with no invented fields. Slice 1 implements the first four.

| Entity | Source | Slice 1 |
| --- | --- | --- |
| `Customer` | DATA_MODEL §4.1 | ✅ id, name, phone (E.164), suppression |
| `Order` | §4.2 | ✅ **two state fields** - `lifecycle_state` and `rts_risk_level` (§5.3) - COD amount + currency as decimal strings, address parts, items |
| `OrderEvent` | §4.24 SystemEvents | ✅ append-only timeline, including rejected transitions |
| `RiskScore` | §4.20 | ✅ appended never updated, with reasons and model version |
| `SmsOutbox` / `SMSLogs` | §4.11 | ✅ message, status, segments |
| `InboundMessage` | §4.13 | ✅ raw body preserved |
| `SMSTemplate` | §4.10, §7.3 | Slice 3 ✅ |
| `Automation` / `AutomationRun` | §4.17-18 | Slice 4 ✅ |
| `RTSIntervention` | §4.21, §11.1 | Slice 5 ✅ |
| `OrderChangeRequest` / `OrderChangeAudit` | §4.8-9 | Slice 6 ✅ |
| `GatewayDevice` | §4.16 | Exists in `cloud/` |

Money is a decimal string with its currency. Timestamps are integer milliseconds. Neither is negotiable (§16.3.5, §16.3.7).

## 4. User interface

| Screen | Purpose | Slice 1 |
| --- | --- | --- |
| **Dashboard** | Orders at MEDIUM+ risk, first, above everything else | ✅ |
| **Orders** | The book, with lifecycle and risk side by side | ✅ |
| **Order detail** | Why this order is scored as it is, timeline, messages | ✅ |
| **Customers** | Masked numbers, suppression state | ✅ |
| **Messages** | Outbox by status, inbound verbatim | ✅ |
| **Safety** | The six gates, and which transport is live | ✅ |
| Intervention queue | The operator's actual work list | Slice 5 ✅ |
| Conversation view | Reply beside order context (§9.5) | Slice 5 ✅ (read-only) |
| Templates admin | Edit without a deploy (§7.1) | Slice 3 ✅ (read-only) |
| Automations | Rules, and the run log that explains a message | Slice 4 ✅ (read-only) |

## 5. RTS prevention workflow

```
order created
   → awareness SMS: what, how much, where, "no action needed"   §6.3
   → risk scored from signals, each with a reason code          §10
        │
        ├── risk < MEDIUM → normal flow, coordination messages
        └── risk ≥ MEDIUM → intervention opened, assigned        §11
                 │
customer replies (SMS)                                          §9
   → raw body stored, never edited
   → deterministic keywords first; OPT_OUT and DID_NOT_ORDER are
     Layer 0 and never depend on a model being available
   → intent + order state + confidence → action policy
        │
        ├── ORDER_INFORMATION_CORRECT → clears NOT_CONFIRMED
        ├── ADDRESS_CORRECTION        → change request, high priority
        ├── CANCELLATION / DID_NOT_ORDER → urgent, hold dispatch
        └── UNKNOWN / NEEDS_HUMAN     → staff queue, no automated action
                 │
delivery events (courier)
   → DELIVERY_FAILED raises risk, opens recovery intervention
   → DELIVERED after an intervention on an at-risk order → RTS_PREVENTED
        (a claim, never a measurement - §2.2)
```

Two rules that shape everything: **classification is not authorization** (§9.3), and **silence is a normal answer** (§6.6).

## 6. SMS abstraction

`Rts\Domain\Messaging\SmsTransport` — four methods, implemented in slice 1:

```php
send(OutboundMessage): SendResult          // idempotent on messageId
pollDeliveryEvents(int): DeliveryEvent[]   // until acknowledged
pollInbound(int): InboundMessage[]         // until acknowledged
acknowledge(string[], string[]): void      // after the platform commits
```

- A transport **never decides whether to send**. Gates, consent, suppression and caps are checked in `SmsDispatcher` above it, so a replaced or compromised transport bypasses none of them.
- A transport **never receives order or customer context** - a destination and a body, nothing more. The device enforces the same boundary from its side.
- `FakeSmsTransport` is a **fake, not a mock**: duplicate `messageId` → `DUPLICATE_IGNORED`, expired → refused, events offered until acknowledged. The production adapter will call the gateway API and satisfy the same tests.

## 7. Test strategy

Everything below runs with `php vendor/bin/phpunit`. No phone, no SIM, no network, no credentials.

| Level | What | Slice 1 |
| --- | --- | --- |
| **Unit** | Lifecycle rules, risk scoring (table-driven), gates, transport semantics | 35 tests |
| **Integration** | Send pipeline against a real database; screens through the real router and templates | 27 tests |
| **End-to-end** | A whole order journey - lifecycle, rescoring, reply capture - with nothing transmitted | included above |
| **Safety** *(mandatory, §20.3)* | Default config sends no SMS; a gate opens only for exactly `"true"` | included |
| Contract | Recorded synthetic Pancake/J&T fixtures | when those integrations start |

## 8. Technology decision

### The options, honestly

| Option | Runs on Hostinger shared? | Cost | Reuses `cloud/`? |
| --- | --- | --- | --- |
| **A. PHP 8.3 + MySQL** | **Yes** - it is what shared hosting is | ~$3/mo, domain already owned | No - reimplements 4 endpoints |
| B. Node / TypeScript | No - needs a Node runtime | VPS or serverless | No |
| C. Kotlin/JVM, extending `cloud/` | No - needs a JVM host | VPS or Cloud Run | Entirely |
| D. Static + serverless (Cloudflare) | n/a - different vendor | Free tier | No |

### Recommendation: **A — PHP 8.3+, no framework, PDO, MySQL in production and SQLite locally**

Reasoning, in order of weight:

1. **It runs where you already are.** velotix.eu is at Hostinger; the cheapest shared plan runs PHP and MySQL and gives HTTPS with a trusted certificate. No VPS to patch, no cloud project, no second vendor.
2. **The application is request/response plus cron.** Screens, a gateway API, a scheduled automation tick. That is precisely the shape shared hosting serves well.
3. **It is the least infrastructure that can host the whole product**, rather than a piece of it. B and C both force a VPS you said you do not want.
4. **No framework** keeps the dependency surface near zero, matching how the rest of this repository is built - and PHPUnit is a dev dependency that never ships.

Option D is genuinely cheap and modern, and if you ever want zero servers it is the one to revisit. It is not recommended now because it adds a vendor, a different runtime model, and a migration for the domain, in exchange for something shared hosting already does.

### What happens to the Kotlin cloud bootstrap

**It is not thrown away, and it is not deployed.** It becomes two things:

1. **The executable specification of the gateway API.** Its 32 tests define correct enrol / challenge / token / heartbeat behaviour - including ECDSA verification against real keys. The PHP implementation must satisfy the same contract, and those tests are how we will know it does.
2. **A working local gateway endpoint.** `./gradlew run` still enrols a real handset on a developer machine, which is useful long before any of this is hosted.

The honest cost: **the four gateway endpoints get written twice**, roughly 400 lines of PHP. The alternative is a JVM host, which is the VPS you ruled out. If that trade ever looks wrong, C is the fallback and nothing here forecloses it.

## 8b. Signal derivation — what slice 2 derives

Six of the fourteen signals in §10.3 can be established from data the platform
already holds. The rest are **not approximated** — a reason an operator cannot
trust is worse than no reason.

| Signal | Derived from | Scope |
| --- | --- | --- |
| `NOT_CONFIRMED` | lifecycle state before `ORDER_CONFIRMED` / `ORDER_REVIEWED` | Pre-dispatch only |
| `INCOMPLETE_ADDRESS` | required address components on the order, named individually | Pre-dispatch only |
| `INVALID_PHONE` | the stored number failing E.164 PH validation, **or** a delivery receipt reporting failure | Any |
| `SMS_DELIVERED` | a delivery receipt confirming the handset received a message | Any — clears `INVALID_PHONE` |
| `DELIVERY_FAILED_ONCE` | one applied `DELIVERY_FAILED` transition on the order's timeline | Delivery |
| `DELIVERY_FAILED_REPEAT` | two or more | Delivery |

**Not derived, and why:** the inbound-intent signals (`CANCELLATION_REQUESTED`,
`DID_NOT_ORDER`, `CUSTOMER_UNAVAILABLE`, `COMMS_INDICATE_DIFFICULTY`,
`CUSTOMER_CONFIRMED_DETAILS`) need classification — slice 5. The
`*_CORRECTION_PENDING` family and `CORRECTION_APPLIED` need the change-request
flow — slice 6. `ACTIVE_REVIEW_UNANSWERED` needs review tokens and replies
linked to orders. `NO_RESPONSE_TO_CRITICAL` and `RESCHEDULE_CONFIRMED` need
conversation state.

Two rules the derivation keeps, both easy to get wrong:

- **Absence of a delivery receipt is not a failure.** Whether the carrier
  returns receipts at all is unverified (register V1). Reading silence as
  failure would manufacture `INVALID_PHONE` for every reachable customer.
- **A rejected or duplicate courier event is not an attempt.** Only applied
  transitions count, or a redelivered webhook would escalate an order to
  CRITICAL on its own.

## 8c. Segment cost of the awareness SMS — U15 answered

`CLAUDE.md` §22 records U15 as unknown: whether the ten content elements §6.3
requires fit in one segment. Measured, with the real template and real seed
data:

| Order | Encoding | Septets | Segments |
| --- | --- | --- | --- |
| ord_5001 | GSM-7 | 293 | **2** |
| ord_5002 | GSM-7 | 272 | **2** |
| ord_5003 | GSM-7 | 295 | **2** |
| ord_5004 | GSM-7 | 290 | **2** |

**Two segments, not one, and there is no way to make it one** while carrying
what §6.3 requires. That is the honest cost of the highest-leverage
intervention in the platform, and it is worth it: one prevented return pays for
several thousand of these.

The counting distinguishes GSM-7 from UCS-2 because a single character outside
the GSM alphabet - one curly quote pasted into a template, one accented name -
moves the whole message to UCS-2 and roughly doubles its cost without changing
a word. Ordinary Philippine order data stays in GSM-7; the counter proves it
rather than assuming it.

## 8d. Automation engine — what slice 4 built

`CLAUDE.md` §8 asks for configurable, auditable rules connecting lifecycle
events to actions. Four decisions carry the weight.

**Conditions are inert data and cannot become code.** A condition is
`{field, op, value}` — a field name from a closed namespace, one of eleven
operators, and a literal. There is no expression parser, no callback, no
`eval`, and no place to put one: an unknown field or operator evaluates to
**false** and is logged, never to true. §8.5 requires this because automation
configuration is administrator-editable, and configuration that can execute is
a remote code execution feature with a friendlier name.

The field namespace also has a deliberate hole in it: **there is no address
field.** No `barangay`, no `city`, no `province`, no postcode. §10.3's fairness
constraint forbids risk features that proxy for where someone lives, and an
automation that messaged only certain areas would arrive at the same place by
another route. A test asserts the namespace stays clear of them.

**Evaluation and execution are separate objects.** The engine decides; an
`ActionExecutor` performs. That separation is what makes §8.7's dry-run
*structural* rather than a flag: `DryRunActionExecutor` holds **no
collaborators at all** — no dispatcher, no repositories, no transport — so it
cannot send, write or mutate anything, and a test asserts by reflection that it
has zero properties. A dry-run guarded by `if ($dryRun)` is one negated
condition away from sending a real message; one that holds nothing to send
with is not.

The dry-run suite runs with **every gate open**, deliberately. If it passed
only with `SMS_ALLOW_SEND` closed, it would be testing the gate, not the
dry-run.

**A duplicate is recorded, not dropped.** Every run computes
`{automation_id}:{order_id}:{trigger}:{source_event_id}`, and a key already
seen is a no-op logged as `SKIPPED_DUPLICATE` (§8.6.1). Courier webhooks are
redelivered as a matter of routine; without this, a redelivery is a second SMS
to a customer who already has one. The duplicate check runs *before* conditions
are evaluated — "have we already done this" is settled first — and the
`SKIPPED_DUPLICATE` and `DRY_RUN` rows are themselves excluded when looking a
key up, so a recorded skip cannot block the run it was recording.

**Every run is logged, including the ones that did nothing**, with each
condition stored beside the value it actually compared. "Why did this customer
get this message?" and "why didn't they?" are the same question from opposite
sides, and both are answered from the same table — which is why the run log has
an operator-facing screen and a per-order card rather than living only in the
database.

### What was replaced

`OrderService::recordNewOrder` no longer calls the awareness service. It fires
the `ORDER_CREATED` trigger, and whether a message follows is now a stored
record an administrator owns. The seven awareness tests that used to exercise
the direct call now store `DefaultAutomations::awarenessOnOrderCreated()`
first — which converts them into the regression guard that the message still
goes out through the engine.

**The send path is unchanged.** `SEND_SMS` goes through `MessagingService` →
`SmsDispatcher`, which is where the gates, suppression and the outbox live. The
engine has no transport of its own and cannot acquire one; §8.3's actions
describe intent, and a dedicated executor performs it subject to §3.2.

### Deliberately not built

`CREATE_REVIEW_LINK`, `CREATE_AI_TASK` and `CREATE_RTS_INTERVENTION` exist as
action **types** — §8.3 names them — but are not executable: asking for one
fails the action with the reason it is unavailable ("review tokens do not exist
yet (slice 6)") and the run records `FAILED` rather than pretending. Review
tokens are slice 6, interventions are slice 5, the AI VA is phase 7. `rate_limit` is stored on the automation
record and **not yet enforced**; `SKIPPED_RATE_LIMIT` is reserved for when it
is. Retries and the circuit breaker (§8.6.3, §8.6.8) need a queue, which this
slice does not have.

**One caveat worth stating.** The default idempotency key includes
`source_event_id`. A caller that ingests the same order twice under two
different event ids produces two different keys, and the customer gets two
awareness messages. `recordNewOrder` defaults the id to `intake_{order_id}`,
which is stable per order, so the platform's own path is safe — but an
integration that passes a webhook delivery id instead would not be. Closing
that properly needs the vendor ingest layer (slice 10), where the vendor's own order
identity is available.

## 8e. Inbound classification and interventions — what slice 5 built

`INBOUND_SMS_INTENT_CATALOG.md` and `INBOUND_SMS.md` specify this slice almost
completely. What follows is what was implemented, and — more importantly — what
was deliberately left out.

### The one rule everything else serves

> **Classification is not authorization.**

The catalogue states it; slice 5 makes it structural rather than a promise:

- **The classifier is pure.** It holds a dictionary and a normalizer and nothing
  else — a reflection test asserts exactly those two properties. It has no
  repository, no dispatcher, no order. Producing a classification *cannot*
  change anything.
- **The action policy is pure and holds nothing at all.**
- **`PolicyAction` cannot express a mutation.** Its six members are
  `SUPPRESS_MESSAGING`, `CREATE_INTERVENTION`, `CREATE_TASK`,
  `REPLY_WITH_STATUS`, `ROUTE_TO_STAFF`, `NONE`. There is no `CANCEL_ORDER`, no
  `UPDATE_ADDRESS`, no `WRITE_TO_PANCAKE` — not because the policy declines to
  emit them, but because **they cannot be said**. A policy that could return
  "cancel the order" and merely chose not to would be one bug away from
  cancelling an order because a customer texted the word CANCEL.

The safety suite runs these assertions with the gates **open**. If they passed
only with `SMS_ALLOW_SEND` closed, they would be testing the gate rather than
the authorization rule underneath it.

### Matching layers

Layer 0 (`OPT_OUT`, `DID_NOT_ORDER`) → Layer 1 exact keyword → Layer 2 pattern →
Layer 3 contextual resolution. **There is no Layer 4.** No AI classifier exists
in this build, and §4.1.1 requires that Layers 0–3 never need one: one of those
two intents is a compliance obligation that cannot wait for a model, and the
other is the highest-value RTS signal in the system.

The dictionaries are **configuration** (§12) — 277 rules across 16 intents,
versioned as `dict-2026-12-14.1` (was `dict-2026-08-23.1`; OO, OO PO and OPO added 2026-12-14), injectable and replaceable without touching
the classifier. Every rule was transcribed from §5. **Nothing was added**: an
invented keyword is an invented business rule, and it would fire on real
customer traffic before anyone noticed.

### The collision register is the test suite

§6's fifteen rows are each a real misclassification that plausible code would
produce, and each has a cost. All of them pass, including the two that matter
most:

| Input | Naive | Correct | Why it matters |
| --- | --- | --- | --- |
| `WALA AKONG ORDER` | not home | **`DID_NOT_ORDER`** | Read as "not home", it ships a parcel that was always coming back |
| `STOP THE DELIVERY` | opt-out | **`CANCELLATION_REQUEST`** | Read as an opt-out, it loses the cancellation *and* suppresses a customer who never asked to be suppressed |

Two catalogue rules had to be read carefully to get these right:

- **"Conflicting intents −0.20" is not "multiple intents".** §4.1.3 says
  multiple intents are *normal*. Charging the modifier for mere multiplicity
  demoted `PAKI TAWAG, MALI ADDRESS` below the understanding threshold and lost
  the correction. Only a conflict resolved by *dropping* an intent costs
  confidence.
- **"High-stakes intents ignore the bands."** §8 says so explicitly, and it
  matters: demoting a low-confidence `ADDRESS_CORRECTION` to
  `NEEDS_HUMAN_REVIEW` would erase the risk signal saying a parcel is heading
  for an address the customer already told us was wrong. They route to a human
  *and* keep their identity.

### Interventions

The eight §11.2 types, five §4.21 statuses, and a queue ordered by risk at
creation then age — because an intervention nobody works is not an
intervention, and that ordering is what decides which get worked.

Two properties worth stating:

- **A case is filed at the risk the message caused, not the risk before it.**
  The pipeline updates risk *before* opening the case. A reply that pushes an
  order to HIGH and then queues as LOW is a case an operator reaches hours late.
- **Opening a case changes nothing about the order.** `HOLD_DISPATCH` is a
  request for a person to stop a parcel — recorded and queued. The stopping is a
  gated, approved, audited write that does not exist yet and will not be
  reachable from the pipeline when it does.

### Inbound risk signals — seven derived, five still not

| Reason code | Derived from |
| --- | --- |
| `DID_NOT_ORDER` | the `DID_NOT_ORDER` intent |
| `CANCELLATION_REQUESTED` | `CANCELLATION_REQUEST` |
| `CUSTOMER_UNAVAILABLE` | `CUSTOMER_UNAVAILABLE` |
| `CUSTOMER_CONFIRMED_DETAILS` | `ORDER_INFORMATION_CORRECT` — clears `NOT_CONFIRMED` |
| `ADDRESS_CORRECTION_PENDING` | `ADDRESS_CORRECTION` |
| `CONTACT_CORRECTION_PENDING` | `PHONE_CORRECTION` |
| `RECIPIENT_CORRECTION_PENDING` | `RECIPIENT_CORRECTION` |

**Beyond the five slice 2 named.** The three `*_CORRECTION_PENDING` codes were
added because catalogue §11 states the intent→code mapping verbatim and §7.4's
`HOLD_DISPATCH` playbook depends on them. An `ADDRESS_CORRECTION` that raised no
risk at all would leave the action policy incoherent. They are *pending* until
applied, and the applying is slice 6 — so they persist, which is correct.

**Still not derived, and why:**

| Signal | Missing |
| --- | --- |
| `COMMS_INDICATE_DIFFICULTY` | §11 names the mapping ("`GENERAL_QUESTION` expressing difficulty") but **no dictionary defines what "expressing difficulty" is**. Inventing a keyword list would be inventing a business rule. |
| `RESCHEDULE_CONFIRMED` | §11 attaches it to an *agreed* reschedule — a courier outcome, not a customer reply. What J&T supports is UNKNOWN (U5, U7). |
| `NO_RESPONSE_TO_CRITICAL` | Nothing defines which messages are critical, or the window. |
| `CORRECTION_APPLIED` | Needs the change-request approval flow (slice 6). |
| `ACTIVE_REVIEW_UNANSWERED` | Needs review tokens (slice 6). |

`OPT_OUT` contributes **nothing**, deliberately. Withdrawing consent to
messaging says nothing about willingness to accept a parcel; scoring it would
penalise a customer for exercising a right.

### `RTS_RISK` threshold crossing

Fired on an **upward** crossing into `MEDIUM` or above, **once per level per
order**, recorded in `risk_trigger_fires`. Three properties, each tested:

- The lifecycle state is never touched — risk is an overlay, not a stage (§5.3).
  There is no lifecycle state called `RTS_RISK` and no transition is recorded.
- A jump straight to `CRITICAL` fires **once**, and marks the levels it passed
  through as crossed.
- Falling below and climbing back does **not** re-fire. "Once per level per
  order" is per order, not per episode; re-firing would put the same case in the
  queue twice for one problem that never really went away.

### Two changes outside the inbound path

Both were gaps slice 5 exposed rather than features it wanted:

1. **Suppression is now enforced in `SmsDispatcher`**, keyed on the destination
   number (§9.4 says "to that number"), checked *before* the gate. An opt-out
   that only stopped future callers from choosing to send would not be
   suppression. `MessageStatus::CANCELLED` was added for messages stopped
   platform-side — the one status with no gateway counterpart, because this
   happens entirely before a transport is involved.
2. **`Database::migrate()` now adds missing columns** to tables that already
   exist. `CREATE TABLE IF NOT EXISTS` does nothing to an existing table, so
   every schema change since slice 3 would have broken a developer's local
   database on the first query naming a new column. Additive only — it never
   drops, renames or retypes.

### Deliberately not built

- **No AI classification.** Layer 4 is a later phase and §4.1.1 requires the
  deterministic layers never to depend on one.
- **No auto-reply.** `REPLY_WITH_STATUS` is *permitted* by the policy and
  performed by nothing: no `ORDER_STATUS` template exists, and §13 Q3 leaves open
  whether auto-reply should be on at launch. The refusal is recorded rather than
  a message invented.
- **No `OrderChangeRequest` records.** Corrections are carried on the
  intervention as proposals; the change-request flow is slice 6.
- **No operator write actions in the UI.** Both new screens are read-only.
  Claiming and resolving work through the service and are tested; putting a
  button on them without authentication (§19.2) would be shipping half of an
  action, which is worse than shipping none of it.
- **`READY_TO_RECEIVE` and `DELIVERY_PROBLEM` remain absent.** §2.3 defers them
  and Q1 asks whether to reinstate them. Their absence has a visible cost: a
  `YES` answering an `AVAILABILITY_QUERY` has no intent to be filed under and so
  routes to a person. That is the honest outcome, and it is recorded here rather
  than papered over with an invented category.

## 8f. Review tokens, the customer form and change requests — what slice 6 built

### The chain, and the one thing it must never do

    customer input  →  proposal
    proposal        →  approval
    approved        →  order mutation

**Never customer input → order mutation.** `CustomerReviewService` writes
submissions, change requests and a lifecycle transition, and it cannot touch an
address, a phone number, a recipient or an item — applying lives in
`ChangeRequestService`, behind an approval.

Two structural properties hold that up rather than a rule someone must remember:

- **`Order::save()` will not write an address.** Its upsert has always left
  those columns alone, and slice 6 kept it that way. The one method that can
  change them, `applyApprovedFieldChange`, exists solely so that the only code
  able to move a parcel is code that has already written an audit row. A test
  asserts an ordinary save cannot alter an address.
- **Nothing is approved automatically.** §6.5 marks address *detail* "eligible
  for AI safe-correction later" — later, behind `AI_ALLOW_ACTIONS` which is
  closed, over a tool surface that does not exist, and §18.4.3 makes "safe
  correction" a whitelist a human configures rather than a judgement anything
  makes at runtime. `ReviewRoute::AI_SAFE` is therefore a *classification*, and
  `requiresHuman(aiActionsAllowed: false)` returns true for both routes.

### Token design

32 bytes from the CSPRNG, base64url without padding — 43 characters, 256 bits,
URL-safe without escaping. Stored as SHA-256 and **never** in raw form:

- `ReviewToken` has no field a secret could live in, and `order_review_tokens`
  has no such column. A test enumerates both.
- `TokenMint` is the only object that ever holds one. It has no `__toString`,
  no `toArray`, and a `__debugInfo` that redacts — the ways a secret reaches a
  log are usually a helper that made printing convenient.
- `CREATE_REVIEW_LINK` reports the token **id**, never the secret, because its
  result is written to the automation run log.
- A test dumps every row of every table after a full view-and-submit cycle and
  asserts the raw token appears nowhere.

Plain SHA-256 rather than a password hash is the right call here, not a
shortcut: a password hash is slow to survive an offline attack on a *low-entropy*
secret, and a 256-bit random token has no dictionary to attack. The slowness
would buy nothing and cost a deliberate delay on the one page a customer with
bad mobile data has to load.

### Expiry, single use, revocation

| Behaviour | Rule |
| --- | --- |
| **Expiry** | 48 hours, enforced server-side for viewing *and* submitting. Configurable on the service. |
| **Viewing** | Does **not** consume. A customer who loses signal and reopens the link has not used up their one chance to fix an address. |
| **Submitting** | Consumes, once, after the submission is recorded — so a replayed POST cannot create a second set of requests. |
| **Invalid input** | Does **not** consume. A mistyped phone number must be retryable; consuming there turns a typo into a lost correction and a returned parcel. |
| **After consuming** | Still viewable. A customer who submits and reloads should see their order, not an error suggesting something broke. |
| **Revocation** | Revokes every live token for an order; keeps the first reason; outranks expiry in what the audit reports. |
| **Rate limit** | 40 views per token, then refused. Enough for a flaky connection, not enough to farm. |
| **Malformed** | A token whose expiry is not after its issue is `MALFORMED`, not `EXPIRED` — a construction bug, reported as one. |

Every failure shows the customer **one sentence**, identical in all cases, and
returns 404. "Expired" would tell a stranger the token had once been real. The
operator-facing reason is distinct for every case and lives in the record. A
test asserts both halves.

### The form

Its own layout, not the operator one — a stranger holding a leaked link must not
be handed a navigation bar to the order book. Inline CSS only, no scripts at
all, nothing loaded from a third party (§17.5), 16px inputs so iOS does not zoom,
48px tap targets, real labels. Headers: `Referrer-Policy: no-referrer` (the
token is in the URL), `noindex`, `no-store`, and a CSP of
`default-src 'none'; style-src 'unsafe-inline'; form-action 'self'`.

**Fields:** house/unit and street, barangay, city or municipality, province,
contact number, who will receive it, items or quantity, a free-text note, and a
cancellation checkbox behind a `<details>`. Two buttons: confirm, or send a
correction.

**What it shows:** order number, item names and quantities, the total payable,
recipient, **masked** phone, and the address. `CustomerOrderView` is the control
— it holds no risk score, no lifecycle state, no intervention, no waybill, no
SKU, no unit price. A field that is not on that class cannot be rendered
whatever a template asks for, and a test enumerates its properties.

**What it says:** the specification's three promises, kept. "We have received
your request and are processing it" — never "your order is cancelled", never
"your address has been updated". A customer who believes their order is
cancelled and then receives it will refuse the parcel, which is exactly the
return this platform exists to prevent.

### Change requests and the audit

One request per field, because they are approved one at a time: a barangay
correction and a recipient change have different blast radii, and bundling them
would force an operator to accept both or neither. `currentValue` is frozen at
submission so an approver sees what the customer was looking at.

`PENDING → APPROVED → APPLIED` is the only path to a changed order.
`FAILED → APPLIED` is allowed so a write blocked by a closed gate is retryable
without losing the approval already given. `APPLIED` and `REJECTED` are
terminal.

The audit is immutable in three ways at once: `readonly` throughout, a
repository whose only write method is `append`, and a plain INSERT with a unique
index on the idempotency key. Appending a duplicate raises rather than
replacing — the second caller did not witness the first change. Every outcome
gets a row, including `SKIPPED_GATE`, which is how the trail shows what *would*
have happened when `PANCAKE_ALLOW_WRITES` is opened later. Nothing here writes
to Pancake, and every success row says so in its `error` field.

A cancellation is never applied as a field edit: it stops an order in Pancake,
so it is recorded `SKIPPED_GATE` and worked as a `HOLD_DISPATCH` intervention.
An items change is approved but not written — it changes price, stock and the
COD amount (§6.5), none of which exist to update here; the audit row records the
approval and a person packs to it.

### The last two deferred risk signals

**`CORRECTION_APPLIED`** — only when a request reaches `APPLIED`. `PENDING` and
even `APPROVED` mean the fix has not landed and the parcel is still going to the
old address. Two refinements were needed:

- A *pending* correction now raises `*_CORRECTION_PENDING` from the change
  request itself, not only from an inbound SMS intent. A form correction that
  raised no risk at all would have contradicted §10.3.
- `CORRECTION_APPLIED` is withheld while **any** correction for the order is
  still outstanding. §10.3 says it clears "the matching" pending signal; the
  scorer clears by reason code, which is blunter, so an applied barangay change
  would otherwise have cleared a phone correction still in the queue. Erring
  toward showing risk is the direction the cost asymmetry demands.

**`ACTIVE_REVIEW_UNANSWERED`** — four conditions, all required: the order is in
`ORDER_REVIEW_REQUIRED`, a token was actually issued, the window (24 h) has
elapsed, and no submission arrived. **Silence on any other order is not a
signal and never becomes one** — the awareness SMS tells the customer no action
is needed, and §6.6 is emphatic that penalising them for believing it would be
incoherent and would bury genuinely at-risk orders under satisfied ones. Opening
the form without submitting is not an answer; a confirmation clears the signal
outright.

### Three fixes outside the slice's own scope

Each was a real defect this work exposed:

1. **The applied change never reached the order.** `save()`'s upsert excludes
   address columns — correct for every other caller, and it silently swallowed
   the one write that was authorised. The audit said the barangay changed while
   the order still held the old value: precisely the lie the audit exists to
   prevent. Fixed with the narrow `applyApprovedFieldChange` door rather than by
   loosening `save()`.
2. **The dispatched-address boost sat exactly on the CRITICAL threshold.** The
   weights file already warned that a weight equal to its threshold cannot
   survive decay; the scorer did it anyway, so a parcel visibly heading to a
   known-wrong address read as merely `HIGH` an hour later. Now uses
   `RiskWeights::CRITICAL_WEIGHT`.
3. **The same condition counted twice.** A customer who texts "mali ang address"
   *and* corrects it on the form raised `ADDRESS_CORRECTION_PENDING` twice —
   inflating the score and showing an operator the same reason on two rows. The
   scorer now keeps the strongest signal per reason code.

A fourth, smaller: the HTTP layer reached for the ambient clock, the one place
in the platform that did. `Clock` makes it a dependency, so the customer form is
as reproducible as the domain beneath it.

### Deliberately not built

- **No operator write actions in the UI.** `/changes` is read-only. Approving
  and applying work through the service and are tested, but putting a button on
  a page with no staff authentication (§19.2) would be shipping half of an
  action.
- **No Pancake write.** Gated, and the audit records `SKIPPED_GATE`.
- **No AI safe-correction.** Deferred by §6.5 and gated by `AI_ALLOW_ACTIONS`.
- **No `ORDER_REVIEW_REQUIRED` automation.** §6.6 lists the triggers that should
  put an order into it (incomplete address, invalid phone, a value threshold,
  risk already high). Wiring them is an automation-configuration decision, and
  D10 — whether prior RTS history may trigger it — is still open pending a
  fairness review.
- **No CSRF token.** The form's only state-changing action is authenticated by a
  single-use secret in the URL that an attacker would have to already possess,
  and the CSP sets `form-action 'self'`. Worth revisiting when staff
  authentication arrives and a session cookie exists to ride on.

## 9. Development plan

Each slice ends with something runnable and tested.

| # | Slice | Ends with |
| --- | --- | --- |
| **1** | **Foundation** ✅ | Domain, risk model, repositories, fake transport, five screens, 62 tests |
| **2** | **Signal derivation** ✅ | Six signals derived from stored data; callers name an order, not a list of signals. 100 tests |
| **3** | **Templates + awareness message** ✅ | Editable `SMSTemplates` records with the §7.3 shape, deterministic rendering that fails closed, GSM-7/UCS-2 segment counting, `ORDER_CONFIRMATION` firing at `ORDER_CREATED`. 141 tests |
| **4** | **Automation engine** ✅ | 13 triggers, conditions as inert data, 6 actions, mandatory idempotency with recorded `SKIPPED_DUPLICATE`, per-run decision trace, structural dry-run. 190 tests |
| **5** | **Inbound classification + interventions** ✅ | 16 intents, Layer 0 overrides, contextual resolution, action policy that cannot express a mutation, intervention queue, conversation view, 7 inbound risk signals, RTS_RISK threshold crossing. 446 tests |
| **6** | **WebCake form + change requests** ✅ | Opaque hashed single-use tokens, a standalone mobile-first form, change requests as proposals, an immutable before/after audit, and the last two deferred risk signals. 586 tests |
| **7** | **Gateway API in PHP** ✅ | The four endpoints in `web/`, contract-parity tests against the Kotlin bootstrap, and JDK-generated interop vectors for the signature encodings. 689 tests |
| **8** | **Gateway traffic API** ✅ | Lease/ack/status/inbound, a crash-safe queue whose lease is a timestamp, the device's own payload guard run over real responses, and a fake Android device driving the whole loop locally. 821 tests |
| **9** | **Hosting + live-loop test** ✅ deployed 2026-12-12; live tests 5.1–5.3 passed | Staff sign-in, a staff-only recipient allowlist, `test-order`, a deploy bootstrap for Hostinger (`rts.velotix.eu`, SQLite), gateway 0.2.0, and a reply-context fix. 853 tests. Deployment and the three live tests are in `docs/HOSTINGER_DEPLOYMENT.md` |
| **10** | **Pancake POS, read-only ingest** ✅ deployed and started 2026-12-14 | **Code-complete 2026-12-14**: GET-only client, edge mapping, cron sync, `PANCAKE_ALLOW_READS` gate. J&T remains a later slice, after U5–U7 |

Slices 2-8 need no phone, no hosting and no vendor credentials.

## 8g. The gateway traffic API - what slice 8 built

Full detail: [`GATEWAY_BACKEND_PHP.md`](GATEWAY_BACKEND_PHP.md) §2.3b-§5d.

Four endpoints completing the contract the Android client already implements:
`GET /v1/gateway/messages`, `POST /v1/gateway/messages/ack`,
`POST /v1/gateway/messages/status`, `POST /v1/gateway/inbound`.

### The one rule everything else serves

**The gateway transports an already-authorized job.** By the time a message is
leasable, `SmsDispatcher` has recorded it, checked suppression and passed the
`SMS_ALLOW_SEND` gate. The Android device never decides whether an RTS message
should be sent, and there is no path by which it could: the queue is written by
the send pipeline and read by the endpoints, never the other way round. With the
gate closed nothing is enqueued at all, so a tampered device has nothing to send.

The mirror image holds inbound: the endpoint carries sender, body, timestamps
and ids, and hands them to the existing `InboundPipeline`. Normalization,
classification, intent, intervention and risk stay exactly where slice 5 put
them. The device is transport in both directions.

### A lease is a timestamp

The queue's six states are the smallest model that survives a crash. A row whose
`lease_expires_at` has passed becomes available again with **no write and no
job** - so a dead handset, a dropped network or a lost acknowledgement all
resolve to "offered again", and the device's dedup ledger makes the redelivery
safe. `expires_at` is the only other bound, and it is why no retry engine was
built: a second bound would only give the two a chance to disagree.

### Two identities for one message

The platform's outbox id is `msg_<template category>_<order id>`. That cannot be
the id the device stores in its dedup ledger for a week, so the queue mints an
opaque one and keeps the mapping. Identity is preserved and simply not
disclosed. The rendered body still carries the order number, because §6.3
requires the customer to recognise their own order - the body is the message,
not a field the device parses.

### Four changes outside the endpoints

- **A latent dispatcher bug.** `DUPLICATE_IGNORED` mapped to an outbox status of
  `SENT`. A duplicate dispatch establishes no new fact - the first one already
  set the status, and delivery reports may have advanced it - so a redelivered
  instruction could reset a `DELIVERED` message to `SENT` and destroy the one
  risk-reducing fact it produced. It now records the duplicate and leaves the
  status alone.
- **`SendOutcome::QUEUED_FOR_DEVICE`.** `ACCEPTED` maps to an outbox status of
  `SENT`, which is a plain untruth for a pull transport. The outbox now says
  `QUEUED` until a handset reports otherwise.
- **`DeviceAuthenticator`.** One place for the five bearer-token checks, with
  the one policy difference stated rather than duplicated: `SUSPENDED` is
  refused for traffic but not for the heartbeat, because a suspended device
  must still be able to *hear* that it is suspended.
- **`DeviceRouter`.** The interface §12.3 asks for, with an MVP implementation
  that selects on brand, status and load - and structurally cannot see carrier
  block state.
- **`AndroidPayloadGuard`** in the test support tree: a transcription of the
  device's own `PayloadGuard.kt`, run over real PHP responses. A response that
  looks reasonable but fails that guard would fail on a handset and nowhere
  else.

### Deliberately not built

The retry engine, the rate limiter, the circuit breaker, long-polling, device
commands (the enum defines six; nothing says when to issue one, so `commands`
stays `[]`), `POST /v1/gateway/self-test` (defined in the contract, never called
by `CloudClient`), and staff authentication.

`SMS_ALLOW_SEND` and `PANCAKE_ALLOW_WRITES` remain closed. The fake transport
remains the default: `SMS_TRANSPORT=GATEWAY` selects the queue, and anything
else - absent, empty, misspelled - is the fake, because a typo must never be the
thing that puts a real customer message in front of a real SIM.

## 8h. Hosting and the live-loop test - what slice 9 built

Owner instruction, 2026-12-12: *"use hostinger on velotix.eu, go ahead."* The goal is a real
reply, from a real phone, through the gateway, changing an order's risk on screen, with no
possibility of a message reaching a customer.

### What had to exist before the application could be on the internet

| Change | Why it was a precondition |
| --- | --- |
| **Staff sign-in** (`StaffAuth`, `/login`, `/logout`, `staff:*` commands) | The operator screens show names, addresses and order values and had no authentication. Every staff route is wrapped at the routing table, and `StaffSignInTest` walks the route inventory so a screen added later without the wrapper fails the build. Bcrypt hashes; sessions stored as SHA-256 of a `__Host-` Secure HttpOnly SameSite=Strict cookie; absolute 8h expiry; Origin check plus per-session CSRF token; lockout after 5 failures per email or 20 per address in 15 minutes; one generic failure message |
| **`SMS_RECIPIENT_SCOPE` + `SMS_RECIPIENT_ALLOWLIST`** | Opening `SMS_ALLOW_SEND` used to mean "send to anyone". Now an open gate reaches only listed staff numbers unless the scope is set to exactly `ALL_CUSTOMERS`. An empty list reaches nobody; a send with no named recipient is refused. Checked in the single send path, after suppression |
| **`App::fromEnvironment`, `.env` beside `public/`, `public/.htaccess`** | Shared hosting has no reliable process environment. Real variables win over the file. HTTPS is forced; errors are logged, not shown |
| **SQLite only, by refusal** | The schema is not MySQL-portable (`TEXT PRIMARY KEY`, `ON CONFLICT … DO UPDATE`). A `mysql:` URL now fails at startup with the reason instead of on the first write. **Porting the schema is open work** |
| **`install`, `doctor`, `test-order`** | A live database gets the default template and automation and no demo data. `doctor` checks PHP, extensions, the database location and the gates. `test-order` runs the real ingest path and refuses any phone not on the allowlist |

### Found and fixed on the way

**A reply keyword could answer a message that was never sent.** The reply context came from
the last outbound message *written* to the number, including messages held by a closed gate. A
bare "YES" could therefore be recorded as confirming details the customer had never seen. The
context now uses only `SENT`, `DELIVERED` or `DELIVERY_UNKNOWN` messages; order matching is
unchanged. A reply that arrives before the device reports the send goes to staff review.

**Gateway 0.2.0** fixes the two defects from RUN-2026-12-10-A: texts are no longer stored before
enrolment (and earlier ones are purged on an unenrolled device), while an enrolled device still
keeps every reply received offline until the cloud acknowledges it; and the banner is red until
the device is enrolled.

### Deliberately not built

- **Role differentiation.** Roles are recorded; every screen is read-only, so every role sees
  every screen. Approval becomes its own permission on the first screen that can change
  something.
- **Password reset by email.** `staff:add` over SSH resets a password and ends its sessions.
- **MySQL.** See above.
- **Certificate pinning** in the gateway build, because Let's Encrypt keys rotate on renewal.

