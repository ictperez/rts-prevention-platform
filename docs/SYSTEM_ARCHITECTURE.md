# System Architecture

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Design. No application code exists. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md). Where they conflict, `CLAUDE.md` wins. |

---

## Contents

1. [Architectural goals](#1-architectural-goals)
2. [Architectural style](#2-architectural-style)
3. [Layers](#3-layers)
4. [Modules](#4-modules)
5. [Ports and adapters](#5-ports-and-adapters)
6. [Primary flow — order journey](#6-primary-flow--order-journey)
7. [Secondary flow — inbound SMS](#7-secondary-flow--inbound-sms)
8. [Internal event model](#8-internal-event-model)
9. [Data access architecture](#9-data-access-architecture)
10. [Messaging architecture (multi-SIM)](#10-messaging-architecture-multi-sim)
11. [Verification architecture (WebCake)](#11-verification-architecture-webcake)
12. [AI VA architecture](#12-ai-va-architecture)
13. [Safety architecture](#13-safety-architecture)
14. [Cross-cutting concerns](#14-cross-cutting-concerns)
15. [Failure modes](#15-failure-modes)
16. [Deployment view](#16-deployment-view)
17. [Architectural decisions and open questions](#17-architectural-decisions-and-open-questions)

---

## 1. Architectural goals

Ranked. When two goals conflict, the higher one wins.

| # | Goal | Consequence for the architecture |
| --- | --- | --- |
| 1 | **Cannot accidentally touch production** | Every side effect passes a gate; mocks are the default binding, not a test-only alternative |
| 2 | **Prevent RTS, not just report it** | Risk evaluation is event-driven and inline, not a nightly batch |
| 3 | **Explainable end to end** | Every decision persists its inputs, reasons, and version |
| 4 | **Survive an unreliable substrate** | Sheets, SMS gateways and courier feeds all fail; the design assumes it |
| 5 | **Replaceable storage** | Sheets is a stepping stone; nothing above the repository layer may know it exists |
| 6 | **Vendor behaviour is UNKNOWN** | Vendor specifics live in thin edge adapters that can be rewritten without touching the core |

---

## 2. Architectural style

**Ports and adapters (hexagonal), with an event-driven core.**

Chosen because the two hardest constraints of this project are (a) that every
external system is currently unknown or mocked, and (b) that the storage engine
is explicitly temporary. Both are solved by the same move: the domain talks only
to interfaces it defines, and every external system is an adapter that satisfies
one.

```
        DRIVING ADAPTERS                DOMAIN CORE               DRIVEN ADAPTERS
        (things that call us)        (pure, no I/O)          (things we call)

  ┌──────────────────────┐                                 ┌──────────────────────┐
  │ Pancake webhook/poll │──┐                           ┌──│ PancakeClient        │
  │ SMS inbound webhook  │──┤    ┌─────────────────┐    ├──│ CourierClient (J&T)  │
  │ WebCake form API     │──┼───▶│  APPLICATION    │───▶┤  │ MessageChannel (SMS) │
  │ Staff console API    │──┤    │  SERVICES       │    ├──│ Repository (Sheets)  │
  │ Scheduler / cron     │──┤    ├─────────────────┤    ├──│ Clock / Id / Random  │
  │ Courier webhook/poll │──┘    │  DOMAIN         │    └──│ AiClient             │
  └──────────────────────┘       │  (pure logic)   │       └──────────────────────┘
                                 └─────────────────┘
```

**The rule that makes this work:** the domain core imports nothing from an
adapter. Dependencies point inward only. A change of SMS provider, a move from
Sheets to Postgres, or a discovery that Pancake's API is nothing like we assumed
should each touch exactly one adapter.

---

## 3. Layers

| Layer | Responsibility | May depend on | Purity |
| --- | --- | --- | --- |
| **Edge / adapters (in)** | Receive external input, verify signatures, validate schema, bound sizes | Application services | Impure |
| **Normalization** | Vendor payload → canonical model. Vendor field names stop here | Domain types | Pure |
| **Application services** | Orchestrate use cases; transactions; gate checks; emit events | Domain, ports | Impure (I/O via ports) |
| **Domain core** | Lifecycle rules, risk scoring, template rendering, condition evaluation, token policy | Nothing external | **Pure** |
| **Ports (out)** | Interfaces the domain/application need | Domain types only | Interface only |
| **Adapters (out)** | Sheets, Pancake, J&T, SMS, AI implementations | Ports | Impure |

### 3.1 What "pure" means here

Pure functions take their inputs explicitly and return a value. **No ambient
clock, no ambient randomness, no I/O.** Time and IDs arrive as parameters or via
injected `Clock`/`IdGenerator` ports. This is not stylistic: risk scoring,
template rendering and condition evaluation must be table-testable and
reproducible, because they are the components whose past decisions the platform
must be able to explain months later.

---

## 4. Modules

```
platform/
├── domain/            PURE — no I/O anywhere in this tree
│   ├── order/         canonical Order, Customer, Item, Address, Money, Phone
│   ├── lifecycle/     states, transition table, guards, out-of-order rules
│   ├── risk/          signal extraction, additive scoring, levels, reasons
│   ├── templates/     rendering, variable validation, length/segment logic
│   ├── automation/    condition evaluation, action planning (no execution)
│   ├── conversation/  threading rules, intent rule engine (deterministic)
│   │                  normalization · keyword/pattern layers · contextual
│   │                  resolution · confidence · conflict resolution
│   └── policy/        suppression, consent, frequency caps, quiet hours
│
├── application/       USE CASES — orchestration, impure via ports
│   ├── ingest/        order detection, normalization, upsert, divergence
│   ├── verification/  review tokens, form submission, correction requests
│   ├── messaging/     outbox, send pipeline, delivery receipts
│   ├── inbound/       inbound pipeline, customer/order matching,
│   │                  context assembly, action policy (separate from
│   │                  classification)
│   ├── automation/    trigger dispatch, run execution, retries, idempotency
│   ├── risk/          recalculation triggers, score persistence, threshold fire
│   ├── intervention/  intervention lifecycle, assignment, outcome capture
│   ├── ai/            task queue, tool broker, authorization, logging
│   └── audit/         audit + system event writers
│
├── ports/             INTERFACES ONLY
│   ├── OrderSourcePort        (Pancake)
│   ├── CourierPort            (J&T)
│   ├── MessageChannelPort     (one SIM/gateway)
│   ├── ChannelRouterPort      (selection across channels)
│   ├── RepositoryPort         (per dataset)
│   ├── ClockPort / IdPort / RandomPort
│   ├── TokenHasherPort
│   └── AiPort
│
├── adapters/          IMPLEMENTATIONS — the only impure vendor code
│   ├── pancake/       MockPancakeClient (default) | HttpPancakeClient (gated)
│   ├── courier/       MockCourierClient (default) | JntClient (gated)
│   ├── channels/      MockChannel (default) | GsmModem | AndroidGateway | ApiProvider
│   ├── sheets/        SheetsRepository, write queue, batcher, idempotency ledger
│   ├── ai/            AiClient behind the tool broker
│   └── http/          SafeHttpClient — enforces SAFE_MODE hostname policy
│
├── interfaces/        DRIVING SIDE
│   ├── webhooks/      pancake, courier, sms-inbound, sms-dlr
│   ├── formapi/       WebCake review form backend endpoints
│   ├── console/       staff UI/API
│   └── scheduler/     pollers, review-window sweeper, retention job
│
└── config/            env loading, validation, gate flags, fail-closed defaults
```

**Dependency rule:** `domain` imports nothing outside `domain`. `application`
imports `domain` and `ports`. `adapters` and `interfaces` import `ports` and
`application`. Nothing imports `adapters` except the composition root.

---

## 5. Ports and adapters

### 5.1 Driven ports (the platform calls out)

| Port | Purpose | Default binding | Real binding | Gate |
| --- | --- | --- | --- | --- |
| `OrderSourcePort` | Fetch orders/customers; apply approved corrections | `MockPancakeClient` | `HttpPancakeClient` | `PANCAKE_ALLOW_WRITES` for mutations |
| `CourierPort` | Fetch shipment status and tracking events | `MockCourierClient` | `JntClient` | Read-only; `JNT_ALLOW_BOOKING` stays closed |
| `MessageChannelPort` | Send one SMS; report health | `MockChannel` → outbox | **`AndroidGatewayChannel`** (MVP — owner-operated device on a SMART SIM) | `SMS_ALLOW_SEND` |
| `ChannelRouterPort` | Choose a channel for a message | `SingleChannelRouter` | `PolicyRouter` | — |
| `RepositoryPort` | Persist and read platform-owned data | `InMemoryRepository` | `SheetsRepository` | — |
| `AiPort` | Classification and drafting | `MockAi` / rules only | model provider (**D6 open**) | `AI_ALLOW_ACTIONS` |
| `ClockPort`, `IdPort`, `RandomPort` | Determinism seams | fixed/seeded in tests | system | — |
| `TokenHasherPort` | Hash review tokens | real hash in all envs | same | — |

### 5.2 Driving adapters (the world calls the platform)

| Adapter | Trigger | Protections |
| --- | --- | --- |
| Pancake webhook | Order created/updated (**support UNKNOWN — U3**) | Signature (scheme UNKNOWN), replay window, size limit, idempotent |
| Pancake poller | Fallback and reconciliation | Cursor + overlap window; must exist regardless of webhook support |
| Courier webhook / poller | Shipment events | Dedup by `source_event_id`; out-of-order tolerant |
| SMS inbound webhook / channel poller | Customer replies | Signature where available; else hard-to-guess path + allowlist + logging |
| SMS DLR webhook | Delivery receipts | Same |
| WebCake form API | Customer review/correction | Token validation, rate limit, CSRF, server-side validation |
| Staff console API | Operator actions | AuthN + RBAC + audit |
| Scheduler | Review-window sweep, risk recalculation, retention, health checks | Idempotent by design |

### 5.3 Why mocks are the default binding, not a test fixture

The composition root selects the real adapter **only** when both the environment
declares it and the relevant gate is open. A missing or unparseable flag yields
the mock. This means the accident case — a misconfigured environment, a forgotten
variable, a test run against the wrong profile — degrades to "nothing happened
and it was logged", never to "we texted 4,000 customers".

---

## 6. Primary flow — order journey

The complete mapping requested, from Pancake through to RTS prevention. Each
stage names the component that owns it, the lifecycle state it produces, and the
datasets it writes.

```
┌─────────────────────────────────────────────────────────────────────────────┐
│ 1. PANCAKE                                    source of truth for orders     │
│    Order exists in the merchant's POS.                                       │
└───────────────────────────────┬─────────────────────────────────────────────┘
                                │  webhook (U3) or poller
                                ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 2. ORDER DETECTION            interfaces/webhooks + scheduler/poller         │
│    Receive → verify → dedupe on source_event_id → enqueue                    │
│    Writes: SystemEvents                                                      │
└───────────────────────────────┬─────────────────────────────────────────────┘
                                ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 3. ORDER STORAGE              application/ingest + normalization             │
│    Vendor payload → canonical Order/Customer/Items. Unknown status → UNKNOWN │
│    + SystemEvent. Pancake wins on divergence.                                │
│    State: ORDER_CREATED    Writes: Orders, OrderItems, Customers             │
└───────────────────────────────┬─────────────────────────────────────────────┘
                                ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 4. ORDER AWARENESS            automation ORDER_CREATED → SEND_SMS            │
│    ORDER_CONFIRMATION rendered with name, order no., summary, COD total and  │
│    address — enough to RECOGNISE THE ORDER WITHOUT CLICKING ANYTHING.        │
│    States "if everything is correct, you don't need to do anything",         │
│    invites a reply, and carries the review link for corrections.             │
│    Writes: SMSLogs (or outbox), OrderReviewTokens, AutomationRuns            │
└───────────────────────────────┬─────────────────────────────────────────────┘
                                ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 5. CUSTOMER VERIFICATION      customer-initiated — SILENCE IS THE NORM       │
│    Most orders pass straight through: no reply, no click, no risk signal.    │
│                                                                             │
│    Customer replies "tama po"  → ORDER_REVIEWED  (inbound pipeline, §7)      │
│    Customer opens + confirms   → ORDER_REVIEWED  (WebCake form)              │
│    Customer replies/submits a correction → ORDER_CORRECTION_REQUESTED        │
│    Customer does nothing       → NO PENALTY. Proceeds normally.              │
│                                                                             │
│    ORDER_REVIEW_REQUIRED is now reserved for orders where the platform       │
│    ACTIVELY needs action (incomplete address, invalid phone, high value,     │
│    already-high risk). Only there do reminder and non-response signals apply.│
└───────────────┬─────────────────────────────────────┬───────────────────────┘
                │ confirms                            │ requests correction
                │                                     ▼
                │            ┌────────────────────────────────────────────────┐
                │            │ 6. CUSTOMER CORRECTION                          │
                │            │    State: ORDER_CORRECTION_REQUESTED            │
                │            │    Writes: OrderChangeRequests (intent only)    │
                │            │            ↓ staff or AI-with-approval review   │
                │            │    State: ORDER_CORRECTION_APPROVED             │
                │            │    Gated Pancake write + OrderChangeAudit       │
                │            └────────────────────────┬───────────────────────┘
                ▼                                     ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 7. PROCESSING                 Pancake-driven                                 │
│    State: ORDER_PROCESSING    Last low-cost cancellation point               │
└───────────────────────────────┬─────────────────────────────────────────────┘
                                ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 8. PACKING                    State: ORDER_PACKED                            │
│    ⚠ RISK GATE: an order at HIGH/CRITICAL should not pass here unreviewed.   │
└───────────────────────────────┬─────────────────────────────────────────────┘
                                ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 9. COURIER HANDOVER           State: COURIER_HANDOVER   Waybill active       │
│    Writes: Shipments          Template: COURIER_RECEIVED                     │
│    ⚠ Past this point, preventing RTS costs freight either way.               │
└───────────────────────────────┬─────────────────────────────────────────────┘
                                ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 10. IN TRANSIT                State: IN_TRANSIT   Writes: ShipmentEvents     │
└───────────────────────────────┬─────────────────────────────────────────────┘
                                ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 11. OUT FOR DELIVERY          State: OUT_FOR_DELIVERY                        │
│     Highest-value coordination message. Reply invites inbound signal.        │
└───────────────────────────────┬─────────────────────────────────────────────┘
                                ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│ 12. DELIVERY ATTEMPT          State: DELIVERY_ATTEMPT                        │
└───────────────┬─────────────────────────────────────┬───────────────────────┘
                ▼                                     ▼
     ┌────────────────────┐                ┌──────────────────────────────────┐
     │ 13a. DELIVERED     │                │ 13b. DELIVERY_FAILED             │
     │ terminal (success) │                │ risk jumps; recovery window opens│
     └─────────┬──────────┘                └────────────────┬─────────────────┘
               │                                            ▼
               │                        ┌───────────────────────────────────────┐
               │                        │ 14. RTS PREVENTION                    │
               │                        │  risk recalculated → threshold →      │
               │                        │  CREATE_RTS_INTERVENTION              │
               │                        │  RESCHEDULE / RECOVER / LAST_CHANCE   │
               │                        │  Writes: RTSRiskScores,               │
               │                        │          RTSInterventions             │
               │                        └───────┬───────────────────┬───────────┘
               │                       recovered│                   │exhausted
               ▼                                ▼                   ▼
        (order closed)                    DELIVERED              RTS
                                                │                   │
                                                ▼                   ▼
                                        RTS_PREVENTED           RTSCases
                                     (risk≥MEDIUM + intervention
                                      + delivered — derived only)
```

**Note on stage 14.** RTS prevention is drawn at the end because that is where
it is most visible, but it is *active from stage 3 onward*. Risk is recalculated
on every event in the chain. The interventions that work best are the ones fired
at stages 4–6, before any freight has been spent.

---

## 7. Secondary flow — inbound SMS

```
┌──────────────────────────────────────────────────────────────────────────────┐
│ INBOUND SMS                                                                   │
│   Provider webhook or channel poller → interfaces/webhooks/sms-inbound        │
│   Signature verified · size bounded · schema validated · dedup by provider id │
│   Writes: InboundMessages (raw, immutable)                                    │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ NORMALIZE                         domain/conversation (pure)                  │
│   Trim · uppercase · strip diacritics/emoji · collapse repeats ·              │
│   expand shorthand.  RAW IS PRESERVED AND IMMUTABLE.  Never translates.       │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ CUSTOMER IDENTIFICATION           application/inbound                         │
│   Normalize to E.164 (+63…) → match Customers.phone_e164                      │
│   No match → quarantine queue. STILL STORED. Never discarded.                 │
│   Writes: InboundMessages.customer_id, match_confidence                       │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ ORDER IDENTIFICATION                                                          │
│   Ranked, best-effort:                                                        │
│     1. explicit order reference in the message body                           │
│     2. the order referenced by the most recent outbound message to this number│
│     3. the single active order for this customer                              │
│   Two or more candidates → record AMBIGUOUS. Do not guess. Route to staff.    │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ CONVERSATION                                                                  │
│   Find or open a thread for (customer, order?) → append message               │
│   Writes: Conversations, ConversationMessages                                 │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ CONVERSATION CONTEXT              application/inbound                         │
│   Assemble: last outbound template + its expected_reply_context ·             │
│   recent messages · order state · shipment state · open change requests ·     │
│   open interventions · available actions.                                     │
│   Without this, "YES" cannot be resolved to any meaning.                      │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ CLASSIFICATION                ── LAYERED, DETERMINISTIC FIRST ──              │
│                                                                               │
│   Layer 0  SAFETY OVERRIDES   OPT_OUT · DID_NOT_ORDER                         │
│            Never model-dependent, never bypassed by context.                  │
│   Layer 1  EXACT KEYWORD      method = KEYWORD  · longest match wins          │
│   Layer 2  PATTERN            method = PATTERN  · anchored, entity extraction │
│   Layer 3  CONTEXTUAL         resolve affirmatives/negations against the      │
│            RESOLUTION         expected_reply_context; stale context → human   │
│   Layer 4  AI (gated, later)  method = AI · message passed as DATA ·          │
│            confidence capped BELOW any deterministic match                    │
│   Layer 5  HUMAN ESCALATION   method = HUMAN · UNKNOWN | NEEDS_HUMAN_REVIEW   │
│                                                                               │
│   Multi-intent is normal — store a LIST. Conflicts resolve toward the         │
│   cheaper error (a needless review, not a missed correction).                 │
│   Writes: ConversationMessages (intents[], confidence, method,                │
│           matched_keywords, context, order_state_at_classification), AITasks  │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ ACTION POLICY                     application/inbound                         │
│   CLASSIFICATION IS NOT AUTHORIZATION.                                        │
│   intent + order state + shipment state + confidence + gates                  │
│     → permitted action | human review | nothing.                              │
│   High-stakes intents route to a human regardless of confidence.              │
│   Refusals are recorded, not silently dropped.                                │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ RISK UPDATE                       domain/risk (pure)                          │
│   Intent contributes a signal → recompute → append RTSRiskScores              │
│   Positive intents (ORDER_INFORMATION_CORRECT) lower risk and clear           │
│   NOT_CONFIRMED; they are not ignored.                                        │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ HUMAN / AI ACTION                                                             │
│   Staff conversation view, shown beside order timeline + risk reasons         │
│   AI may draft or classify; high-risk actions need explicit authorization     │
└────────────────────────────────┬─────────────────────────────────────────────┘
                                 ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│ RTS INTERVENTION                                                              │
│   Intent → intervention type:                                                 │
│     DID_NOT_ORDER / CANCELLATION_REQUEST → HOLD_DISPATCH, CANCEL_ORDER        │
│     ADDRESS_ / PHONE_ / RECIPIENT_CORRECTION → correction request + hold      │
│     CUSTOMER_UNAVAILABLE / DELIVERY_SCHEDULING → RESCHEDULE_DELIVERY          │
│     CALL_REQUEST                          → staff task, prioritised by risk   │
│     ORDER_INFORMATION_CORRECT             → clears NOT_CONFIRMED (no action)  │
│   Writes: RTSInterventions, OrderChangeRequests, AuditLogs                    │
└──────────────────────────────────────────────────────────────────────────────┘
```

**Design note.** Inbound is the only channel through which the customer can tell
the platform something it cannot observe. `DID_NOT_ORDER` arriving at hour two is
worth more than every tracking event combined — it converts a guaranteed return
into a cancellation before a peso of freight is spent. The pipeline is therefore
built to never drop a message: unmatched numbers are quarantined, not discarded;
ambiguous orders are flagged, not guessed.

**Under the no-click awareness model this pipeline is load-bearing, not
supplementary.** Customers are told they need not click anything and are invited
to reply in their own words, so the reply is now the primary correction channel
and the primary source of positive confirmation. Full specification:
[`INBOUND_SMS.md`](INBOUND_SMS.md); dictionaries and action policy:
[`INBOUND_SMS_INTENT_CATALOG.md`](INBOUND_SMS_INTENT_CATALOG.md).

**Dependency worth repeating here:** inviting replies requires a number that can
receive them, and the feasibility research found that a registered Philippine
alphanumeric sender ID is one-way (§5 of that document). This is blocking
unknown **B2**, and this model raises its severity.

---

## 8. Internal event model

Application services communicate through **domain events** on an in-process bus
(MVP). The bus is a port, so it can become a real queue later without changing
publishers.

| Event | Raised by | Consumed by |
| --- | --- | --- |
| `OrderIngested` | ingest | automation, risk |
| `LifecycleTransitioned` | lifecycle | automation, risk, audit |
| `ReviewLinkIssued` | verification | messaging |
| `ReviewSubmitted` | verification | lifecycle, risk |
| `CorrectionRequested` | verification / inbound | risk, intervention, staff queue |
| `CorrectionApplied` | verification | risk (clears signal), audit |
| `InboundMessageReceived` | inbound | conversation, risk, ai |
| `MessageIntentClassified` | inbound / ai | risk, intervention |
| `RiskLevelChanged` | risk | automation (`RTS_RISK`), intervention |
| `ShipmentEventRecorded` | courier ingest | lifecycle, risk |
| `MessageSent` / `MessageDelivered` / `MessageFailed` | messaging | risk (`INVALID_PHONE`), audit |
| `InterventionResolved` | intervention | metrics, `RTS_PREVENTED` derivation |

**Guarantees.** At-least-once delivery, exactly-once *effect*. Every consumer is
idempotent on `(event_type, source_event_id, order_id)`. Handler failure is
isolated: one failing consumer never blocks another.

---

## 9. Data access architecture

Google Sheets is the MVP store. Its weaknesses (no transactions, no referential
integrity, quota limits, type coercion) are contained by a repository layer that
nothing may bypass.

```
application services
        │  canonical domain objects only
        ▼
┌───────────────────────────────────────────────────────────┐
│ RepositoryPort (per dataset)                              │
│   findById · findBy · append · update · appendIfAbsent    │
└───────────────────────┬───────────────────────────────────┘
                        ▼
┌───────────────────────────────────────────────────────────┐
│ SheetsRepository                                           │
│   ├── Idempotency ledger   (key → prior result; replay)   │
│   ├── Write queue + batcher (coalesce, respect quota)     │
│   ├── Read cache with TTL   (hot orders, templates)       │
│   ├── Type codec            (ISO-8601 text, decimal money,│
│   │                          E.164 text, JSON for lists)  │
│   └── Retry + circuit breaker                             │
└───────────────────────┬───────────────────────────────────┘
                        ▼
                Google Sheets API   (quotas UNKNOWN — U10)
```

Rules: platform-generated IDs, never row numbers. Append-only for all event-like
datasets. `AuditLogs` and `OrderChangeAudit` are immutable — the repository
exposes no update or delete for them at all, so the immutability rule cannot be
violated by a caller mistake.

**Migration path (Phase 6):** implement `PostgresRepository` against the same
port, run both in shadow mode, compare, cut over. No business logic changes.

---

## 10. Messaging architecture (multi-SIM)

```
automation / staff / AI
        │  SendRequest{order, template, variables, class}
        ▼
┌──────────────────────────────────────────────────────────────┐
│ SEND PIPELINE — every check runs for every message,          │
│ including retries and AI-originated sends. No bypass exists. │
│                                                              │
│  1. Suppression check      opt-out → permanent fail, no retry│
│  2. Consent check          PROMOTIONAL needs marketing consent│
│  3. Frequency cap          per order, per customer            │
│  4. Quiet hours            unless explicitly exempted         │
│  5. Dedup                  (order, category, state)           │
│  6. Render                 pure; missing variable → fail      │
│  7. Length / segment calc  cost logged                        │
│  8. Channel selection      ChannelRouterPort                  │
│  9. GATE: SMS_ALLOW_SEND ──false──▶ OUTBOX (file + SMSLogs)   │
│                          └─true───▶ MessageChannelPort        │
│ 10. Persist SMSLogs with template id + version                │
└──────────────────────────────────────────────────────────────┘
```

### 10.1 Channel abstraction

`MessageChannelPort`: `send(message) → result`, `health() → status`,
`capabilities()`. Implementations: `MockChannel` (default) and
**`AndroidGatewayChannel`** — the MVP transport, an owner-operated Android
device on a SMART prepaid SIM (**`D3` resolved**; see
[`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md)).

**No commercial SMS provider is used in the MVP.** A provider adapter would
implement the same port, which is what makes the eventual migration a swap
rather than a rewrite.

**The gateway sits strictly downstream of the send pipeline and adds no
bypass.** Suppression, consent, caps, quiet hours, dedup, rendering and the
`SMS_ALLOW_SEND` gate all execute before a message reaches a device queue — so
with the gate closed nothing is ever enqueued, and a tampered device has nothing
to send.

`ChannelRouterPort` exists from day one even though the MVP has one channel, so
that single-channel assumptions never harden into the call sites. Selection
inputs: purpose (`TRANSACTIONAL`/`SUPPORT`), health, rate-limit headroom, and
**sticky routing** — a reply must return through the channel that sent the
original message, so a conversation never appears to jump numbers. **The
physical-SIM transport makes this achievable as originally specified**: one
number both sends and receives.

**Routing key is the business/brand of the order**, not availability. Multiple
SIMs exist to serve separate businesses and brands, and secondarily for
redundancy and capacity within permitted limits.

### 10.2 What the router must never do

Rotate numbers to evade filtering, spoof sender IDs, fragment sends to defeat
volume detection, or use unregistered SIMs. Multi-channel exists for capacity,
redundancy and **separation between businesses and brands**. This is enforced
structurally, not merely by policy: the router selects on brand, purpose, health
and headroom, and **has no input representing carrier block state** — so "route
around a block" is not expressible. If a number is throttled or blocked, the
platform stops, alerts, and the operator contacts the carrier.

**The MVP sender identity is the real SIM mobile number.** No alphanumeric
sender ID is registered, requested, or simulated.

---

## 11. Verification architecture (WebCake)

```
  Customer's phone                 WebCake (custom HTML)        Platform backend
  ───────────────                  ─────────────────────        ────────────────
  SMS with link  ──open──▶  static page, no credentials
                            fetch(/api/review?token=…) ──────▶  validate token
                                                                 · hash lookup
                                                                 · expiry
                                                                 · revoked?
                                                                 · rate limit
                            ◀────── minimized order view ──────  (masked phone,
                                                                  abbreviated
                                                                  address, item
                                                                  summary, total)
  confirm / correct ──────▶  POST /api/review/submit ─────────▶  validate + store
                                                                 OrderReviewSubmissions
                                                                 OrderChangeRequests
                            ◀────── "what happens next" ───────  (intent recorded)
```

The page holds **no credentials of any kind** and talks only to the platform's
own endpoint. Tokens are opaque, high-entropy, hashed at rest, short-lived,
single-use for state changes, revocable, rate-limited, and never logged. Because
a token in a URL can leak through a referrer header or a shared screenshot, the
response is deliberately minimized — enough to verify, never enough to harm.

**The form writes an intent, never a change.** Nothing the customer submits
reaches Pancake without a separate, audited approval step.

---

## 12. AI VA architecture

```
  AI task (queued)
        │
        ▼
┌──────────────────────────────────────────────────────────────┐
│ TOOL BROKER — authorization lives HERE, outside the model     │
│                                                              │
│   · Is the tool in the allowed set for this task type?       │
│   · Is AI_ALLOW_ACTIONS open (action tools)?                 │
│   · Does a high-risk tool have an approval reference?         │
│   · Do the arguments stay inside the task's scoped order?     │
│   · Is the field in the safe-correction whitelist?            │
│                                                              │
│   Any "no" → refuse + AuditLogs + security event.             │
└───────────────────────┬──────────────────────────────────────┘
                        ▼
        read tools (minimized, masked, single-subject)
        action tools (gated, logged, approval-referenced)
```

The model **requests**; the platform **decides**. No instruction inside customer
text can widen scope, because scope is not evaluated by the model. Customer
content is passed as clearly delimited data. Tool arguments are validated against
the order the task is scoped to — an attempt to act on a different order fails
and raises a security event rather than being silently corrected.

The AI never sends free text, never edits automations, templates, risk weights
or audit records, never alters its own permissions, and can never reverse an
opt-out.

---

## 13. Safety architecture

### 13.1 Gate enforcement points

| Gate | Enforced in | Closed behaviour |
| --- | --- | --- |
| `DRY_RUN` | every action executor | Simulate, log, persist the intent |
| `SAFE_MODE` | `SafeHttpClient` | Production hostnames refused at the HTTP layer |
| `SMS_ALLOW_SEND` | send pipeline step 9 | Write to outbox |
| `PANCAKE_ALLOW_WRITES` | `PancakeClient` write methods | Queue as pending change, do not call |
| `JNT_ALLOW_BOOKING` | courier adapter | Refuse; not in scope in any planned phase |
| `AI_ALLOW_ACTIONS` | tool broker | Read tools only |

**Fail-closed parsing.** Exactly one function parses a gate: missing, empty,
malformed, or any value other than a literal `true` yields the safe value. A gate
check is never written as `flag !== 'false'`.

**Defence in depth.** `SAFE_MODE` blocks production hostnames at the HTTP layer
even if a per-integration gate were opened by mistake. Two independent
misconfigurations would be required to reach a production system.

### 13.2 Mandatory safety tests

With default configuration: no real SMS is sent, no Pancake write is attempted,
no production hostname is resolved, and the AI holds no action tools. These tests
run in CI and must fail loudly — they are the executable form of `CLAUDE.md` §3.

---

## 14. Cross-cutting concerns

| Concern | Approach |
| --- | --- |
| **Correlation** | One correlation ID per external stimulus, threaded through every event, write, message and log line |
| **Idempotency** | Every write path carries a key; duplicates return the prior result rather than re-executing |
| **Time** | `ClockPort`; Asia/Manila for display, ISO-8601 with offset in storage |
| **Money** | Decimal string with explicit currency. Never a float. Never a spreadsheet number cell |
| **Phone numbers** | E.164 normalized at the boundary; masked as `+63••••••1234` in every log |
| **Validation** | Explicit schema at every boundary; reject rather than coerce; bound every length |
| **Audit** | Append-only. Access is logged as well as change |
| **Configuration** | Loaded once, validated at startup, fail fast listing everything missing |

---

## 15. Failure modes

Designed-for failures, and what the platform does. The theme: **degrade to
"nothing happened, loudly", never to "something happened, quietly".**

| Failure | Detection | Response |
| --- | --- | --- |
| Sheets quota exhausted | 429 from API | Circuit breaker opens; writes queue; alert. Never drop a write |
| Sheets unavailable | Repeated errors | Pause automations that write; keep ingesting to queue |
| Pancake unreachable | Poll/webhook failure | Serve from cache; mark data stale; alert. Never fabricate state |
| Courier feed silent | No events past expected latency | **Operational alert** — silent tracking gaps kill recovery windows |
| SMS channel unhealthy | Health check, error rate | Remove from rotation; failover if configured; alert |
| All channels down | Router finds no candidate | Queue with staleness window; alert. Interventions route to phone calls |
| Webhook replay/flood | Dedup + rate limit | Drop duplicates silently; alert on volume anomaly |
| Unknown vendor status | Mapping miss | Map to `UNKNOWN`, raise `SystemEvent`, never guess |
| Out-of-order courier events | Timestamp/sequence check | Never regress a terminal state; record the anomaly |
| Template render failure | Missing/undeclared variable | Fail the send permanently, no retry, alert. Never send a partial message |
| AI unavailable | Provider error | Deterministic rules continue; OPT_OUT and DID_NOT_ORDER unaffected |
| AI misbehaviour | Broker validation | Refuse, log, security event, alert on patterns |

---

## 16. Deployment view

**Deliberately undecided** — hosting and data residency are open decision **D2**,
and residency interacts with the compliance review (`CLAUDE.md` §13).

What the architecture requires of any target:

- HTTPS termination with a valid certificate for webhook and form endpoints.
- Stable public endpoints for: Pancake webhook, courier webhook, SMS inbound,
  SMS DLR, and the WebCake form API.
- Outbound access to Google Sheets, and later to Pancake/J&T/SMS providers.
- A scheduler for pollers, the review-window sweeper, retention and health checks.
- Secret storage that supports rotation without a code change.
- Log retention with PII masking already applied at write time.

**The MVP includes on-premise hardware.** An owner-operated Android device on a
SMART prepaid SIM sits outside the cloud deployment and connects outbound over
HTTPS. It needs no inbound reachability — the device initiates every connection
— so no tunnel, static IP or port forwarding is required. What it does need is
mains power, stable connectivity, physical security and an operational runbook
([`ANDROID_GATEWAY_REQUIREMENTS.md`](ANDROID_GATEWAY_REQUIREMENTS.md) §4, §7).

`D2` (hosting and residency) remains open; `D3` is now resolved.

---

## 17. Architectural decisions and open questions

### 17.1 Decisions taken in this document

| # | Decision | Rationale |
| --- | --- | --- |
| A1 | Ports and adapters with a pure domain core | Every external system is UNKNOWN or temporary |
| A2 | Mock adapters are the default binding | Makes the safe path the accidental path |
| A3 | In-process event bus behind a port | Real queue later without changing publishers |
| A4 | Repository layer mandatory, no direct Sheets access | Phase 6 migration must not touch business logic |
| A5 | Send pipeline is the single choke point for all outbound | Suppression and consent cannot be bypassed by any caller |
| A6 | Tool broker authorizes outside the model | Prompt injection cannot widen scope |
| A7 | `ChannelRouterPort` exists from day one | Prevents single-channel assumptions hardening |
| A8 | Risk overlay separate from lifecycle state | An at-risk order must not lose its fulfilment position |
| A9 | Two-stage classification, rules before AI | High-stakes intents must not depend on model availability |
| A10 | Poller required even if webhooks exist | Webhook support is UNKNOWN and webhooks are never fully reliable |
| A11 | **MVP SMS transport is an owner-operated Android gateway on a physical SMART SIM** | Provides two-way messaging on one number, which a registered alphanumeric sender ID cannot; no vendor contract, no registration lead time |
| A12 | **Cloud→device is pull, never push** | The device is behind carrier NAT with no stable address; the device initiates every connection |
| A13 | **Duplicate prevention has a device-side ledger, not only cloud-side dedup** | The window between "handed to the network" and "acknowledged by cloud" is protected nowhere else, and a duplicate SMS cannot be recalled |
| A14 | **The device holds no order data** | It can be physically stolen; it needs a destination and a body, not the order book |

### 17.2 Open — blocking implementation

| # | Question | Blocks |
| --- | --- | --- |
| D1 | Technology stack | Everything |
| D2 | Hosting and data residency | §16, compliance |
| ~~D3~~ | ~~SMS provider and channel type~~ — **RESOLVED: owner-operated Android gateway on a SMART prepaid SIM** | Closed |
| D4 | J&T via Pancake or direct | Whether `CourierPort` has a real adapter at all |
| D5 | WebCake form backend hosting | §11 |
| D6 | AI provider | §12 |
| D7 | Cancellation as a lifecycle state | Lifecycle completeness |

### 17.3 UNKNOWN — external behaviour

`U1`–`U12` in `CLAUDE.md` §22.2 all stand. The ones with the largest
architectural blast radius:

- **U3 (Pancake webhooks)** — decides whether ingestion is push or poll.
- **U9 (WebCake CSP/script constraints)** — could invalidate the fetch-based
  form design entirely. **Test this early; it is cheap to test and expensive to
  discover late.**
- **U10 (Sheets quotas at real volume)** — decides whether the MVP store
  survives to Phase 5.
