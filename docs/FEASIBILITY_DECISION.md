# Feasibility Decision

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Decision date** | 2026-08-22 |
| **Status** | Recommendation for the owner. **Not an authorization to implement.** |
| **Basis** | [`FEASIBILITY_AND_INTEGRATION_RESEARCH.md`](FEASIBILITY_AND_INTEGRATION_RESEARCH.md), [`PHILIPPINES_SMS_COMPLIANCE.md`](PHILIPPINES_SMS_COMPLIANCE.md), [`RTS_BASELINE_DATA_REQUIREMENTS.md`](RTS_BASELINE_DATA_REQUIREMENTS.md) |

---

## Standing caveat

The research behind this decision was conducted **without opening a single
primary source** — this session's egress policy blocked direct page fetches to
every host attempted. Findings come from web search summaries: current and real,
but lower fidelity than official documentation.

**No subsystem below is rated on verified documentation.** Every GO WITH
CONDITIONS is conditional first on someone opening the cited URLs and
confirming what this document assumes.

---

## 1. Overall verdict

### **GO WITH CONDITIONS**

The platform is feasible. Nothing found makes it impossible, and the highest-
value part of the design — awareness and pre-dispatch verification — depends
least on the unknowns.

Three findings change the plan rather than block it:

1. **Pancake write capability is unverified** and is the largest single risk. If
   corrections cannot be applied through the API, the verification loop still
   *detects* problems but the fix becomes manual staff work in Pancake.
2. **Two-way SMS on one identity appears impossible in the Philippines.** A
   registered alphanumeric sender ID cannot receive replies. Branded outbound and
   inbound replies need separate identities — which contradicts the sticky-routing
   requirement in `CLAUDE.md` §12.3 as written.
3. **No official J&T Philippines API was found**; direct access is contract-gated.
   Tracking will come via Pancake, a signed J&T agreement, or a third-party
   aggregator — the last being a data-processing decision, not merely a technical
   one.

**The recommended posture is unchanged from the roadmap:** build the pre-dispatch
levers first. They carry most of the preventable value and depend least on what
is still unknown.

---

## 2. Subsystem decisions

| Subsystem | Decision | Confidence |
| --- | --- | --- |
| Pancake — **read** | **GO WITH CONDITIONS** | Medium |
| Pancake — **write** | **GO WITH CONDITIONS** — may become NO-GO | **Low** |
| J&T | **GO WITH CONDITIONS** | Low-medium |
| WebCake | **GO WITH CONDITIONS** | Medium |
| Google Sheets | **GO** | High |
| SMS — outbound | **GO WITH CONDITIONS** | Medium-high |
| SMS — inbound | **GO WITH CONDITIONS** | **Low-medium** |
| Multi-SIM | **GO WITH CONDITIONS** — narrowed scope | Medium |
| AI VA | **GO** — deferred to Phase 7 | High |
| Backend | **GO** | High |

---

### 2.1 Pancake — reads · **GO WITH CONDITIONS**

An Open API exists, is publicly documented across three hosts, uses an `api_key`
from the POS dashboard, and covers orders, customers, items and shipping. Webhook
configuration is a documented, user-facing feature.

**Conditions**

1. Open `docs.pancake.biz/pos/api/` and `api-docs.pancake.vn/en/`; enumerate order
   and customer endpoints with methods and fields.
2. Obtain the order status vocabulary for the lifecycle mapping table.
3. Obtain the webhook event catalogue and signature scheme; **build the poller
   regardless** — webhooks are never fully reliable.
4. Establish rate limits and pagination before designing ingestion.

**Why not NO-GO if webhooks disappoint:** polling always works. Latency rises;
the design survives.

---

### 2.2 Pancake — writes · **GO WITH CONDITIONS** *(the one that may fail)*

No update endpoint, writable-field list, or sandbox was verified. Questions C–G
of the research brief — update customer/order, address, phone, recipient name,
status — are all **UNKNOWN**.

**Conditions**

1. **Establish the writable-field list. This is the highest-priority research
   task in the project.**
2. Confirm whether shipping address and contact phone are updatable after order
   creation.
3. Ask Pancake directly, in writing, whether a sandbox exists.
4. If none exists, use the **owner's own test shop with test orders**. Never
   production. `PANCAKE_ALLOW_WRITES` stays closed until that environment exists.

**If writes prove impossible — the degraded design, decided now rather than in
Phase 5:**

- Corrections are still captured, audited, and surfaced to staff as tasks.
- Staff apply them by hand in Pancake; the platform records that it happened.
- `OrderChangeAudit` gains an `APPLIED_MANUALLY` result.
- The RTS benefit largely survives — the correction still reaches the courier.
  What is lost is automation, which costs staff time, not prevention.

**That outcome is a degradation, not a failure.** It should be planned for, and
it changes the staffing estimate — which is the owner's to make.

---

### 2.3 J&T · **GO WITH CONDITIONS**

No self-serve official PH API found. A contract-gated integration programme
exists (agreement → test → mapping → production). Third-party aggregators
document J&T PH support with webhooks, and at least one exposes a
`RETURNED_TO_SENDER` completion state — precisely the signal needed.

**Conditions**

1. **Resolve `D4` first**: establish what J&T data Pancake already exposes. If
   sufficient, no new vendor, no new contract, no new credential.
2. Start the J&T PH conversation early — contract lead times are outside the
   project's control.
3. Treat an aggregator as the **fallback**, and only after a privacy assessment:
   customer and shipment data would leave the platform, making the aggregator a
   data processor (compliance P12).
4. Establish **delivery-attempt granularity and event latency** on whichever
   path is chosen.
5. **Scraping consumer tracking pages remains prohibited** and is not a fallback.

**The honest risk:** if attempt-level data is unavailable or badly delayed
through every path, the delivery-phase recovery features weaken substantially.
Pre-dispatch prevention is unaffected — which is why it is built first.

---

### 2.4 WebCake · **GO WITH CONDITIONS**

A custom HTML/JavaScript facility appears to exist (Settings → HTML/JavaScript,
insertion before `</body>`), alongside documented custom pixel support and a
"Connect API" section. Whether the platform's CSP permits `fetch()` to our
backend is **unverified** — and that is the question that decides the design.

**Conditions**

1. **Run the 14-test compatibility specification** (research §3.3). It needs no
   code, no credentials and no customer data, and it is the cheapest
   high-consequence experiment available.
2. Record the CSP headers verbatim.
3. Verify **T12 (referrer policy)** specifically — the review token travels in
   the URL and can leak through a `Referer` header.
4. Have the fallback ready: a native form POST to our backend, which renders its
   own confirmation page. Slightly worse UX; entirely acceptable.
5. If T1 or T3 fail, host the form on our own domain and use WebCake only to
   link to it — `D5` then becomes urgent.

**Why this is not a NO-GO risk:** three independent designs (fetch, form POST,
self-hosted) deliver the same customer outcome. Only the effort varies.

---

### 2.5 Google Sheets · **GO**

The only unconditional GO among the integrations, because the limits are known
and the exit is designed.

Quantified: 300 reads/min and 300 writes/min per project, **60/min per user per
project** (the binding constraint, since the platform authenticates as one
service account), 10M cells per spreadsheet, HTTP 429 with per-minute refill.

**Conditions for staying on it** — migrate when any is true: 429s in normal
operation; p95 hot-path reads over ~2 s; a dataset approaching its row budget;
concurrent-write conflicts appearing at a non-trivial rate; per-row access
control becoming a compliance requirement; or sustained volume above roughly
**200–300 orders/day**.

**Two notes.** Apps Script is **not** recommended as the runtime — the 6-minute
execution cap and hard UrlFetch ceilings suit neither webhooks nor retries; use
Sheets purely as a store behind a real backend. And the right investment is the
**repository abstraction**, not a clever Sheets optimization layer. Do not
over-engineer the MVP.

**Sizing remains provisional until `U12` closes.**

---

> ### ⚠️ §2.6 and §2.7 are SUPERSEDED
>
> The owner has since decided the MVP transport: an **owner-operated Android SMS
> gateway on a SMART prepaid SIM**, with **no commercial provider**. The
> provider shortlist and sender-ID conditions below no longer apply. The
> decision, its trade-offs and its verification register are in
> [`SMS_GATEWAY_ARCHITECTURE.md`](SMS_GATEWAY_ARCHITECTURE.md).
>
> **What changes:** blocking unknowns **B2** (inbound SMS) and **B4**
> (sender-ID registration) are **closed** — a physical SIM sends and receives on
> one number, and no alphanumeric sender ID is registered. **B5** (SIM
> registration under RA 11934) becomes more central, not less. Two new risks
> take their place: a throughput ceiling and a single point of failure.
>
> The text below is retained as the record of the research that preceded the
> decision.

### 2.6 SMS — outbound · **GO WITH CONDITIONS** *(superseded)*

Multiple credible PH providers exist with documented APIs and delivery reports
at roughly ₱0.30–0.50/SMS.

**Conditions**

1. **Start sender-ID registration weeks ahead of Phase 5.4** — 2–4 weeks per
   telco, and unregistered alphanumeric IDs are reportedly blocked.
2. Respect the format rules: ≤11 alphanumeric characters, ≤5 numeric, and
   `TEST`/`MESSAGE`/`SMS` permutations disallowed.
3. Complete the compliance review before the first real send.
4. Default quiet hours to 21:00–07:00 Asia/Manila pending legal answer.
5. Put the eight questions in research §6.4 to every provider in writing.

**Do not choose on price.** The spread across candidates is a few centavos; the
capability that matters is inbound (§2.7), and no unit-price saving compensates
for losing it.

---

### 2.7 SMS — inbound · **GO WITH CONDITIONS** *(superseded — now resolved)*

Inbound is where the platform's strongest early signals arrive —
`DID_NOT_ORDER` at hour two converts a certain return into a cancellation before
any freight is spent. It is also the least-confirmed capability.

Findings: alphanumeric sender IDs are **one-way only**; PH long numbers support
inbound (MO) but reportedly not outbound; short codes support two-way but appear
restricted to local businesses; two-way virtual numbers (`22585-xxx` format,
reverse-billed, ~48 h setup) were documented by at least one provider.

**Conditions**

1. **Confirm with a named provider, in writing, that inbound SMS on a PH number
   with webhook delivery is available**, and at what cost and lead time.
2. **Amend `CLAUDE.md` §12.3.** Sticky routing as written — replies returning
   through the sending channel — may be unachievable here. Proposed replacement:
   *"replies route to a stable, advertised inbound identity."*
3. **State the reply number in message bodies** that invite a reply, rather than
   relying on the handset's reply function.
4. If no provider offers inbound, a **single registered SIM** on an Android
   gateway or GSM modem is a legitimate low-volume solution (§2.8).

**Why not NO-GO:** at least three routes exist. But if all fail, §9 of the
specification cannot be delivered as designed, and the risk model loses its
strongest inputs. **Resolve this early — it is second only to Pancake writes.**

---

### 2.8 Multi-SIM · **GO WITH CONDITIONS — scope narrowed**

Architectural support stays as specified: channel abstraction, router interface
from day one, health and rate-limit tracking.

**The narrowing.** Research found hardware vendors openly marketing **IMEI
rotation, SIM switching and IP rotation to "prevent carrier detection"**. These
are exactly the mechanisms `CLAUDE.md` §3.1.9 and §12.4 prohibit.

**Conditions**

1. **Outbound runs through an API provider under a registered sender ID.**
   Hardware cannot provide a branded sender.
2. **Hardware, if used at all, is limited to one or two SIMs for inbound.**
   Carrier fair-use is roughly 500–2,000 SMS/day/SIM — unsuitable as a primary
   outbound path at any real volume.
3. **Every SIM registered under RA 11934** to the business, with Certificate of
   Registration and Board Resolution.
4. **Anti-detection features must be disabled**, and the ban written into the
   runbook — not left to whoever configures the device.
5. **Do not build a SIM farm.** Beyond a handful of SIMs, capacity growth
   through hardware is indistinguishable from evasion in both intent and carrier
   perception. If outbound capacity is short, the answer is a provider
   conversation, not more SIMs.

---

### 2.9 AI VA · **GO** *(deferred to Phase 7, unchanged)*

Nothing in this research affects the AI design. The tool-broker architecture —
authorization enforced outside the model — remains sound, and `AI_ALLOW_ACTIONS`
stays closed until Phase 7.4.

**One research-driven reinforcement:** deterministic rules must remain
authoritative for `OPT_OUT`, `DID_NOT_ORDER` and `CANCELLATION_REQUEST`. Given
how much of the inbound path is still unconfirmed, the platform must work
correctly with no model available at all.

**Condition:** no AI work begins until the mock path is complete and the owner
authorizes it in writing.

---

### 2.10 Backend · **GO**

**Recommended: Node.js + TypeScript** (strict), Fastify, Zod validation at every
boundary, BullMQ + Redis for jobs, `googleapis` for Sheets, Vitest/Jest.

Reasoning: type safety at exactly the fail-closed boundaries the safety rules
demand; one language shared with the vanilla-JS WebCake form, so validation logic
has one implementation; mature, boring infrastructure for a webhook-and-retry
system; and strong hiring availability in the Philippines.

**The honest counter-argument:** Python's data ecosystem is better for risk-weight
calibration. That work is periodic offline analysis and can be done in Python
against exported data regardless of the service language — it does not justify
splitting the operational stack.

**`D1` remains the owner's decision.** This is a recommendation.

---

## 3. Unknowns that must be resolved before production

### 3.1 Blocking — production cannot proceed

| # | Unknown | Owner | Blocks |
| --- | --- | --- | --- |
| **B1** | **Pancake writable fields** (C–G) | Engineering + Pancake support | Correction write path; gate 5.8 |
| ~~B2~~ | ~~Inbound SMS availability on a PH number~~ — **CLOSED: physical SIM receives natively** | — | Closed |
| **B3** | **Compliance review** — especially whether NTC MC 03-03-2005 covers transactional messages | **Philippine legal counsel** | Any real SMS |
| ~~B4~~ | ~~Sender-ID registration per telco~~ — **CLOSED: no alphanumeric sender ID is used** | — | Closed |
| **B11** | **Gateway NEEDS VERIFICATION register** closed on the real device and SIM | Engineering | Gate 5.4 |
| **B12** | **SMART fair-use thresholds** — written answer | Owner | Capacity planning |
| **B5** | **SIM registration** for every sending/receiving number | Owner | Any channel |
| **B6** | **Baseline RTS rate and volume (`U12`)** | Owner / business analysis | Sizing, targets, any impact claim |
| **B7** | **J&T data path (`D4`)** and attempt granularity | Engineering | Delivery-phase features |
| **B8** | **WebCake CSP** — the 14-test result | Engineering | Phase 4 form design |
| **B9** | **Pancake test environment** | Owner + Pancake | Gate 5.8 |
| **B10** | **Hosting and data residency (`D2`)** | Owner | Cross-border transfer assessment |

### 3.2 Important — resolve before the phase that needs them

| # | Unknown | Needed by |
| --- | --- | --- |
| I1 | Pancake webhook events and signature scheme | Phase 5.1 |
| I2 | Pancake rate limits and pagination | Phase 5.1 |
| I3 | Pancake order status vocabulary | Phase 2 mapping table |
| I4 | J&T / aggregator status codes and RTS reason codes | Phase 5.3 |
| I5 | Provider DLR status vocabulary | Phase 5.4 |
| I6 | Sheets quota behaviour at real volume | Phase 2 measurement |
| I7 | Data-processing agreements with provider and any aggregator | Before live data |
| I8 | Retention periods per dataset | Phase 6 retention job |
| I9 | Whether transactional messages continue after opt-out (O7) | Phase 3 send pipeline |
| I10 | Cancellation as a lifecycle state (`D7`) | Phase 2 state set |

### 3.3 Specification amendments this research requires

| # | Document | Change | Reason |
| --- | --- | --- | --- |
| A1 | `CLAUDE.md` §12.3 | Redefine sticky routing as "a stable, advertised inbound identity" | Branded outbound cannot receive replies in PH |
| A2 | `CLAUDE.md` §13.2 | Replace the unnumbered NTC row with **MC No. 03-03-2005** | Specific instrument identified |
| A3 | `CLAUDE.md` §22 | Add: two-way SMS constraint; J&T contract gating; aggregator-as-processor | New material unknowns |
| A4 | `DATA_MODEL.md` §4.9 | Add `APPLIED_MANUALLY` to `OrderChangeAudit.result` | Degraded-write fallback |
| A5 | `IMPLEMENTATION_ROADMAP.md` §12 | Add sender-ID and SIM registration as lead-time items before gate 5.4 | 2–4 weeks per telco |

**These are recommendations, not applied edits.** Amending the approved baseline
is the owner's call, so no specification file was changed in this pass.

---

## 4. Recommended next actions

Ordered. The first four are the ones that change the plan if they resolve badly.

| # | Action | Owner | Why first |
| --- | --- | --- | --- |
| 1 | **Open the Pancake API docs; enumerate endpoints and writable fields** | Engineering | B1 — the largest single risk |
| 2 | **Confirm inbound SMS with a named provider in writing** | Owner | B2 — the strongest RTS signal depends on it |
| 3 | **Run the WebCake 14-test spec** | Engineering | B8 — cheapest high-consequence experiment |
| 4 | **Collect the RTS baseline** (`RTS_BASELINE_DATA_REQUIREMENTS.md`) | Owner / analysis | B6 — nothing is measurable without it |
| 5 | Engage Philippine legal counsel with the 12 questions in the compliance doc | Owner | B3 — long lead time |
| 6 | Establish what J&T data Pancake exposes; open the J&T conversation | Engineering + Owner | B7 — contract lead time |
| 7 | Begin sender-ID registration; confirm SIM registration status | Owner | B4, B5 — 2–4 weeks per telco |
| 8 | Decide `D1` (stack), `D2` (hosting), `D7` (cancellation) | Owner | Unblocks Phase 2 |
| 9 | Add CI with secret scanning | Engineering | Before the first feature merge |

**Items 1–4 can run in parallel and need no stack decision.** Item 4 needs no
engineering at all.

---

## 5. What would change this verdict

Stated in advance, so the decision is falsifiable rather than reassuring:

| Finding | Effect |
| --- | --- |
| Pancake supports no writes at all | Pancake-write → **NO-GO**. Verification degrades to a manual workflow. Project continues |
| No inbound SMS obtainable by any route | Inbound → **NO-GO**. Spec §9 undeliverable; the risk model loses its strongest inputs. Overall verdict drops to **conditional on that loss being acceptable** |
| Legal review says every message needs prior opt-in | Messaging model changes fundamentally; an opt-in mechanism must precede everything |
| No J&T data via any legitimate path | Delivery-phase features → **NO-GO**. Pre-dispatch prevention still viable |
| **Baseline RTS below ~3%** | **The whole project may not be worth building.** That is a legitimate feasibility outcome and should be reported plainly, not argued around |
| Most orders prepaid rather than COD | `CLAUDE.md` assumption 22.3.1 is wrong; the specification needs revisiting before any build |

---

## 6. Statement of position

The design is sound and the platform is buildable. The unknowns that remain are
real, and two of them — Pancake writes and inbound SMS — can materially reduce
what the platform delivers.

Neither is a reason to stop. Both are reasons to **resolve them before the stack
is chosen and before code is written**, which is exactly what this phase was for.

The strongest structural argument for proceeding is that the highest-value part
of the design — telling customers their order exists and letting them fix it
before dispatch — depends least on everything still unconfirmed.

**Recommendation: proceed to resolve items 1–4, then revisit this document.**
No implementation until the owner authorizes it.
