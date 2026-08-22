# System Requirements

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Design. No application code exists. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md). Where they conflict, `CLAUDE.md` wins. |

---

## How to read this document

Every requirement carries an ID, a priority, a phase, and — for functional
requirements — an **RTS justification**. Per `CLAUDE.md` §2, a feature that
cannot answer *"how does this help prevent an order from becoming RTS?"* is
secondary by definition and is marked as such.

**Priority**

| Level | Meaning |
| --- | --- |
| **MUST** | The platform is not viable without it |
| **SHOULD** | Strongly expected; omission needs a recorded reason |
| **MAY** | Desirable; schedule after all MUST/SHOULD work |

**Requirement ID prefixes**

`FR` functional · `NFR` non-functional · `SR` safety · `CR` compliance ·
`IR` integration · `DR` data · `TR` testing

---

## Contents

1. [Scope](#1-scope)
2. [Actors](#2-actors)
3. [FR-1 Order ingestion](#fr-1-order-ingestion)
4. [FR-2 Lifecycle management](#fr-2-lifecycle-management)
5. [FR-3 Customer awareness](#fr-3-customer-awareness)
6. [FR-4 Verification and correction](#fr-4-verification-and-correction)
7. [FR-5 SMS templates](#fr-5-sms-templates)
8. [FR-6 Automation engine](#fr-6-automation-engine)
9. [FR-7 Outbound messaging](#fr-7-outbound-messaging)
10. [FR-8 Inbound messaging and conversations](#fr-8-inbound-messaging-and-conversations)
11. [FR-9 RTS risk model](#fr-9-rts-risk-model)
12. [FR-10 RTS interventions](#fr-10-rts-interventions)
13. [FR-11 Communication channels](#fr-11-communication-channels)
14. [FR-12 AI virtual assistant](#fr-12-ai-virtual-assistant)
15. [FR-13 Staff console](#fr-13-staff-console)
16. [FR-14 Reporting](#fr-14-reporting)
17. [Integration requirements](#integration-requirements)
18. [Data requirements](#data-requirements)
19. [Safety requirements](#safety-requirements)
20. [Compliance requirements](#compliance-requirements)
21. [Non-functional requirements](#non-functional-requirements)
22. [Testing requirements](#testing-requirements)
23. [Out of scope](#out-of-scope)
24. [Traceability](#traceability)

---

## 1. Scope

### 1.1 In scope

A platform that ingests orders from Pancake POS, makes customers aware of their
orders, lets them verify and correct details before dispatch, coordinates
delivery through SMS in both directions, scores each order's RTS risk in an
explainable way, and drives specific interventions on the orders most likely to
be returned.

### 1.2 Explicitly not in scope

- An SMS blasting or marketing platform.
- A replacement for Pancake POS.
- A courier booking system (J&T remains read-only in every planned phase).
- Payment capture of any kind.
- A general-purpose CRM.

### 1.3 Scope boundary that matters most

**The platform reads Pancake and writes to it only through gated, audited,
approved corrections.** It never becomes a second source of truth for order data.

---

## 2. Actors

| Actor | Description | Access |
| --- | --- | --- |
| **Customer** | Places an order; receives SMS; uses the review form; replies | Token-scoped, single order |
| **Agent** | Works conversations and interventions | RBAC: read orders, reply, create interventions |
| **Supervisor** | Approves corrections and high-risk actions | RBAC: agent + approval permission |
| **Admin** | Manages templates, automations, channels, risk weights | RBAC: full configuration |
| **AI VA** | Classifies, drafts, proposes; acts only through gated tools | Tool-scoped, per-task, single subject |
| **Pancake** | Order source of truth | Inbound webhook/poll; outbound gated writes |
| **J&T** | Courier | Read-only |
| **SMS provider(s)** | Message transport | In/out |

---

## FR-1 Order ingestion

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-1.1 | Detect new and changed Pancake orders via webhook where supported (**U3**) | MUST | 5 | Every prevention action needs the order to exist in the platform first |
| FR-1.2 | Provide a polling fallback that functions with no webhook at all | MUST | 2 (mock) / 5 | Webhook support is UNKNOWN; missed orders are unprotected orders |
| FR-1.3 | Normalize vendor payloads into the canonical model at the boundary | MUST | 2 | Vendor names leaking inward would make scoring unmaintainable |
| FR-1.4 | Deduplicate ingestion on `(order_id, source_event_id)` | MUST | 2 | Re-firing awareness SMS on redelivery would spam customers |
| FR-1.5 | Map unknown vendor statuses to `UNKNOWN` and raise a `SystemEvent` | MUST | 2 | A wrong guess puts an order in the wrong stage and misfires automations |
| FR-1.6 | Treat Pancake as authoritative; log divergence rather than overwrite it | MUST | 2 | Acting on stale local state produces wrong customer messages |
| FR-1.7 | Ingest only fields with a defined platform use | SHOULD | 2 | Data minimization (§13.3) |
| FR-1.8 | Reconcile periodically to catch missed events | SHOULD | 5 | A silently missed order is a silently unprotected order |

---

## FR-2 Lifecycle management

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-2.1 | Maintain `lifecycle_state` per `CLAUDE.md` §5.1 | MUST | 2 | The stage determines which intervention is still possible |
| FR-2.2 | Maintain `rts_risk_level` as a **separate** field from lifecycle state | MUST | 2 | An at-risk order must not lose its fulfilment position |
| FR-2.3 | Record every transition with previous state, new state, source, actor, timestamp, correlation ID | MUST | 2 | Explainability and post-hoc analysis |
| FR-2.4 | Make transitions idempotent | MUST | 2 | Redelivered courier events must not re-fire automations |
| FR-2.5 | Tolerate out-of-order events; never regress a terminal state | MUST | 2 | Couriers deliver `DELIVERED` before `OUT_FOR_DELIVERY` in practice |
| FR-2.6 | Record anomalous transitions rather than correcting them | MUST | 2 | A silently "fixed" anomaly hides a mapping bug |
| FR-2.7 | Derive `RTS_PREVENTED` only from (risk ≥ MEDIUM) + (≥1 intervention) + `DELIVERED` | MUST | 3 | The primary outcome metric must not be settable by hand |
| FR-2.8 | Support order cancellation as a modelled outcome | SHOULD | **blocked by D7** | Early cancellation prevents a certain return |

---

## FR-3 Customer awareness

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-3.1 | Send a transactional SMS on `ORDER_CREATED` | MUST | 3 | Highest-leverage moment: the customer learns the order exists |
| FR-3.2 | The message must carry seller identity, **customer name**, order number, **order summary**, **total payable on delivery**, **delivery address**, review link, and help contact | MUST | 3 | Unrecognized order, surprise price and wrong address are the three commonest refusal causes |
| FR-3.2a | **The message must let the customer recognise the order without opening any link** | MUST | 3 | A click is friction; recognition at hour zero is the whole point |
| FR-3.2b | **The message must state that no action is needed if everything is correct** | MUST | 3 | Sets the expectation that silence is normal and expected |
| FR-3.2c | **The message must invite the customer to reply** | MUST | 3 | Replying is the lowest-friction correction path available |
| FR-3.2e | **The brand name must appear at the start of the message body** | MUST | 3 | The MVP transport sends from an ordinary mobile number with no branded sender ID; the body is the only identification |
| FR-3.2f | **Do not advertise cancellation in routine customer SMS** | MUST | 3 | Owner rule. The platform still recognises customer-initiated cancellation (FR-8.8) |
| FR-3.2g | Routine SMS must prioritise **order awareness, address accuracy, delivery readiness and successful receipt** | MUST | 3 | Owner rule |
| FR-3.2h | **Never make an SMS link a critical dependency** — every correction path must work by plain-text reply alone | MUST | 3/4 | Feature phones, no data, link distrust |
| FR-3.2d | **The customer must never be required to click a link merely to acknowledge an order** | MUST | 3 | Chasing acknowledgement from satisfied customers drives opt-outs — a guardrail metric |
| FR-3.3 | Issue a secure review link with the awareness message, **presented as a correction tool, not a confirmation gate** | MUST | 4 | Awareness without a correction path only informs; it does not prevent |
| FR-3.4 | Send at most one `ORDER_REVIEW_REMINDER`, **and only for orders in `ORDER_REVIEW_REQUIRED`** where the platform actively requested action | MUST | 3 | Repeat messaging to customers who were told to do nothing drives opt-outs |
| FR-3.5 | **Never treat non-response to the awareness SMS as a risk signal** | MUST | 3 | **The platform cannot tell customers not to act and then penalise inaction.** Non-response signals apply only where a question was genuinely asked |
| FR-3.5a | Enter `ORDER_REVIEW_REQUIRED` only on a defined trigger (incomplete address, invalid phone, high value, already-high risk) | MUST | 3 | Keeps the friction where it is justified |
| FR-3.6 | Send delivery-coordination messages at `IN_TRANSIT` and `OUT_FOR_DELIVERY` | MUST | 3 | `OUT_FOR_DELIVERY` is the highest-value coordination message |
| FR-3.7 | Send a recovery message on `DELIVERY_FAILED` | MUST | 3 | The recovery window is short and closes permanently |

---

## FR-4 Verification and correction

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-4.1 | Provide a mobile-first customer form compatible with WebCake custom HTML | MUST | 4 | Nearly all customers open it on a phone |
| FR-4.2 | The form must display order details, delivery address, contact number and items | MUST | 4 | The customer cannot correct what they cannot see |
| FR-4.3 | The form must allow explicit confirmation | MUST | 4 | Confirmation clears the strongest pre-dispatch risk signals |
| FR-4.4 | The form must allow correction requests for address, contact number and items | MUST | 4 | Bad address and bad phone are the top preventable RTS causes |
| FR-4.5 | Store correction requests as intent in `OrderChangeRequests`; never write to Pancake from the form | MUST | 4 | Direct writes from a token-authenticated page are an unacceptable blast radius |
| FR-4.6 | Require a separate, audited approval before any correction reaches Pancake | MUST | 4/5 | Every change must be attributable |
| FR-4.7 | Route corrections by type per `CLAUDE.md` §6.5 (zone/phone/items/cancellation → human) | MUST | 4 | Changing zone, price or contact has real cost and fraud exposure |
| FR-4.8 | Write before/after values, actor, approver and reason to `OrderChangeAudit` | MUST | 4 | Immutable audit is a compliance and dispute requirement |
| FR-4.9 | Show the customer what happens next after submission | SHOULD | 4 | An unacknowledged submission produces a duplicate or a refusal |
| FR-4.10 | The form must expose no credentials and load no third-party scripts, trackers or fonts | MUST | 4 | Credential exposure and PII leakage |

---

## FR-5 SMS templates

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-5.1 | Store templates as data, never hard-coded | MUST | 3 | Message wording is the intervention; tuning it must not need a deploy |
| FR-5.2 | Support the 11 categories in `CLAUDE.md` §7.2 | MUST | 3 | Each maps to a lifecycle moment with prevention value |
| FR-5.3 | Allow admins to add, edit, disable and remove templates through an interface | MUST | 3/6 | Operators tune wording far faster than engineers |
| FR-5.4 | Version templates; record template id + version on every message | MUST | 3 | A past message must remain explainable |
| FR-5.5 | Classify every template `TRANSACTIONAL` or `PROMOTIONAL` | MUST | 3 | Drives consent rules |
| FR-5.6 | Render purely and deterministically | MUST | 3 | Reproducibility and testability |
| FR-5.7 | Fail the render and the send on a missing required variable | MUST | 3 | Never emit `{{customer_name}}` or a blank where money should be |
| FR-5.8 | Escape and sanitize all interpolated values | MUST | 3 | Order data is external input |
| FR-5.9 | Never interpolate a raw token or credential except as the assembled review URL | MUST | 3 | Token leakage |
| FR-5.10 | Enforce a maximum length; log segment count and estimated cost; truncate item lists deterministically | SHOULD | 3 | Cost guardrail; never truncate mid-URL |
| FR-5.11 | Support `en-PH` and `fil-PH` | SHOULD | 3 | Comprehension drives response rate |

---

## FR-6 Automation engine

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-6.1 | Support the 13 triggers in `CLAUDE.md` §8.2 | MUST | 3 | Connects lifecycle reality to intervention |
| FR-6.2 | Support the 6 actions in `CLAUDE.md` §8.3 | MUST | 3 | — |
| FR-6.3 | Support enable/disable per automation | MUST | 3 | Disabling a misfiring rule must not need a deploy |
| FR-6.4 | Evaluate structured conditions; never execute code from configuration | MUST | 3 | Config-driven code execution is a critical vulnerability |
| FR-6.5 | Evaluate unknown fields/operators as **false** and log | MUST | 3 | Silently-true conditions send unintended messages |
| FR-6.6 | Support delays, priorities, retries with backoff and jitter, and rate limits | MUST | 3 | Timing is much of what makes an intervention work |
| FR-6.7 | Enforce idempotency keys; record duplicates as `SKIPPED_DUPLICATE` | MUST | 3 | At-least-once triggers are certain |
| FR-6.8 | Fail non-retryable errors immediately and permanently | MUST | 3 | Never burn retries on an opt-out or an invalid number |
| FR-6.9 | Log every run with conditions, results, actions, outcomes, timings, correlation ID | MUST | 3 | "Why did this customer get this message?" must be answerable |
| FR-6.10 | Isolate failures: one failing automation must not block others | MUST | 3 | Fault containment |
| FR-6.11 | Open a circuit breaker on repeated dependency failures and alert | SHOULD | 3 | Retrying into a wall wastes quota and delays recovery |
| FR-6.12 | Support dry-run evaluation against a real order producing the full decision trace | MUST | 3 | The only safe way to change automation config on a live system |

---

## FR-7 Outbound messaging

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-7.1 | Route every outbound message through one send pipeline with no bypass | MUST | 3 | Suppression and consent must be unavoidable, including for AI |
| FR-7.2 | Check suppression at send time for every message including retries | MUST | 3 | Compliance and guardrail |
| FR-7.3 | Enforce per-order and per-customer frequency caps centrally | MUST | 3 | Message volume is a guardrail metric |
| FR-7.4 | Deduplicate on `(order_id, template_category, lifecycle_state)` | MUST | 3 | Duplicate messages read as spam and drive opt-outs |
| FR-7.5 | Support configurable quiet hours; exemptions only by explicit configuration | SHOULD | 3 | Night messages damage trust and response rate |
| FR-7.6 | Write to a local outbox when `SMS_ALLOW_SEND` is false | MUST | 2 | Development must never message a real customer |
| FR-7.6a | **Enqueue nothing to a device queue while `SMS_ALLOW_SEND` is false** | MUST | 3 | The gate is upstream of the transport, so a tampered device has nothing to send |
| FR-7.6b | **Permit no transport-level bypass of the send pipeline, including for AI-originated messages** | MUST | 3 | `CLAUDE.md` §18.4.6 |
| FR-7.6c | Treat `DELIVERY_UNKNOWN` as a normal terminal state that produces **no** `INVALID_PHONE` signal | MUST | 5 | Carrier delivery-report support is unverified; silence must not mark customers unreachable |
| FR-7.6d | Honour a per-message expiry; **never send a stale operational message** | MUST | 3 | A late "out for delivery today" is worse than none |
| FR-7.7 | Persist every message to `SMSLogs` with template, version, channel, segments, cost | MUST | 3 | Cost per delivered order is a guardrail metric |
| FR-7.8 | Ingest delivery receipts into `SMSDeliveryEvents` | SHOULD | 5 | An undelivered SMS is a strong `INVALID_PHONE` signal |
| FR-7.9 | Feed undeliverable results into the risk model | SHOULD | 5 | An unreachable customer is an unreachable rider |

---

## FR-8 Inbound messaging and conversations

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-8.1 | Receive inbound SMS via webhook or channel poller | MUST | 3 (mock) / 5 | The richest RTS signal available |
| FR-8.2 | Normalize numbers to E.164 before matching | MUST | 3 | `09xx` vs `+639xx` mismatches lose the message |
| FR-8.3 | Store every inbound message raw and immutable, including unmatched ones | MUST | 3 | An unmatched message is still evidence |
| FR-8.4 | Quarantine unmatched senders for staff review; never discard | MUST | 3 | Discarding loses a live customer |
| FR-8.5 | Identify the order best-effort; record ambiguity explicitly | MUST | 3 | A wrong order attachment sends a wrong intervention |
| FR-8.6 | Thread messages into conversations per customer and, where known, per order | MUST | 3 | Operators need continuity |
| FR-8.6a | **Normalize message text deterministically before matching, preserving the raw original immutably** | MUST | 3 | Same input must always classify the same way; the original must survive rule changes |
| FR-8.7 | **Run a deterministic keyword/pattern layer BEFORE any AI classification** | MUST | 3 | Classification must not depend on a model being available |
| FR-8.7a | Handle `OPT_OUT` and `DID_NOT_ORDER` as Layer 0 safety overrides that no context or model can bypass | MUST | 3 | One is a compliance breach, the other a guaranteed return |
| FR-8.7b | **Prefer the longest and most specific match within a layer** | MUST | 3 | `WALA AKONG ORDER` must not be read as `CUSTOMER_UNAVAILABLE` |
| FR-8.7c | Apply the conflict-resolution order in the intent catalogue, biased toward the cheaper error | MUST | 3 | An unnecessary review costs minutes; a missed correction costs a parcel |
| FR-8.8 | Support the **14 intents plus `UNKNOWN` and `NEEDS_HUMAN_REVIEW`** in [`INBOUND_SMS_INTENT_CATALOG.md`](INBOUND_SMS_INTENT_CATALOG.md) §2, storing a **list** with confidence | MUST | 3 | Real messages carry more than one intent |
| **FR-8.8a** | **Resolve context-dependent replies against the `expected_reply_context` declared by the last outbound message** | MUST | 3 | **`"YES"` must not automatically mean confirmation — its meaning depends on what was asked** |
| FR-8.8b | Treat a context older than a configurable window as stale and unresolvable | MUST | 3 | A `YES` five days later confirms nothing |
| FR-8.8c | Record `intent`, `confidence`, `classification_method` (`KEYWORD`/`PATTERN`/`AI`/`HUMAN`), `matched_keywords`, `conversation_context`, `order_state_at_classification`, `classification_timestamp` on every message | MUST | 3 | A past classification must remain explainable |
| FR-8.8d | Extract entities (proposed phone, address text, date/time) as **proposals only**, never applied values | MUST | 3 | Extraction is not authorization |
| FR-8.9 | Route low-confidence classifications to a human; distinguish `UNKNOWN` from `NEEDS_HUMAN_REVIEW` | MUST | 3 | Never silently pick the top label; the two route and tune differently |
| **FR-8.9a** | **Separate classification from action: a classified intent must not by itself authorize a consequential action** | MUST | 3 | Classification describes; the action policy decides |
| FR-8.9b | Evaluate the action policy against intent, order state, shipment state, confidence and gates | MUST | 3 | A cancellation is only actionable pre-handover |
| FR-8.9c | Route `DID_NOT_ORDER`, `CANCELLATION_REQUEST` and every correction intent to a human **regardless of confidence** | MUST | 3 | High confidence justifies urgency, never autonomy |
| FR-8.9d | **Never state that an order was cancelled, an address updated, or a delivery rescheduled until it actually has been** | MUST | 3 | A customer who believes their order is cancelled will refuse the parcel — creating the RTS the platform exists to prevent |
| FR-8.9e | Record refused actions and the reason, not only executed ones | MUST | 3 | "We classified X and did not act, because Y" is what an operator needs |
| FR-8.10 | Suppress immediately on `OPT_OUT`, cancel pending sends, log, never reverse by automation | MUST | 3 | Legal and ethical obligation |
| FR-8.10a | **Do not treat `OPT_OUT` as an RTS risk signal** | MUST | 3 | Withdrawing messaging consent says nothing about willingness to accept a parcel |
| FR-8.11 | Show conversations beside order timeline, risk score and reasons | MUST | 6 | Context is what makes an operator's reply effective |
| FR-8.12 | Keep intent rules data-driven, versioned and editable without a deploy, covering English, Filipino and Taglish | MUST | 3 | Language coverage will change constantly |
| FR-8.12a | Store operator overrides of a classification as the tuning dataset | SHOULD | 6 | The only honest measure of classification accuracy |
| FR-8.12b | Test dictionary changes against a corpus of stored, **PII-redacted** real messages before activation | MUST | 6 | Prevents a regression reaching live traffic |
| FR-8.13 | Allow controlled AI replies | MAY | 7 | Only after everything above works |
| FR-8.14 | **Accept confirmation by SMS reply as a route to `ORDER_REVIEWED`** | MUST | 3 | Under the no-click model this is the primary confirmation path |
| FR-8.15 | Cap AI confidence below any deterministic match | MUST | 7 | A model must never override a rule |

---

## FR-9 RTS risk model

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-9.1 | Compute risk as a transparent additive model over weighted signals | MUST | 2 | **An opaque AI-only score is explicitly forbidden** |
| FR-9.2 | Attach a human-readable reason code to every contributing signal | MUST | 2 | A score with no reason cannot be acted on |
| FR-9.3 | Keep weights and thresholds in configuration, not code | MUST | 2 | Calibration must not need a deploy |
| FR-9.4 | Implement scoring as a pure function with no I/O, clock or randomness | MUST | 2 | Table-testable and reproducible |
| FR-9.5 | Recalculate on every relevant event, not only on a schedule | MUST | 2 | Late detection means a closed intervention window |
| FR-9.6 | Append every score to `RTSRiskScores` with reasons and model version; never overwrite | MUST | 2 | Historical scores must stay explainable after retuning |
| FR-9.7 | Support the signals in [`RTS_PREVENTION_STRATEGY.md`](RTS_PREVENTION_STRATEGY.md) §5 | MUST | 2 | — |
| **FR-9.7a** | **Do not score non-response to a message that told the customer no action was needed** | MUST | 2 | Incoherent and unfair; it would bury real risk under satisfied customers |
| FR-9.7b | Derive reachability from **SMS delivery receipts**, not from link engagement | MUST | 5 | Objective, and requires nothing of the customer |
| FR-9.7c | Accept an affirmative SMS reply as a risk-reducing signal (`CUSTOMER_CONFIRMED_DETAILS`) | MUST | 3 | Replaces the form click as positive confirmation |
| FR-9.8 | Apply time decay to ageing signals | SHOULD | 2 | A stale failure should not dominate a rescheduled order |
| FR-9.9 | Remove resolved signals rather than offsetting them | MUST | 2 | An applied correction must clear `ADDRESS_CORRECTION_PENDING` |
| FR-9.10 | Fire `RTS_RISK` once per level per order on upward crossing | MUST | 3 | Prevents intervention spam on recalculation |
| FR-9.11 | Allow AI to contribute a signal but never to produce the score | MUST | 7 | Explainability |
| FR-9.12 | Phrase reasons so accidental disclosure is not harmful or accusatory | MUST | 2 | Reasons will eventually be seen by customers |
| FR-9.13 | Exclude features proxying for protected or socio-economic characteristics; barangay/postcode-only scoring is prohibited | MUST | 2 | Fairness constraint |

---

## FR-10 RTS interventions

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-10.1 | Create interventions with the record shape in `CLAUDE.md` §11.1 | MUST | 3 | The intervention **is** the product |
| FR-10.2 | Support the 8 intervention types in §11.2 | MUST | 3/6 | — |
| FR-10.3 | Record the triggering reason codes and the risk level at creation | MUST | 3 | Enables weight calibration |
| FR-10.4 | Track status, assignee, due time, actions taken and outcome | MUST | 6 | An intervention nobody works is not an intervention |
| FR-10.5 | Require human approval for `HOLD_DISPATCH` and `CANCEL_ORDER` | MUST | 5 | These mutate Pancake |
| FR-10.6 | Link outcomes to the order's terminal state | MUST | 3 | Closes the calibration feedback loop |
| FR-10.7 | Expire stale interventions rather than leaving them open forever | SHOULD | 6 | A stale queue is an ignored queue |

---

## FR-11 Communication channels

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-11.1 | Model channels with the record shape in `CLAUDE.md` §12.2 | MUST | 3 | — |
| FR-11.2 | Define a channel abstraction with multiple implementations, `MOCK` default | MUST | 2 | Transport is replaceable by design |
| **FR-11.2a** | **Implement the MVP transport as an owner-operated Android SMS gateway on a physical SMART prepaid SIM** | MUST | 3/5 | `D3` resolved. Provides two-way messaging on one number ([`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md)) |
| FR-11.2b | **Use no commercial SMS provider in the MVP** | MUST | 3/5 | Owner decision |
| FR-11.2c | **Use the real SIM mobile number as sender identity; register, request or simulate no alphanumeric sender ID** | MUST | 5 | Preserves the ability to receive replies |
| FR-11.2d | Treat TextBee and sms-gate.app as **technical references only**; add neither as a runtime dependency without written approval | MUST | all | Owner constraint |
| FR-11.3 | Provide a router interface from day one, even with one channel | MUST | 3 | Prevents single-channel assumptions hardening |
| FR-11.4 | Enforce per-channel rate limits | MUST | 3 | Exceeding limits degrades deliverability |
| FR-11.5 | Run health checks; remove unhealthy channels from rotation and alert | SHOULD | 5 | An unnoticed dead channel silently stops all prevention |
| FR-11.6 | Implement sticky routing so replies return through the sending channel | MUST | 5 | A conversation that jumps numbers loses the customer |
| FR-11.7 | Track usage statistics per channel per period | SHOULD | 5 | Capacity planning |
| FR-11.6a | **Route by business/brand as the primary key**; multiple SIMs serve separate businesses, not capacity evasion | MUST | 5 | Owner constraint |
| FR-11.8 | **Implement no mechanism to evade spam controls, carrier restrictions, sender-ID rules or SIM registration** | MUST | all | Prohibited by `CLAUDE.md` §3.1.9 and §12.4 |
| FR-11.8a | **Provide the router no input representing carrier block state** | MUST | 3 | Makes "route around a block" structurally inexpressible |
| FR-11.8b | On carrier throttling or blocking, **stop, alert, and escalate to the carrier** — never shift traffic to another SIM | MUST | 5 | Owner constraint |
| **FR-11.9** | Meet the device requirements in [`ANDROID_GATEWAY_REQUIREMENTS.md`](ANDROID_GATEWAY_REQUIREMENTS.md) (AG-1 … AG-15) | MUST | 3/5 | The 15 required gateway capabilities |
| FR-11.10 | **Prevent duplicate sends with a persistent device-side dedup ledger** in addition to cloud-side dedup | MUST | 3 | A duplicate SMS cannot be recalled |
| FR-11.11 | Detect gateway offline via heartbeat and **stop leasing work** when unhealthy | MUST | 3 | An unnoticed dead gateway silently stops all prevention |
| FR-11.12 | Auto-suspend a device on SIM change; **require operator re-activation** | MUST | 5 | The sender identity customers see has changed |
| FR-11.13 | **Mark every requirement depending on Android or carrier behaviour as NEEDS VERIFICATION** until tested on the real device and SIM | MUST | 1/5 | `CLAUDE.md` §20.5 |

---

## FR-12 AI virtual assistant

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-12.1 | Expose the 10 read tools in `CLAUDE.md` §18.2 | MUST | 7 | — |
| FR-12.2 | Expose the 7 action tools in §18.3 with the stated authorization levels | MUST | 7 | — |
| FR-12.3 | Enforce tool authorization outside the model | MUST | 7 | No instruction in customer text may widen scope |
| FR-12.4 | Default `AI_ALLOW_ACTIONS` to false; read tools may still run | MUST | 7 | — |
| FR-12.5 | Return minimized, PII-masked, single-subject results from read tools | MUST | 7 | No "list all customers" |
| FR-12.6 | Restrict `approve_safe_correction` to a whitelist of field types with magnitude and confidence limits | MUST | 7 | The AI never decides what counts as safe |
| FR-12.7 | Restrict `send_approved_sms` to approved templates with validated variables; never free text | MUST | 7 | — |
| FR-12.8 | Validate tool arguments against the task's scoped order; raise a security event on mismatch | MUST | 7 | Prompt-injection containment |
| FR-12.9 | Log every AI action to `AITasks` and `AuditLogs` with model, input ref, arguments, result, confidence, approval ref | MUST | 7 | An AI change must be as reconstructable as a human one |
| FR-12.10 | Prevent the AI from altering permissions, automations, templates, risk weights, audit records, or reversing an opt-out | MUST | 7 | — |
| FR-12.11 | Pass customer content as delimited data, never as instructions | MUST | 7 | Prompt injection |

---

## FR-13 Staff console

| ID | Requirement | Priority | Phase | RTS justification |
| --- | --- | --- | --- | --- |
| FR-13.1 | Show an at-risk order queue sorted by risk and time remaining | MUST | 6 | Operator attention is the scarcest resource |
| FR-13.2 | Show order timeline, risk score with reasons, messages and conversation together | MUST | 6 | Context drives correct action |
| FR-13.3 | Support the correction approval workflow | MUST | 6 | — |
| FR-13.4 | Support intervention assignment and resolution | MUST | 6 | — |
| FR-13.5 | Provide template and automation administration | MUST | 6 | FR-5.3, FR-6.3 |
| FR-13.6 | Enforce RBAC (`VIEWER`, `AGENT`, `SUPERVISOR`, `ADMIN`), approval as a distinct permission | MUST | 6 | Least privilege |
| FR-13.7 | Log staff access to customer data, not only changes | MUST | 6 | Compliance |

---

## FR-14 Reporting

**Secondary by definition** — reporting explains RTS, it does not prevent it.
Scheduled after prevention work per `CLAUDE.md` §2.

| ID | Requirement | Priority | Phase |
| --- | --- | --- | --- |
| FR-14.1 | Report the primary metric: RTS rate per cohort and period | MUST | 6 |
| FR-14.2 | Report the leading indicators in `CLAUDE.md` §2.1 | SHOULD | 6 |
| FR-14.3 | Report guardrail metrics (opt-out rate, complaints, cost/order, messages/order) | MUST | 6 |
| FR-14.4 | Report `RTS_PREVENTED` **with its attribution method stated** | MUST | 6 |
| FR-14.5 | Support holdout/control cohorts once volume permits | SHOULD | 6 (**D9**) |
| FR-14.6 | Report intervention effectiveness by type and reason code | SHOULD | 6 |

---

## Integration requirements

| ID | Requirement | Priority | Phase |
| --- | --- | --- | --- |
| IR-1.1 | Place Pancake behind `OrderSourcePort` with `MockPancakeClient` as default | MUST | 2 |
| IR-1.2 | **Write no client method for an unverified endpoint** | MUST | all |
| IR-1.3 | Record doc URL and date checked for every confirmed capability | MUST | 1 |
| IR-1.4 | Gate all Pancake writes; require actor + approval reference; audit before and after | MUST | 5 |
| IR-1.5 | Carry an idempotency key on every write | MUST | 5 |
| IR-1.6 | Verify webhook signatures and protect against replay | MUST | 5 |
| IR-2.1 | Place J&T behind `CourierPort` with `MockCourierClient` as default | MUST | 2 |
| IR-2.2 | Keep J&T **read-only** in every planned phase | MUST | all |
| IR-2.3 | **Never scrape consumer tracking pages as a production integration** | MUST | all |
| IR-2.4 | Store raw courier events; map separately via a configurable table | MUST | 2 |
| IR-2.5 | Deduplicate and tolerate out-of-order events | MUST | 2 |
| IR-2.6 | Alert on tracking-pipeline silence | MUST | 5 |
| IR-3.1 | Place SMS behind `MessageChannelPort`, `MockChannel` default | MUST | 2 |
| IR-3.2 | Support inbound receipt architecturally from the start | MUST | 3 |
| IR-4.1 | Access Sheets only through the repository layer | MUST | 2 |
| IR-4.2 | Batch and queue writes; respect quota; retry with a breaker | MUST | 3 |
| IR-4.3 | Scope the service account narrowly — Sheets only, not Drive-wide | MUST | 5 |

---

## Data requirements

| ID | Requirement | Priority | Phase |
| --- | --- | --- | --- |
| DR-1 | Implement the 24 datasets in `CLAUDE.md` §16.2 | MUST | 2 |
| DR-2 | Generate stable platform IDs; never use row numbers as identity | MUST | 2 |
| DR-3 | Keep event-like datasets append-only | MUST | 2 |
| DR-4 | Make `AuditLogs` and `OrderChangeAudit` immutable — expose no update or delete | MUST | 2 |
| DR-5 | Carry an idempotency key on every mutating write | MUST | 2 |
| DR-6 | Store timestamps as ISO-8601 text with explicit offset; app timezone Asia/Manila | MUST | 2 |
| DR-7 | Store phone numbers E.164-normalized as text | MUST | 2 |
| DR-8 | Store money as a decimal string with explicit currency; never a float | MUST | 2 |
| DR-9 | Mark PII-bearing datasets and drive retention and access from that marking | MUST | 2 |
| DR-10 | Declare a retention period per dataset and enforce it with an audited job | MUST | 6 |
| DR-11 | Support locating, exporting and deleting a customer's data by identifier | MUST | 6 |

---

## Safety requirements

Non-negotiable. These encode `CLAUDE.md` §3.

| ID | Requirement | Priority |
| --- | --- | --- |
| SR-1 | Every outbound side effect sits behind a gate flag defaulting to the safe value | MUST |
| SR-2 | Gate parsing fails closed on missing, empty or malformed values | MUST |
| SR-3 | `SAFE_MODE` blocks production hostnames at the HTTP layer independently of other gates | MUST |
| SR-4 | Development connects to no production service | MUST |
| SR-5 | Development sends no real SMS | MUST |
| SR-6 | Development modifies no real Pancake order | MUST |
| SR-7 | Development modifies no production J&T data | MUST |
| SR-8 | No production credentials in any environment file, test or script | MUST |
| SR-9 | No secret committed to the repository | MUST |
| SR-10 | No real customer data committed — fixtures, docs and screenshots included | MUST |
| SR-11 | No mechanism intended to evade telecom spam controls or SIM registration | MUST |
| SR-12 | Mask phone numbers in all log output; never log tokens or credentials | MUST |
| SR-13 | Automated tests assert SR-4 through SR-7 hold under default configuration | MUST |

---

## Compliance requirements

> **Status: UNVERIFIED.** Per `CLAUDE.md` §13, nothing here is a compliance
> claim. Each item must be traced to an authoritative source with a date checked
> before it is treated as satisfied.

| ID | Requirement | Priority | Phase |
| --- | --- | --- | --- |
| CR-1 | Record consent as a first-class record — purpose, timestamp, source, scope, evidence; never inferred from a purchase | MUST | 4 |
| CR-2 | Classify every template `TRANSACTIONAL` or `PROMOTIONAL`; promotional requires marketing consent | MUST | 3 |
| CR-3 | Check suppression centrally at send time, including retries and AI sends | MUST | 3 |
| CR-4 | Minimize ingested and retained data | MUST | 2 |
| CR-5 | Declare and enforce retention per dataset | MUST | 6 |
| CR-6 | Mask PII in logs by default | MUST | 2 |
| CR-7 | Enforce RBAC and least privilege; log staff data access | MUST | 6 |
| CR-8 | Keep audit logs append-only, covering access and change | MUST | 2 |
| CR-9 | Support data subject requests by identifier | MUST | 6 |
| CR-10 | Make automated decisions explainable | MUST | 2 |
| CR-11 | Record where data is stored and processed | MUST | 1 (**D2**) |
| CR-12 | Complete the §13.2 source register with instrument, body, source, date and reviewer | MUST | 1 |
| CR-13 | Obtain qualified Philippine legal advice before go-live | MUST | before 5 |
| CR-14 | Ensure every sending number meets SIM registration obligations | MUST | before 5 |

---

## Non-functional requirements

| ID | Requirement | Target | Notes |
| --- | --- | --- | --- |
| NFR-1 | Awareness SMS latency from order creation | < 5 min | The value of awareness decays fast |
| NFR-2 | Risk recalculation after a relevant event | < 1 min | Interventions need time to act |
| NFR-3 | Inbound SMS visible to staff | < 2 min | `DID_NOT_ORDER` is time-critical |
| NFR-4 | Courier event to lifecycle update | < 15 min | Bounded by provider latency (**U7**) |
| NFR-5 | Review form load on mobile data | < 3 s | Abandonment kills verification rate |
| NFR-6 | Throughput at MVP | **UNKNOWN — U12** | Cannot size without baseline volume |
| NFR-7 | No data loss on dependency failure | Absolute | Queue, never drop |
| NFR-8 | Recovery from a Sheets outage | Automatic on restore | Breaker + queue drain |
| NFR-9 | Storage engine replaceable | No business-logic change | Repository layer |
| NFR-10 | Every customer-visible decision explainable | Absolute | Reasons persisted with scores |
| NFR-11 | Configuration validated at startup | Fail fast, list all missing | — |
| NFR-12 | Secret rotation without a code change | Absolute | — |
| NFR-13 | Correlation IDs thread an interaction end to end | Absolute | — |
| NFR-14 | Form accessible: labels, contrast, tap targets, keyboard | WCAG AA intent | Not formally certified |

---

## Testing requirements

| ID | Requirement | Priority |
| --- | --- | --- |
| TR-1 | Table-driven unit tests for risk scoring | MUST |
| TR-2 | Unit tests for template rendering including failure cases | MUST |
| TR-3 | Unit tests for condition evaluation including unknown field/operator → false | MUST |
| TR-4 | Unit tests for status mapping including unmapped → `UNKNOWN` | MUST |
| TR-5 | Unit tests for phone normalization and token generation/validation | MUST |
| TR-6 | Integration tests for lifecycle transitions including out-of-order and duplicate events | MUST |
| TR-7 | Integration tests for automation idempotency, retries and rate limits | MUST |
| TR-8 | Repository tests against a Sheets test fixture | MUST |
| TR-9 | Contract fixtures for Pancake and J&T — **synthetic, never captured from production** | MUST |
| TR-10 | End-to-end mock journey including the RTS-prevented path | MUST |
| TR-11 | **Safety tests** asserting no SMS, no Pancake write and no production hostname under default config | MUST |
| TR-12 | Prompt-injection tests for the AI tool broker | MUST (Phase 7) |

---

## Out of scope

| Item | Reason |
| --- | --- |
| Marketing/promotional campaigns | Not RTS prevention; separate consent regime |
| Courier booking or label generation | Pancake already does this; `JNT_ALLOW_BOOKING` stays closed |
| Payment processing | Explicitly excluded from the form |
| Customer accounts or passwords | Token-scoped access only |
| Multi-courier support | J&T only until instructed otherwise |
| Multi-tenant / multi-merchant | Single seller assumed |
| Native mobile apps | SMS + web form is the channel |
| Voice calls / IVR | Not requested; would need its own consent analysis |

---

## Traceability

| Requirement group | `CLAUDE.md` § | RTS lever |
| --- | --- | --- |
| FR-1 Ingestion | §14, §5 | Prerequisite |
| FR-2 Lifecycle | §5 | Prerequisite |
| FR-3 Awareness | §6, §7 | **Awareness** |
| FR-4 Verification | §6, §17 | **Verification** |
| FR-5 Templates | §7 | Awareness / Coordination |
| FR-6 Automation | §8 | All four |
| FR-7 Outbound | §7.5, §12 | Awareness / Coordination |
| FR-8 Inbound | §9 | **Intervention** |
| FR-9 Risk | §10 | **Intervention** |
| FR-10 Interventions | §11 | **Intervention** |
| FR-11 Channels | §12 | Enabler |
| FR-12 AI VA | §18 | Force multiplier |
| FR-13 Console | §19.2 | **Intervention** |
| FR-14 Reporting | §2 | Secondary |
| SR-* | §3 | Protects everything |
| CR-* | §13 | Licence to operate |
