# Implementation Roadmap

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Phase 0 complete. Phase 1 not started. **No implementation authorized.** |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md) §20. Where they conflict, `CLAUDE.md` wins. |

---

## Contents

1. [Sequencing principles](#1-sequencing-principles)
2. [Phase overview](#2-phase-overview)
3. [Phase 0 — Foundation](#phase-0--foundation-complete)
4. [Phase 1 — Architecture and decisions](#phase-1--architecture-and-decisions)
5. [Phase 2 — Core domain](#phase-2--core-domain-mocks-only)
6. [Phase 3 — Communication](#phase-3--communication)
7. [Phase 4 — Verification loop](#phase-4--verification-loop)
8. [Phase 5 — Live integration](#phase-5--live-integration-gated)
9. [Phase 6 — Scale, console and reporting](#phase-6--scale-console-and-reporting)
10. [Phase 7 — AI virtual assistant](#phase-7--ai-virtual-assistant)
11. [Dependency graph](#11-dependency-graph)
12. [Gate-opening plan](#12-gate-opening-plan)
13. [Risk register](#13-risk-register)
14. [Recommended implementation sequence](#14-recommended-implementation-sequence)

---

## 1. Sequencing principles

| # | Principle | Consequence |
| --- | --- | --- |
| 1 | **Mocks before reality** | Phases 2–4 complete on mocks before Phase 5 opens any gate |
| 2 | **Prevention before reporting** | Risk model and interventions ship before dashboards |
| 3 | **Earliest lever first** | Awareness and verification precede delivery-phase features |
| 4 | **Deterministic before AI** | Rules-based classification works before any model is involved |
| 5 | **One gate at a time** | Each live integration is enabled separately, with a rollback plan |
| 6 | **Research before client code** | No client method for an endpoint nobody has verified exists |
| 7 | **Explainability is not deferrable** | Reasons ship with the first score, not later |

> **The most important sequencing rule in the project** (`CLAUDE.md` §20.2):
> Phases 2–4 must work completely on mocks before Phase 5 begins. That is what
> makes it possible to develop a system touching real customers and real money
> without touching real customers or real money.

---

## 2. Phase overview

| Phase | Goal | Gates open | Touches production |
| --- | --- | --- | --- |
| **0** | Repository, safety rails, specification | None | No |
| **1** | Stack chosen; architecture; API research; baseline | None | **Read-only research only** |
| **2** | Domain core, lifecycle, risk model, repository | None | No |
| **3** | Templates, automation, messaging, inbound (mock) | None | No |
| **4** | Verification form, tokens, corrections, audit | None | No |
| **5** | Live Pancake reads, J&T tracking, one SMS channel | Opened **one at a time** | **Yes — authorized only** |
| **6** | Staff console, migration, reporting | — | Yes |
| **7** | AI VA: read tools → classification → gated actions | `AI_ALLOW_ACTIONS` last | Yes |

**No duration estimates appear in this document.** Team size, availability and
stack are all undecided (`D1`), and an invented timeline would be a number
someone plans against.

---

## Phase 0 — Foundation ✅ COMPLETE

**Delivered:** `CLAUDE.md` (master specification), `README.md`, `.gitignore`,
`.env.example`, and the six documents in `docs/`.

**Exit criteria met:** safety rules recorded; secrets cannot be committed
accidentally; environment template holds names only; specification and
architecture documentation exist before any code.

---

## Phase 1 — Architecture and decisions

**Goal:** close the decisions that block everything, and establish the baseline
the project will be measured against.

### 1.1 Work packages

| # | Package | Output |
| --- | --- | --- |
| 1.1 | **Choose the stack** (`D1`) | ADR-001: runtime, framework, test tooling, why |
| 1.2 | **Hosting and data residency** (`D2`) | ADR-002; feeds the compliance review |
| 1.3 | **Obtain Pancake documentation** (`U1`–`U4`) | Integration notes: endpoints, auth, rate limits, pagination, webhooks, status vocabulary — each with source URL and date, or marked UNKNOWN |
| 1.4 | **Determine J&T access path** (`D4`, `U5`–`U7`) | ADR-003: via Pancake or direct. Prefer via Pancake — fewer credentials, fewer contracts, less to secure |
| ~~1.5~~ | ~~Choose SMS provider and channel type~~ — **`D3` RESOLVED: owner-operated Android gateway on a SMART prepaid SIM.** Remaining: register the SIM under RA 11934; send the written enquiry to SMART covering fair use (V4), delivery reports (V1) and inbound billing (V14) | ADR-004 recording the decision; carrier enquiry sent |
| **1.5a** | **Close the gateway NEEDS VERIFICATION register** ([`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md) §15) on the real device and SIM | Every item closed with a recorded result and a date |
| 1.6 | **Test WebCake constraints** (`U9`) | What HTML/JS/CSP actually survives. **Do this early — cheap to test, expensive to discover late** |
| 1.7 | **Establish the RTS baseline** (`U12`) | Current RTS rate, order volume, cost per return. **Without this nothing can be sized or proven** |
| 1.8 | **Begin the compliance review** (`U11`, `CR-12`) | §13.2 register populated with instrument, body, source, date, reviewer |
| 1.9 | **Resolve cancellation modelling** (`D7`) | Owner ruling; lifecycle updated before Phase 2 freezes the state set |
| 1.10 | **CI with secret scanning** | Lint, tests, gitleaks (or equivalent) before the first feature merges |

### 1.2 Exit criteria

- ADRs written for stack, hosting, courier path and SMS provider.
- Pancake and J&T capabilities documented **or explicitly marked UNKNOWN** —
  guessing is not an acceptable resolution.
- WebCake constraints tested against the real platform.
- Baseline RTS rate recorded.
- Compliance register started with real sources and dates.
- CI running with secret scanning.

### 1.3 Blocking note

**1.7 (baseline) and 1.6 (WebCake) are the two that most often get skipped and
most often hurt.** Without a baseline, the project can never demonstrate value.
Without the WebCake test, Phase 4 may discover its entire design is unusable.

---

## Phase 2 — Core domain (mocks only)

**Goal:** the complete order journey simulated end to end, with **zero external
calls**.

### 2.1 Work packages

| # | Package | Key content |
| --- | --- | --- |
| 2.1 | Project skeleton | Module boundaries from `SYSTEM_ARCHITECTURE.md` §4; dependency rule enforced by tooling |
| 2.2 | Configuration and gates | Load once, validate, fail fast; **single fail-closed gate parser** |
| 2.3 | Canonical domain model | Order, Customer, Item, Address, Money, Phone; E.164 normalization |
| 2.4 | Lifecycle engine | States, transition table, guards, idempotency, out-of-order handling |
| 2.5 | Risk model | Pure scoring, signal extraction, reason codes, levels, decay, versioning |
| 2.6 | Repository layer | Ports per dataset; `InMemoryRepository` first, then `SheetsRepository` |
| 2.7 | Sheets adapter | Codec, write queue, batching, idempotency ledger, breaker |
| 2.8 | Mock Pancake client | Synthetic orders, status changes, divergence scenarios |
| 2.9 | Mock courier client | Synthetic tracking including out-of-order and failed-attempt paths |
| 2.10 | Event bus | In-process, behind a port |
| 2.11 | Audit and system events | Append-only writers; immutable datasets expose no update |
| 2.12 | **Safety test suite** | Default config sends no SMS, writes no Pancake, reaches no production host |

### 2.2 Exit criteria

- A synthetic order traverses `ORDER_CREATED` → `DELIVERED` and the
  `DELIVERY_FAILED` → `RTS` path, entirely on mocks.
- Risk scores are produced with full reason breakdowns and persisted.
- **Zero external network calls** in the test suite — asserted, not assumed.
- Sheets quota behaviour measured with synthetic data (`U10`).
- Safety tests pass and fail loudly when deliberately broken.

---

## Phase 3 — Communication

**Goal:** automations fire correctly in dry-run with complete execution logs.

### 3.1 Work packages

| # | Package | Key content |
| --- | --- | --- |
| 3.1 | Template store and renderer | Data-driven, versioned, pure, fail-closed on missing variables |
| 3.2 | Initial templates | All 11 categories, `en-PH` + `fil-PH` |
| 3.3 | Send pipeline | Suppression → consent → caps → quiet hours → dedup → render → route → **gate** → log |
| 3.4 | Outbox | Where every message goes while `SMS_ALLOW_SEND` is false |
| 3.5 | Channel abstraction + router | `MockChannel`; router interface present from day one; **brand as the primary routing key** |
| 3.5a | **Cloud gateway API** | Leasing, ack, status, inbound, heartbeat ([`SMS_GATEWAY_API_CONTRACT.md`](SMS_GATEWAY_API_CONTRACT.md)) |
| 3.5b | **Android gateway app** | Persistent queue, dedup ledger, sender worker, inbound receiver, heartbeat ([`ANDROID_GATEWAY_REQUIREMENTS.md`](ANDROID_GATEWAY_REQUIREMENTS.md)) |
| 3.5c | **Device registry + health monitor** | Enrolment, self-test, operator activation, offline detection, auto-suspend on SIM change |
| 3.6 | Automation engine | Triggers, structured conditions, actions, delays, priorities, retries, rate limits, idempotency |
| 3.7 | Automation run logging | Conditions **with results**, actions, outcomes, timings |
| 3.8 | Dry-run simulation | Full decision trace against a real order, no side effects |
| 3.9 | Inbound pipeline (mock) | Receive → identify customer → identify order → store → thread |
| 3.10 | Deterministic intent rules | `OPT_OUT`, `DID_NOT_ORDER`, `CANCELLATION_REQUEST` first — **never AI-dependent** |
| 3.11 | Suppression service | Immediate, permanent, checked centrally at send time |
| 3.12 | Intervention creation | From risk thresholds and from intents |

### 3.2 Exit criteria

- Every lifecycle transition fires the right automation with a complete run log.
- Every message lands in the outbox, correctly rendered, never transmitted.
- Simulated inbound `OPT_OUT` suppresses instantly and cancels pending sends.
- Idempotency proven: replayed triggers produce no duplicate effects.
- Dry-run produces a full decision trace.

---

## Phase 4 — Verification loop

**Goal:** a customer can review and request a correction against mock data,
safely.

### 4.1 Work packages

| # | Package | Key content |
| --- | --- | --- |
| 4.1 | Token service | Opaque, high-entropy, hashed at rest, short-lived, single-use, revocable, rate-limited, never logged |
| 4.2 | Form API | Validate token → return **minimized** order view → accept submission |
| 4.3 | WebCake form | Mobile-first, no framework, no credentials, no third-party scripts, PH address components, accessible |
| 4.4 | Correction requests | Stored as intent; routed by type per `CLAUDE.md` §6.5 |
| 4.5 | Approval workflow | Human approval; before/after audit; `SKIPPED_GATE` recorded while writes are closed |
| 4.6 | Review reminder | One reminder, then a risk signal — not more messaging |
| 4.7 | Consent records | First-class, timestamped, scoped, evidenced |
| 4.8 | Security tests | Token brute force, replay, cross-order access, enumeration, rate limits |

### 4.2 Exit criteria

- End-to-end verification works on mock data: link → view → confirm/correct →
  stored intent → approval → audited (gate-skipped) write.
- Tokens survive the security test suite.
- The form works under the **real** WebCake constraints established in 1.6.
- No credential is reachable from the client under any inspection.

---

## Phase 5 — Live integration (gated)

> **Requires explicit written authorization from the repository owner.**
> Nothing in this phase may begin on the strength of this document alone.

**Precondition:** Phases 2–4 complete on mocks. **Non-negotiable.**

### 5.1 Sequence — one gate at a time

| Step | Action | Gate | Rollback |
| --- | --- | --- | --- |
| 5.1 | Pancake **reads** against sandbox/test account | None (read) | Revert to mock client |
| 5.2 | Pancake reads against production, read-only | None (read) | Revert to mock |
| 5.3 | J&T tracking reads | None (read) | Revert to mock |
| 5.4 | **One** Android gateway device on a registered SMART SIM; sends restricted to **staff test numbers only** | `SMS_ALLOW_SEND` | Close the gate |
| 5.4a | **7-day unattended soak** on staff numbers before any customer contact | — | Do not proceed |
| 5.5 | SMS to a **small customer cohort**, one template category | `SMS_ALLOW_SEND` | Close the gate |
| 5.6 | Widen categories progressively | `SMS_ALLOW_SEND` | Close the gate |
| 5.7 | Inbound SMS receipt | — | Disable webhook |
| 5.8 | Pancake **writes** for approved corrections only | `PANCAKE_ALLOW_WRITES` | Close the gate; audit shows intent |
| 5.9 | Additional channels | — | Remove from rotation |

`JNT_ALLOW_BOOKING` **stays closed in every planned phase.**

### 5.2 Per-step requirements

Before each gate opens: owner authorization in writing; sandbox tested first
where a sandbox exists; a rollback plan; monitoring and alerting in place; and a
defined observation period before the next step.

### 5.3 Exit criteria

- Real orders ingested and staying in sync with Pancake.
- Real tracking events driving lifecycle transitions.
- Real SMS sent within compliance, with delivery receipts recorded.
- Inbound SMS reaching staff.
- Approved corrections written to Pancake with complete audit trails.
- **Baseline RTS rate being tracked against the pre-platform figure.**

---

## Phase 6 — Scale, console and reporting

**Goal:** operators can work the queue effectively; storage can be replaced;
the metrics are trustworthy.

| # | Package | Key content |
| --- | --- | --- |
| 6.1 | Staff console | At-risk queue; order view with timeline, risk reasons, messages, conversation |
| 6.2 | Conversation workspace | Reply with order context; assignment; resolution |
| 6.3 | Intervention workflow | Assignment, due times, outcomes, expiry |
| 6.4 | Admin interfaces | Templates, automations, channels, risk weights (FR-5.3, FR-6.3) |
| 6.5 | RBAC | `VIEWER`/`AGENT`/`SUPERVISOR`/`ADMIN`; approval a distinct permission; access logged |
| 6.6 | Storage migration | `PostgresRepository` → shadow mode → backfill → cutover. **Zero business-logic change** |
| 6.7 | Retention job | Per-dataset periods, audited, driven by the completed compliance register |
| 6.8 | Data subject requests | Locate, export, delete by identifier |
| 6.9 | Reporting | Primary metric, leading indicators, **guardrails**, `RTS_PREVENTED` with stated attribution |
| 6.10 | Holdout cohorts | (`D9`) once volume permits |
| 6.11 | First calibration | Retune weights against real outcomes; bump model version |

**Exit criteria:** repository swapped with no domain changes; operators working
the queue daily; guardrail metrics visible alongside the primary metric;
attribution method stated wherever `RTS_PREVENTED` appears.

---

## Phase 7 — AI virtual assistant

**Goal:** the AI helps, inside a fixed and audited capability surface.

### 7.1 Strictly ordered sub-phases

| Step | Scope | Gate |
| --- | --- | --- |
| 7.1 | Tool broker: authorization, scope validation, logging | — |
| 7.2 | **Read tools only** — minimized, masked, single-subject | `AI_ALLOW_ACTIONS=false` |
| 7.3 | Classification assisting the deterministic rules, confidence recorded | `AI_ALLOW_ACTIONS=false` |
| 7.4 | Low-risk action tools (`request_human_review`, `create_task`) | `AI_ALLOW_ACTIONS=true`, scoped |
| 7.5 | Medium-risk (`create_rts_intervention`, `generate_report`) | Scoped |
| 7.6 | **High-risk** (`approve_safe_correction`, `send_approved_sms`) | Explicit per-action authorization |

**Deterministic rules never stop being authoritative** for `OPT_OUT`,
`DID_NOT_ORDER` and `CANCELLATION_REQUEST`. The AI assists classification; it
does not replace those rules, and the platform must work with the model
unavailable.

**Exit criteria:** every AI action logged and reconstructable; prompt-injection
tests passing; high-risk actions carrying human approval references; no path by
which a tool call can bypass suppression or consent.

---

## 11. Dependency graph

```
  Phase 0 ✅
     │
     ▼
  Phase 1 ─── D1 stack ──────────────┐
     │        D2 hosting             │  blocks everything below
     │        D3 SMS provider ───────┼──▶ Phase 5.4
     │        D4 courier path ───────┼──▶ Phase 5.3
     │        D7 cancellation ───────┼──▶ Phase 2.4 (state set)
     │        U9 WebCake ────────────┼──▶ Phase 4.3
     │        U12 baseline ──────────┼──▶ any impact claim
     │        U11 compliance ────────┼──▶ Phase 5 (any real SMS)
     ▼                               │
  Phase 2 (domain, mocks) ◀──────────┘
     │
     ├──▶ Phase 3 (communication) ──┐
     │                              │
     └──▶ Phase 4 (verification) ───┤
                                    ▼
                            Phase 5 (live, gated)
                                    │
                                    ├──▶ Phase 6 (console, migrate, report)
                                    │
                                    └──▶ Phase 7 (AI VA)
```

**Critical path:** `D1` → Phase 2 → Phase 3 → Phase 5.4. Everything else can
proceed in parallel once the stack exists.

---

## 12. Gate-opening plan

| Gate | Opens in | Precondition | Rollback |
| --- | --- | --- | --- |
| `DRY_RUN=false` | 5.4 | Owner authorization; outbox verified correct across a full cohort | Set true |
| `SAFE_MODE=false` | 5.1 | Only for verified sandbox hostnames | Set true |
| `SMS_ALLOW_SEND=true` | 5.4 | Compliance review complete; **RA 11934 SIM registration confirmed**; **gateway verification register closed**; **7-day soak passed**; staff numbers only first | Set false — nothing is enqueued to a device queue |
| `PANCAKE_ALLOW_WRITES=true` | 5.8 | Correction workflow proven; audit verified; idempotency proven | Set false |
| `JNT_ALLOW_BOOKING` | **Never** | Not in scope in any planned phase | — |
| `AI_ALLOW_ACTIONS=true` | 7.4 | Tool broker tested; injection tests passing; logging verified | Set false |

**Each gate opens alone, with an observation period before the next.** Opening
two at once makes attribution of any resulting problem impossible.

---

## 13. Risk register

| # | Risk | Impact | Mitigation |
| --- | --- | --- | --- |
| R1 | Pancake API is undocumented or insufficient | **Critical** — could invalidate the ingestion design | Phase 1.3 before any client code; sandbox observation as fallback; raise with owner rather than guess |
| R2 | J&T tracking unavailable through any legitimate route | **Critical** — delivery-phase prevention becomes impossible | `D4` early; **never** scrape as a production integration; raise with owner |
| R3 | WebCake blocks the form's scripts or requests | High — Phase 4 redesign | Test in 1.6, early and cheaply |
| R4 | Sheets quotas insufficient at real volume | High | Measure in Phase 2; repository layer makes migration a swap |
| R5 | Compliance review restricts messaging | High | Start in Phase 1; design so classification and consent already exist |
| R6 | SIM registration blocks the chosen channel type | High | RA 11934 registration is a prerequisite; a non-compliant SIM must not be used |
| **R13** | **Gateway throughput ceiling** — Android's outgoing-SMS guard and carrier fair use bind at an unverified level | **High** | Size it (`SMS_GATEWAY_ARCHITECTURE.md` §11); monitor; migrate on the trigger. **Never raise throughput by evading carrier controls** |
| **R14** | **Single device is a single point of failure** — an outage stops outbound *and* inbound | **High** | Heartbeat + offline alerting; spare provisioned device; multi-device designed now |
| R15 | Android 15+ restricted SMS permissions silently revoked by an OS update | Medium | Heartbeat reports permission status; runbook covers re-granting; automatic updates disabled |
| R16 | Prepaid balance exhausted — a silent, total outage | Medium | Balance monitoring where readable (V9); scheduled operator check otherwise |
| R17 | Device lost or stolen — sending as the business | Medium | Immediate credential revocation **and a carrier SIM block**; no order data held on the device |
| R7 | Baseline never established | **High — value becomes unprovable** | Phase 1.7; do not defer |
| R8 | Risk weights never calibrated | Medium | Phase 6.11; capture outcome data from Phase 3 onward |
| R9 | Interventions exceed staffing capacity | Medium | Thresholds are an operations decision (§6 of the strategy doc) |
| R10 | Over-messaging raises opt-outs | Medium | Guardrail metrics from Phase 3; frequency caps enforced centrally |
| R11 | An accidental production connection | **Critical** | Gates, `SAFE_MODE`, mock defaults, safety tests in CI |
| R12 | Scope creep into a marketing platform | Medium | Every feature must answer the RTS question in writing |

---

## 14. Recommended implementation sequence

The order to actually build in, with the reasoning that produced it.

### Step 1 — Close `D1`: choose the stack
Nothing else can start. This is the owner's decision, not the implementer's.

### Step 1a — Provision and verify the gateway
Register the SIM (RA 11934), provision the device, and **close the NEEDS
VERIFICATION register** on the real hardware. This is now on the critical path:
delivery reports, throughput limits and permission behaviour all change the
design, and none can be settled by reading documentation.

### Step 2 — Research in parallel with nothing else blocking
Pancake documentation (`U1`–`U4`), J&T access path (`D4`), the **WebCake
constraint test** (`U9`), and the **RTS baseline** (`U12`). These are
independent of the stack, cost little, and each can invalidate a large design
decision. Doing them late is how projects discover in month four that month one
was wrong.

### Step 3 — CI with secret scanning
Before the first feature merge. `.gitignore` is currently the only thing
standing between the repository and a leaked credential.

### Step 4 — Domain core with the safety suite first
Configuration and gates, then the canonical model, lifecycle, risk model,
repository. **Write the safety tests before the features they protect** — they
are the executable form of `CLAUDE.md` §3, and they are worth most when they
exist before the code that could violate them.

### Step 5 — Awareness before everything else in messaging
Templates, the send pipeline, and the `ORDER_CONFIRMATION` automation. This is
the highest-leverage lever in the system and the cheapest to build. It works
entirely against the outbox.

### Step 6 — Verification loop
Tokens, form API, WebCake form, correction requests, approval and audit.
Awareness tells the customer; verification lets them fix what is wrong. Together
these two cover the majority of preventable RTS, and both run on mocks.

### Step 7 — Inbound SMS with deterministic rules only
`OPT_OUT`, `DID_NOT_ORDER`, `CANCELLATION_REQUEST` first. These are the highest-
value signals in the system and must never depend on a model being available.

### Step 8 — Risk thresholds and interventions
The scoring already exists from step 4. This wires it to action: threshold
crossings, intervention creation, and the reason codes an operator reads.

### Step 9 — Delivery-phase automations
Courier events, coordination messages, failed-delivery recovery. Deliberately
later: these are the second line of defence, and they depend on courier data
whose availability is still `UNKNOWN`.

### Step 10 — Go live, one gate at a time
Pancake reads → J&T reads → SMS to staff numbers → SMS to a small cohort →
widen → inbound → Pancake writes. Each with authorization, an observation
period and a rollback plan.

### Step 11 — Console, migration, reporting
Operators need the queue before the platform can claim to prevent anything at
scale. Reporting comes after prevention, by design.

### Step 12 — AI VA, read tools first
Read → classify → low-risk actions → high-risk actions. Never before the
deterministic path works without it.

---

### The two-sentence version

**Decide the stack, research what is unknown, and establish the baseline —
then build the domain core with its safety tests, and get awareness and
verification working end to end on mocks, because that is where most preventable
RTS actually lives.** Everything after handover is a second line of defence, and
everything involving a live gate or an AI action comes only once the mock path
is complete and the owner has authorized it in writing.
