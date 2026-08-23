# RTS Web Application — Audit and Plan

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-23 |
| **Scope** | The web application that *is* the product. The Android gateway is transport underneath it |
| **Status** | Audit complete; first slice implemented in `web/` |

---

## 1. Current architecture

```
   ┌──────────────────────────────────────────────────────┐
   │  RTS WEB APPLICATION            web/    SLICE 1 EXISTS│
   │  Dashboard · Orders · Customers · Messages · Safety   │
   │  Lifecycle engine · Risk model · Repositories         │
   │                       │                               │
   │                 SmsTransport (port)                   │
   └───────────────────────┬───────────────────────────────┘
                 ┌─────────┴──────────┐
                 ▼                    ▼
        FakeSmsTransport      Gateway API  ── NOT BUILT in web/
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
| `cloud/` | Four endpoints, 32 tests, **not deployed**. Per-instance storage makes Cloud Run unusable for enrolment |
| `web/` | **New.** Slice 1: domain, risk model, repositories, fake transport, five screens, 62 tests |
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
| WebCake correction form + tokens | §17 | Later slice |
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
| `SMSTemplate` | §4.10, §7.3 | Slice 3 |
| `Automation` / `AutomationRun` | §4.17-18 | Slice 4 |
| `RTSIntervention` | §4.21, §11.1 | Slice 5 |
| `OrderChangeRequest` / `OrderChangeAudit` | §4.8-9 | Slice 6 |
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
| Intervention queue | The operator's actual work list | Slice 5 |
| Conversation view | Reply beside order context (§9.5) | Slice 5 |
| Templates admin | Edit without a deploy (§7.1) | Slice 3 |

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

## 9. Development plan

Each slice ends with something runnable and tested.

| # | Slice | Ends with |
| --- | --- | --- |
| **1** | **Foundation** ✅ | Domain, risk model, repositories, fake transport, five screens, 62 tests |
| **2** | **Signal derivation** ✅ | Six signals derived from stored data; callers name an order, not a list of signals. 100 tests |
| **3** | **Templates + awareness message** ✅ | Editable `SMSTemplates` records with the §7.3 shape, deterministic rendering that fails closed, GSM-7/UCS-2 segment counting, `ORDER_CONFIRMATION` firing at `ORDER_CREATED`. 141 tests |
| 4 | Automation engine | Conditions as data, idempotent runs, full decision trace, dry-run |
| 5 | Inbound classification + interventions | Keyword layer, intent → action policy, intervention queue, conversation view |
| 6 | WebCake form + change requests | Token service, correction requests, audit |
| 7 | Gateway API in PHP | The four endpoints, validated against the Kotlin contract tests |
| 8 | Pancake / J&T | Only after their UNKNOWNs are closed |
| 9 | Hosting | Only when there is something worth hosting |

Slices 2-6 need no phone, no hosting and no vendor credentials.
