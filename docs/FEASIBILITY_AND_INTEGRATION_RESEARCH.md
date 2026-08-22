# Feasibility and Integration Research

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Research performed** | 2026-08-22 |
| **Status** | Research findings. No implementation. No live system contacted. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md). Companion docs: [`PHILIPPINES_SMS_COMPLIANCE.md`](PHILIPPINES_SMS_COMPLIANCE.md), [`RTS_BASELINE_DATA_REQUIREMENTS.md`](RTS_BASELINE_DATA_REQUIREMENTS.md), [`FEASIBILITY_DECISION.md`](FEASIBILITY_DECISION.md) |

---

## ⚠️ Read this before trusting anything below

### Research method and its limits

This session's network egress policy **blocked direct page fetches to every
host attempted** — including `api-docs.pancake.vn`, `developer.pancake.biz`,
`docs.pos.pages.fm`, `developers.google.com`, `www.privacy.gov.ph`, and a
control fetch of `example.com`. The block is an organization egress policy, and
per the proxy documentation it must be reported rather than routed around. It
was not circumvented.

**Consequence: no primary source was read directly.** Every finding below comes
from web *search-result summaries* — which do surface current, real information
and real URLs, but at lower fidelity than reading the official page.

### What this means for the classification scheme

`CLAUDE.md` §14.3 requires that a capability be recorded as confirmed only
against official documentation with the doc URL and date recorded. Because no
official page was opened, **nothing in this document is classified CONFIRMED.**

| Class | Definition used here |
| --- | --- |
| **CONFIRMED** | Read directly from official primary documentation, URL and date recorded. **Zero items qualify in this pass.** |
| **PARTIALLY CONFIRMED** | Consistent evidence from an official-domain search summary and/or several independent secondary sources. Strong enough to plan against; **not** strong enough to write client code against. |
| **UNKNOWN** | No usable evidence found. |
| **NOT AVAILABLE** | Positive evidence that the capability does not exist. |

**Every PARTIALLY CONFIRMED row below needs a human to open the cited URL and
re-classify it before any code depends on it.** The URLs are recorded precisely
so that verification is a short task, not a repeat of this research.

---

## Contents

1. [Pancake](#1-pancake)
2. [J&T](#2-jt)
3. [WebCake](#3-webcake)
4. [Google Sheets](#4-google-sheets)
5. [SMS environment](#5-sms-environment)
6. [SMS provider options](#6-sms-provider-options)
7. [Multi-SIM](#7-multi-sim)
8. [Backend stack](#8-backend-stack)
9. [Database evolution](#9-database-evolution)
10. [Consolidated unknowns](#10-consolidated-unknowns)
11. [Sources](#11-sources)

---

## 1. Pancake

### 1.1 What was found

Pancake POS is part of the Pancake ecosystem (Pancake / Pages.fm, Pancake POS,
Pancake CRM, WebCake), operating in Vietnam and the Philippines. **An Open API
exists and is publicly documented**, across at least three documentation hosts:

| Host | Apparent role |
| --- | --- |
| `api-docs.pancake.vn/en/` | API reference |
| `developer.pancake.biz` | Developer portal |
| `docs.pancake.biz/pos/api/` | "Pancake POS Open API" guide |

**Base URL** reported consistently as `https://pos.pages.fm/api/v1`, with an
**`api_key`** credential generated from the POS dashboard (Settings → API →
Generate API key), shown once on creation.

The API is described as covering orders, products, customers, inventory,
warehouses, suppliers, purchases, transfers, stocktaking, returns, exchanges,
combos, promotions, vouchers, contacts, deals, activities, marketplace channels
(Shopee/Lazada/TikTok), livestream commerce, employees, **and webhooks**.

A separate Pancake CRM configuration path — CRM → Cấu hình → Cấu hình ứng dụng →
**Webhook và API Key** — indicates webhook configuration is a first-class,
user-configurable feature, and a Pancake POS webhook URL is described as
delivering order information "synchronized from Pancake POS automatically in
real time".

One search summary reported that the Pancake API reference includes shipping
address data with fields **`address`, `full_name`, `phone_number`** — the three
fields this platform most needs to correct. This is a promising but unverified
detail.

### 1.2 Capability classification

| # | Capability | Class | Evidence / gap |
| --- | --- | --- | --- |
| — | Authentication (`api_key` from dashboard) | **PARTIALLY CONFIRMED** | Consistently reported across sources; exact transport (query param vs header) unverified |
| — | API access exists and is public | **PARTIALLY CONFIRMED** | Three official doc hosts identified |
| — | Orders — retrieval | **PARTIALLY CONFIRMED** | "Get information about orders in the database" |
| — | Order creation | **UNKNOWN** | Not needed by this platform; do not build |
| — | Order updates | **UNKNOWN** | **Critical gap** — no endpoint, method or writable-field list obtained |
| — | Customer retrieval | **PARTIALLY CONFIRMED** | Customer management section exists |
| — | Customer phone / name | **PARTIALLY CONFIRMED** (read) / **UNKNOWN** (write) | Fields reported present in shipping address |
| — | Delivery address | **PARTIALLY CONFIRMED** (read) / **UNKNOWN** (write) | Same |
| — | Order items | **PARTIALLY CONFIRMED** | Order management covers items |
| — | Order status | **PARTIALLY CONFIRMED** | Dedicated "Order status" doc page exists; **vocabulary not obtained** |
| — | Shipping information | **PARTIALLY CONFIRMED** | Shipping-partner forwarding described |
| — | Tracking number | **UNKNOWN** | Implied by courier integration; field name unverified |
| — | Courier information | **PARTIALLY CONFIRMED** | Pancake announced a Flash Express PH API integration; J&T linkage not verified |
| — | Webhooks | **PARTIALLY CONFIRMED** | Webhook config UI documented; **event catalogue and signature scheme unknown** |
| — | `order.created` event | **UNKNOWN** | Real-time order sync described, event names not obtained |
| — | `order.updated` event | **UNKNOWN** | Same |
| — | Writable fields | **UNKNOWN** | **Highest-value unknown in the project** |
| — | Read-only fields | **UNKNOWN** | Same |
| — | Rate limits | **UNKNOWN** | No figures found |
| — | Pagination | **UNKNOWN** | No parameter names found |
| — | Error format | **UNKNOWN** | No schema found |

### 1.3 The nine decision questions

| | Question | Answer | Class |
| --- | --- | --- | --- |
| **A** | Can we detect a new order automatically? | **Probably yes, two ways.** Webhook configuration is documented; polling remains available regardless | **PARTIALLY CONFIRMED** |
| **B** | Can we retrieve complete customer/order information? | **Probably yes** — orders, customers, items, shipping all appear in the documented surface | **PARTIALLY CONFIRMED** |
| **C** | Can we update customer/order information? | **Unknown.** No update endpoint verified | **UNKNOWN** |
| **D** | Can we update delivery address? | **Unknown** | **UNKNOWN** |
| **E** | Can we update phone number? | **Unknown** | **UNKNOWN** |
| **F** | Can we update recipient name? | **Unknown** | **UNKNOWN** |
| **G** | Can we update order status? | **Unknown** | **UNKNOWN** |
| **H** | Are there webhooks? | **Probably yes**, user-configurable | **PARTIALLY CONFIRMED** |
| **I** | Is there a sandbox/test environment? | **No evidence found.** Searched specifically; nothing surfaced | **UNKNOWN — assume none** |

### 1.4 What this means

**Reads look feasible. Writes are the risk, and C–G are the single biggest open
question in the project.** The verification loop's value depends on corrections
actually reaching Pancake. If the API cannot update address or phone, the
platform can still detect and flag the problem — but the correction becomes a
manual staff action inside Pancake, which changes the operating model and the
staffing estimate substantially.

That is a *degraded* outcome, not a fatal one. It should be planned for
explicitly rather than discovered in Phase 5.

**On the absent sandbox (I).** If no sandbox exists, the only lawful way to
establish write behaviour is the owner's own test shop with test orders —
never production. `PANCAKE_ALLOW_WRITES` must stay closed until that exists.

### 1.5 Recommended verification actions

1. Open `docs.pancake.biz/pos/api/` and `api-docs.pancake.vn/en/`; enumerate
   every order and customer endpoint with its HTTP method.
2. Establish the writable-field list for orders and customers. **This is the
   priority.**
3. Obtain the webhook event catalogue and the signature/verification scheme.
4. Obtain the order status vocabulary for the §5 mapping table.
5. Ask Pancake support directly, in writing, about: a sandbox, rate limits, and
   whether shipping address and contact phone are updatable post-creation.
6. Confirm how J&T tracking data surfaces in the POS record (see §2).

**Do not write a client method for any endpoint until step 1 is done.**

---

## 2. J&T

### 2.1 What was found

**No self-serve, publicly documented J&T Philippines API was found.** This is
the most consequential finding in the courier section.

What does exist:

- **A contract-gated integration programme.** A J&T API integration platform is
  documented with an onboarding sequence: *Cooperation Agreement → Test API
  Integration → Mapping Process → Production API Integration*, preceded by an
  information form selecting which APIs the business needs. The developer portal
  surfaced (`developer.jet.co.id`) is the **Indonesian** entity; whether the PH
  entity runs the same programme is unverified.
- **Third-party tracking aggregators with real developer documentation** —
  AfterShip, TrackingMore, Track123, Tracktry — all listing J&T Express
  Philippines as a supported carrier with REST APIs, webhooks and SDKs.
- A concrete RTS-relevant detail from AfterShip: completion reasons include
  `DELIVERED`, `LOST`, and **`RETURNED_TO_SENDER`**, the latter mapping to tag
  `Exception` with subtag `Exception_011`. That is exactly the signal this
  platform needs, available through an aggregator.

### 2.2 Capability classification

| Capability | Direct from J&T | Via aggregator |
| --- | --- | --- |
| Tracking lookup | **UNKNOWN** (contract-gated) | **PARTIALLY CONFIRMED** |
| Tracking number as key | **UNKNOWN** | **PARTIALLY CONFIRMED** |
| Shipment events | **UNKNOWN** | **PARTIALLY CONFIRMED** |
| Delivery status | **UNKNOWN** | **PARTIALLY CONFIRMED** |
| Out-for-delivery status | **UNKNOWN** | **UNKNOWN** — granularity unverified |
| Failed delivery | **UNKNOWN** | **UNKNOWN** — granularity unverified |
| Delivery attempt count | **UNKNOWN** | **UNKNOWN** — likely the weakest area |
| **RTS status** | **UNKNOWN** | **PARTIALLY CONFIRMED** (`RETURNED_TO_SENDER` / `Exception_011`) |
| API access | **PARTIALLY CONFIRMED — requires a signed agreement** | **PARTIALLY CONFIRMED — self-serve** |
| Webhooks | **UNKNOWN** | **PARTIALLY CONFIRMED** |
| Polling | **UNKNOWN** | **PARTIALLY CONFIRMED** |
| Authentication | **UNKNOWN** | **PARTIALLY CONFIRMED** (API key) |
| Rate limits | **UNKNOWN** | **UNKNOWN** |
| Sandbox/test | **PARTIALLY CONFIRMED** — a "Test API Integration" stage exists in the onboarding flow | **UNKNOWN** |

### 2.3 Three possible paths — and a recommendation

| Path | Pros | Cons |
| --- | --- | --- |
| **A. Via Pancake** (`D4` preferred) | No new contract, no new credential, no new vendor. Pancake already integrates couriers | Depends entirely on what Pancake exposes (§1, UNKNOWN). Event latency and attempt granularity likely poor |
| **B. Direct J&T API** | Best fidelity, authoritative source | Contract-gated; timeline outside the project's control; PH programme unverified |
| **C. Tracking aggregator** | Self-serve, documented, webhooks, RTS status available now | Third party in the chain; per-tracking cost; **customer PII and shipment data leave the platform** — a data-processing decision requiring privacy review |

**Recommendation: pursue A and B in parallel; hold C as the fallback.**
Path A costs nothing to investigate and is answered by the same Pancake research
already required. Path B has a long lead time, so start the conversation early
even if A succeeds. Path C works, but adds a data processor — that is a
compliance decision for the owner, not an engineering convenience, and it should
not be adopted silently.

**Unchanged prohibition:** scraping the consumer tracking page is not a
production integration and is not an option (`CLAUDE.md` §15.3).

### 2.4 The risk nobody should overlook

**Delivery-attempt granularity is the weakest link.** The `DELIVERY_FAILED`
recovery window is one of the highest-yield interventions in the design, and it
depends on learning about a failed attempt quickly and reliably. No source
established how granular or how timely J&T attempt data is through any path.

If attempt-level data proves unavailable or badly delayed, the delivery-phase
half of the strategy weakens significantly — while the **pre-dispatch half
(awareness, verification, hold-dispatch) is unaffected**. This is a further
argument for the roadmap's existing sequencing: build the pre-handover levers
first, because they do not depend on this unknown.

---

## 3. WebCake

### 3.1 What was found

WebCake (`webcake.io`, docs at `docs.webcake.io` and `docs.pancake.biz/webcake`)
is the Pancake ecosystem's landing-page builder.

Two findings matter:

1. **A custom HTML/JavaScript facility appears to exist.** Documentation
   describes an edit-page path — **Settings → HTML/JavaScript** — with code
   inserted **"before the `</body>` tag"**. There is also a documented
   *"Install a custom Pixel tracking code"* feature and an element-level
   "attach custom tracking code" capability.
2. **A "Connect API" section exists** in the WebCake documentation
   (`webcake/st-f6/st-p5/st-s1`), suggesting outbound API integration is a
   supported concept.

Insertion before `</body>` is the conventional hook for third-party analytics
and pixels, which in practice means arbitrary `<script>` execution. **That is an
inference from the insertion point, not a documented guarantee**, and the
platform's Content-Security-Policy — the thing that would actually block a
`fetch()` to our backend — was not established.

### 3.2 Capability classification

| Requirement | Class | Note |
| --- | --- | --- |
| Execute JavaScript | **PARTIALLY CONFIRMED** | Custom HTML/JavaScript setting + pixel support |
| HTTPS API requests | **UNKNOWN** | Depends on CSP `connect-src` |
| `fetch()` | **UNKNOWN** | Same |
| Submit to an external backend | **UNKNOWN** | Same; a form POST may work where `fetch` does not |
| Query-string parameters | **UNKNOWN** | Depends on whether the page URL preserves the query string |
| Display dynamic order data | **UNKNOWN** | Requires the above two |
| Secure token from the URL | **UNKNOWN** | Same |
| Redirect after submission | **PARTIALLY CONFIRMED** | Trivial if JS executes |
| Mobile browsers | **PARTIALLY CONFIRMED** | It is a landing-page builder; mobile is its core case |

### 3.3 Compatibility test specification

This is the cheapest high-value experiment available and should run in Phase 1.
It requires no application code, no credentials and no customer data.

**Setup.** One WebCake page, unpublished or unlisted. One throwaway HTTPS
endpoint that logs a request and returns permissive CORS headers. No real order
data at any point.

| # | Test | Method | Pass criterion |
| --- | --- | --- | --- |
| **T1** | Does JS execute at all? | Insert `<script>document.title='JS-OK'</script>` | Title changes |
| **T2** | Is the DOM writable? | Script writes into a placeholder `<div>` | Text appears |
| **T3** | Is the query string preserved? | Load `?token=TESTVALUE`; render `location.search` | `TESTVALUE` displayed |
| **T4** | Does the query string survive redirects? | Load with the parameter, observe the final URL | Parameter still present |
| **T5** | Outbound `fetch()` GET | `fetch('https://<test-endpoint>/probe')` | Endpoint logs the hit; **CSP error in console = FAIL** |
| **T6** | Outbound `fetch()` POST + JSON | POST a JSON body | Endpoint logs the body |
| **T7** | CORS preflight | POST with `Content-Type: application/json` | `OPTIONS` seen and succeeds |
| **T8** | Native form POST fallback | `<form method="POST" action="https://…">` | Endpoint receives the POST |
| **T9** | CSP inspection | Read `Content-Security-Policy` response header and console errors | Record `connect-src`, `script-src` verbatim |
| **T10** | External stylesheet/font blocked? | Attempt one; confirm the page still renders | Graceful degradation |
| **T11** | Mobile rendering | Real Android + iOS device, mobile data | Layout, tap targets, keyboard usable |
| **T12** | Referrer policy control | Set `<meta name="referrer" content="no-referrer">`; call the endpoint | No `Referer` header — **token leak control** |
| **T13** | Script survives republish | Re-save and republish the page | Code still present and functional |
| **T14** | Script size ceiling | Insert ~50 KB of JS | Accepted and executes |

**Decision rule.**

- T1, T3, T5/T6 all pass → the designed architecture works as specified.
- T1 and T3 pass, T5/T6 fail but T8 passes → **fallback design**: a plain form
  POST to our backend, which renders its own confirmation page. Slightly worse
  UX, fully acceptable, no framework needed.
- T1 or T3 fail → **WebCake cannot host this form.** Host the page on our own
  domain and use WebCake only to link to it. `D5` then becomes urgent.

**T12 deserves emphasis.** The review token travels in the URL. Without referrer
control, any outbound request from the page can leak that token to a third
party. If T12 fails, token lifetime must be shortened aggressively and the
exposure recorded as an accepted, documented weakness.

---

## 4. Google Sheets

### 4.1 Quantified limits

| Limit | Value | Class |
| --- | --- | --- |
| Read requests / minute / project | **300** | **PARTIALLY CONFIRMED** |
| Read requests / minute / user / project | **60** | **PARTIALLY CONFIRMED** |
| Write requests / minute / project | **300** | **PARTIALLY CONFIRMED** |
| Write requests / minute / user / project | **60** | **PARTIALLY CONFIRMED** |
| Over-quota behaviour | **HTTP 429**, quota refills each minute, exponential backoff required | **PARTIALLY CONFIRMED** |
| Cells per spreadsheet | **10,000,000** (raised from 5M in 2023), shared across all tabs | **PARTIALLY CONFIRMED** |
| Per-day quota | None found for Sheets API | **UNKNOWN** |
| Apps Script execution time | **6 minutes per run** (consumer *and* Workspace) | **PARTIALLY CONFIRMED** |
| Apps Script trigger runtime / day | 90 min consumer, 6 h Workspace | **PARTIALLY CONFIRMED** |
| Apps Script UrlFetch calls / day | 20,000 consumer, 100,000 Workspace — **hard, not increasable** | **PARTIALLY CONFIRMED** |

### 4.2 What the numbers mean for this platform

**The binding constraint is 60 writes per minute per user per project**, because
the platform authenticates as a single service account — so the per-user and
per-project ceilings collapse onto the same identity unless multiple service
accounts are used.

A single order generates writes across `Orders`, `OrderItems`, `Customers`,
`SMSLogs`, `RTSRiskScores`, `AutomationRuns`, `SystemEvents` and `AuditLogs`.
Naively that is **8–15 writes per order event**, and an order produces many
events across its life.

Rough sizing, deliberately conservative:

| Orders/day | Est. writes/day | Peak writes/min (unbatched) | Verdict |
| --- | --- | --- | --- |
| 50 | ~4,000 | well under 60 | Comfortable |
| 200 | ~16,000 | approaches 60 in bursts | Workable **with batching** |
| 500 | ~40,000 | exceeds 60 regularly | **Batching mandatory**; migration in sight |
| 1,000+ | ~80,000+ | far exceeds | **Sheets is the wrong store** |

**This sizing is unusable as a decision input until `U12` (actual order volume)
is answered.** That is the Phase 1 baseline task, and this table is one more
reason it cannot be skipped.

### 4.3 Structural limitations and their handling

| Limitation | Reality | MVP handling |
| --- | --- | --- |
| Concurrent requests | No transactions, no row locking | Single logical writer per dataset via the write queue |
| Race conditions | Two updates to one row silently clobber | `updated_at` precondition; mismatch raises a `SystemEvent` |
| Locking | Absent from the API | Serialize at the application layer, not the storage layer |
| Row volume | 10M cells total; a 25-column sheet ≈ 400k rows *for the whole file* | Per-dataset row budgets; archive append-only datasets |
| Webhook handling | Sheets cannot receive webhooks | The backend receives them; Sheets is only a store |
| SMS logging | Append-heavy, the highest-volume dataset | Batch appends; strong archival candidate |
| Inbound SMS | Append + read for matching | Cache customer→phone index in memory |
| Audit logs | Append-only, must be immutable | No update/delete exposed by the repository |

**Apps Script is not recommended as the runtime.** The 6-minute execution cap
and hard UrlFetch ceilings make it unsuitable for a webhook-driven system with
retries and queues. Use Sheets purely as a *store*, accessed by a real backend
through the Sheets API.

### 4.4 The replacement trigger

Migrate when **any one** of these is true — the first is the loudest:

1. **429s occur in normal operation**, not just in bursts.
2. p95 read latency on the hot path exceeds ~2 s.
3. Any dataset approaches its row budget, or the file approaches 10M cells.
4. Concurrent-write conflicts appear in `SystemEvents` at a non-trivial rate.
5. Per-row access control becomes a compliance requirement.
6. **Sustained volume above roughly 200–300 orders/day.**

### 4.5 Do not over-engineer the MVP

Sheets is the right MVP choice: zero infrastructure, and operators can read and
edit configuration directly — which genuinely matters for template and
automation tuning. The correct investment is **not** a clever Sheets
optimization layer; it is the **repository abstraction** that makes the eventual
migration a swap. Build the boring repository, accept Sheets' limits, and
migrate on the trigger.

---

## 5. SMS environment

Full analysis is in **[`PHILIPPINES_SMS_COMPLIANCE.md`](PHILIPPINES_SMS_COMPLIANCE.md)**.

The finding that most affects architecture is repeated here because it changes
a design assumption:

> **In the Philippines, an alphanumeric sender ID is one-way only and must be
> pre-registered with the telcos; long numbers support inbound (MO) but
> reportedly not outbound. One identity that both sends branded transactional
> SMS and receives replies does not appear to exist through standard
> aggregators.**

`CLAUDE.md` §12.3 specifies **sticky routing** — "replies must return through
the channel that sent the original message; a conversation must not appear to
jump numbers." **In the Philippine market that may be impossible as written.**
See §6.4 below for the options and §7 for the channel-type consequences.

---

## 6. SMS provider options

### 6.1 Candidates found

| Provider | Type | PH presence | Notes |
| --- | --- | --- | --- |
| **Semaphore** | Local PH gateway | Yes | Custom sender names, delivery reports, documented API (`semaphore.co/docs`); reported ≈ ₱0.50/SMS |
| **iTexMo** | Local PH gateway | Yes | Long-established; credit-package pricing |
| **PhilSMS** | Local PH gateway | Yes | Reported from ≈ ₱0.35, no minimum top-up |
| **CloudSMS** | Local PH gateway | Yes | Reported ≈ ₱0.50/SMS; Globe/Smart/Sun/DITO |
| **engageSPARK** | Regional, PH two-way | Yes | **Documents PH two-way SMS with virtual numbers (`22585-xxx`), reverse-billed, ~48 h setup** |
| **Twilio / Vonage / Infobip / Sinch / 8x8 / SMSGlobal** | Global CPaaS | Yes, via aggregation | Strong docs and compliance guidance; higher unit cost; PH sender-ID registration required |
| **AWS End User Messaging** | Global | Yes | Publishes PH sender-ID registration requirements |

Reported unit economics: local providers ≈ ₱0.30–0.50/SMS; one comparison put
local pricing at roughly **2.4× cheaper** than a global CPaaS. Sender-ID
registration is commonly free but takes **2–4 weeks**.

### 6.2 Evaluation against this platform's actual needs

| Need | Weight | Comment |
| --- | --- | --- |
| Outbound transactional | Essential | All candidates |
| **Inbound SMS** | **Essential** | **The differentiator.** Most local bulk gateways are send-only |
| Delivery receipts (DLR) | High | Feeds the `INVALID_PHONE` risk signal |
| API + webhook | Essential | Webhook inbound preferred over polling |
| PH sender identity | Essential | Registered sender ID or virtual number |
| Cost | Medium | Real, but not decisive |
| Reliability | High | A dead channel silently stops all prevention |
| Compliance support | **High** | Sender-ID registration assistance has real value |

### 6.3 Recommendation

**No provider can be selected on this research alone**, because the decisive
question — verified inbound-SMS support with a webhook, on a PH number — was not
confirmable for any candidate from search summaries.

**Shortlist to evaluate, in this order:**

1. **engageSPARK** — the only candidate whose PH **two-way** capability was
   documented in what was found. Evaluate first specifically for inbound.
2. **Semaphore** — strongest local documentation and sender-name support for
   outbound; confirm whether inbound exists at all.
3. **A global CPaaS (Infobip / Sinch / Twilio)** — most mature compliance
   tooling and clearest published PH restrictions; use as the benchmark for
   what "good" looks like, and as fallback if local providers cannot do inbound.

**A likely outcome is a split:** one provider for outbound branded transactional
SMS under a registered sender ID, another number/provider for inbound. That is
operationally acceptable and it is precisely why `ChannelRouterPort` exists —
but it breaks the sticky-routing assumption, and customers must be told in the
message body where to reply.

**Explicitly not recommended: choosing on price.** The cost difference across
candidates is a few centavos per message. A provider that cannot do inbound
removes the highest-value RTS signal the platform has (`DID_NOT_ORDER` arriving
at hour two), and no unit-price saving compensates for that.

### 6.4 Questions to put to every provider in writing

1. Do you support **inbound** SMS on a PH number, delivered by webhook?
2. Can a customer reply to our registered alphanumeric sender ID? (Expected
   answer: **no** — confirm it.)
3. If replies need a separate number, what type, what cost, what lead time?
4. Do you deliver DLRs by webhook, with what status vocabulary?
5. What is your sender-ID registration process, cost and lead time per telco?
6. What throughput do you support, and what happens when it is exceeded?
7. Do you sign a data-processing agreement, and where is data stored?
8. What is your PH coverage — Globe, Smart, DITO — and any per-telco caveats?

---

## 7. Multi-SIM

### 7.1 ⚠️ A prohibition that this research made concrete

Vendor material for GSM modem pools and Android gateways openly markets
**"IMEI rotation", "automatic SIM switching", "SIM-bank integration to prevent
carrier detection and throttling"**, and IP rotation "to reduce the risk of
number blacklisting".

**These features are exactly what `CLAUDE.md` §3.1.9 and §12.4 forbid.** They
are mechanisms for evading carrier spam controls. If hardware is adopted, these
capabilities must be **left disabled**, and the ban must be explicit in the
runbook — not left to the judgement of whoever configures the device.

The legitimate uses remain: capacity within permitted limits, redundancy,
separation of transactional from support traffic, and operator coverage.

### 7.2 Comparison

| | A. SMS API provider | B. GSM modem | C. Android gateway | D. Physical SIM infra | E. Hybrid |
| --- | --- | --- | --- | --- | --- |
| **Outbound** | Excellent, registered sender ID | Works; **~500–2,000/day/SIM carrier fair use** | Same limits, lower throughput | Same limits × N | Excellent |
| **Inbound** | **Depends on provider** — often unsupported | **Native — a real SIM receives SMS** | **Native** | Native | **Best of both** |
| **DLRs** | Standard, webhook | Network-level only, weaker | Weakest | Weak | Mixed |
| **Reliability** | High (SLA) | Medium — hardware, power, signal | **Low** — phone OS, battery, updates | Medium | Medium-high |
| **Scaling** | Elastic | Add hardware | Poor | Costly | Good |
| **Maintenance** | Minimal | Real ops burden | High — a phone is not a server | High | Medium |
| **Carrier restrictions** | Managed by provider | **Fair-use caps; blocking risk** | Same | Same | Mixed |
| **Compliance** | Provider assists; sender ID registered | **Every SIM registered under RA 11934 to the business** | Same | Same | Both regimes apply |
| **Monitoring** | Provider dashboards + API | Build it yourself | Build it yourself | Build it yourself | Two systems |
| **Branded sender** | **Yes** | No — a mobile number | No | No | Yes for outbound |

### 7.3 Recommendation

**Start with A (API provider) for outbound. Add a single inbound path — a
provider virtual number if available, otherwise one C (Android gateway) or B
(GSM modem) SIM — only if no provider offers inbound.**

Reasoning:

- Outbound needs a **registered, branded sender ID** for deliverability and
  trust. Hardware cannot provide one; it sends from a mobile number.
- Inbound needs a **real receiving number**. If no provider offers one, a single
  hardware SIM is a legitimate, low-volume solution — inbound volume is a small
  fraction of outbound.
- Hardware fair-use caps (~500–2,000 SMS/day/SIM) make hardware unsuitable as
  the primary outbound path at any real order volume, and scaling it invites
  exactly the evasion behaviours that are prohibited.

**Do not build a SIM farm.** Beyond a handful of SIMs, capacity growth through
hardware becomes indistinguishable from spam-control evasion in both intent and
carrier perception. If outbound capacity is short, the answer is a provider with
higher throughput, not more SIMs.

---

## 8. Backend stack

### 8.1 What the requirements actually demand

Not raw throughput. This platform is I/O-bound, integration-heavy, and
correctness-critical:

- HTTPS endpoints for four webhook sources plus the form API
- Scheduled pollers, sweepers and retention jobs
- A durable job/retry mechanism with idempotency
- Google Sheets, later PostgreSQL, behind one repository interface
- HTTP clients for Pancake, J&T/aggregator, SMS provider
- An AI tool broker with strict argument validation
- Staff authentication with RBAC
- **Strong typing at every boundary**, because external data is untrusted and
  fail-closed behaviour is a safety requirement

### 8.2 Comparison

| Criterion | **Node.js + TypeScript** | **Python** | Go | PHP (Laravel) |
| --- | --- | --- | --- | --- |
| Google Sheets client | Official `googleapis` — excellent | Official client — excellent | Official — good | Community |
| Webhooks / HTTP | Excellent | Excellent | Excellent | Excellent |
| Queues / jobs | BullMQ (Redis), mature | Celery/RQ, mature | Solid, more manual | Horizon, mature |
| SMS SDKs | Broad | Broad | Thinner | Moderate |
| **AI tool ecosystem** | **Excellent** | **Best-in-class** | Limited | Limited |
| Boundary typing | **TypeScript + Zod — excellent** | Pydantic — very good | Compile-time, verbose | Weakest |
| Shared code with the WebCake form | **Yes — same language** | No | No | No |
| Deployment | Trivial everywhere | Trivial | Single binary | Common in PH hosting |
| Hiring in PH | **Very strong** | Strong | Weak | Very strong |
| Maintainability | High with strict TS | High with type hints | High | Medium |

### 8.3 Recommendation: **Node.js + TypeScript**

One primary stack, as asked.

**Why:**

1. **Type safety where this project needs it most.** Every safety rule in
   `CLAUDE.md` is a fail-closed boundary check — gates, template variables,
   webhook payloads, AI tool arguments. TypeScript with a runtime validator
   (Zod or equivalent) enforces the same schema at compile time *and* at the
   boundary. Python with Pydantic is close; the deciding factor is #2.
2. **One language across backend and customer form.** The WebCake form is
   vanilla JavaScript. Shared validation logic — phone normalization, address
   completeness — means one implementation, one test suite, and no drift between
   what the form accepts and what the backend accepts.
3. **Mature, boring infrastructure** for exactly this shape of system: Express
   or Fastify for webhooks, BullMQ for retries with backoff and idempotency,
   node-cron for pollers, `googleapis` for Sheets.
4. **Hiring reality in the Philippines.** Node/TS is abundant. A platform the
   owner cannot staff is a platform that stops when the first developer leaves.
5. **AI tooling is first-class**, and the VA is a later phase where SDK
   maturity will matter.

**The honest counter-argument.** Python's AI and data-analysis ecosystem is
better, and risk-weight calibration (Phase 6) is a data task. That is a real
advantage — but calibration is periodic offline analysis that can be done in
Python against exported data regardless of the service language. It does not
justify splitting the operational stack.

**Recommended shape:** TypeScript (strict), Fastify, Zod at every boundary,
BullMQ + Redis for jobs, `googleapis` for Sheets, Vitest/Jest for tests, pnpm.
Deployment target follows `D2`.

> Recorded as a **recommendation**. `D1` remains the owner's decision.

---

## 9. Database evolution

### 9.1 The path

```
  STAGE 1 — Google Sheets (MVP)
     Zero infrastructure · operator-legible · quota-bound
     Triggers to move: §4.4
                    │
                    ▼
  STAGE 2 — PostgreSQL (managed)
     Transactions · constraints · indexes · real concurrency
     Sheets demoted to a read-only operator view (optional)
                    │
                    ▼
  STAGE 3 — Production-hardened PostgreSQL
     Replicas · PITR backups · partitioned append-only tables ·
     row-level security · archival tiering
```

### 9.2 Cutover procedure

1. Implement `PostgresRepository` against the **existing** port. No domain change.
2. **Shadow mode:** write to both, read from Sheets, log every divergence.
3. Backfill history; reconcile counts and checksums per dataset.
4. Switch reads to Postgres, keep dual writes.
5. Switch writes; keep Sheets read-only for a defined period.
6. Retire Sheets as a store.

**Success criterion:** zero changes under `domain/` and `application/`. If the
migration forces business-logic edits, the abstraction failed — fix that first.

### 9.3 The interfaces that make this work

| Interface | Why it matters |
| --- | --- |
| `RepositoryPort<T>` per dataset | The only thing business logic knows about storage |
| `findById` / `findBy` / `append` / `update` / `appendIfAbsent` | A vocabulary both engines can satisfy honestly |
| **No `update`/`delete` on immutable datasets** | Immutability holds under any engine |
| **Platform-generated IDs, never row numbers** | **The single most important rule** — row numbers do not survive migration |
| Idempotency ledger behind the port | Semantics preserved when the engine changes |
| Type codec at the adapter edge | Sheets' text-only storage never leaks into the domain |
| `UnitOfWork` (no-op on Sheets) | Lets Postgres add real transactions later without new call sites |

### 9.4 Design choices to make now, at zero cost

- **Generate UUID/prefixed IDs from day one.**
- **Store money as decimal strings with explicit currency** — maps cleanly to
  `NUMERIC`.
- **Store timestamps as ISO-8601 text with offset** — maps cleanly to
  `TIMESTAMPTZ`.
- **Model append-only datasets as event streams**, not mutable tables — they
  become partitioned tables trivially.
- **Never encode a relationship as "the row below"**.
- **Keep the dataset list stable**; sheets become tables one-for-one.

---

## 10. Consolidated unknowns

Ranked by how much damage each does if it resolves badly.

| # | Unknown | If it resolves badly | Blocks |
| --- | --- | --- | --- |
| **1** | **Pancake writable fields (C–G)** | Corrections cannot be applied automatically; verification degrades to a manual staff workflow | Phase 4/5 write path |
| **2** | **Inbound SMS on a PH number** | The strongest early RTS signals are lost | Phase 3 inbound, §9 of the spec |
| **3** | **J&T attempt/failure granularity** | Delivery-phase recovery weakens; pre-dispatch levers unaffected | Delivery-phase automations |
| **4** | **WebCake CSP / `fetch()`** | Form must be self-hosted; `D5` becomes urgent | Phase 4 |
| **5** | **Baseline RTS rate and volume (`U12`)** | No sizing, no target, no provable impact | Everything measurable |
| **6** | **Pancake webhook events + signatures** | Fall back to polling; higher latency, still workable | Phase 5 ingestion |
| **7** | **Pancake sandbox** | Write testing needs the owner's own test shop | Gate 5.8 |
| **8** | **Sender-ID registration lead time** | 2–4 weeks of schedule, per telco | Phase 5.4 |
| **9** | **Compliance review outcome** | May restrict message content, timing or frequency | Any real SMS |
| **10** | **Pancake rate limits / pagination** | Ingestion design may need rework | Phase 5 |
| **11** | **J&T PH programme terms** | Path B unavailable; fall back to A or C | `D4` |
| **12** | **Sheets quota at real volume** | Earlier migration than planned | Phase 6 timing |

---

## 11. Sources

All URLs surfaced during this research on **2026-08-22**. **None was opened
directly** — see the banner at the top. Each needs a human to verify and record
a date checked.

**Pancake** — `https://api-docs.pancake.vn/en/` · `https://developer.pancake.biz/` ·
`https://docs.pancake.biz/pos/api/` · `https://docs.pancake.biz/pos/intro?lang=en` ·
`https://docs.pancake.biz/pos/st-f4/st-p1/st-s6?lang=en` (order status) ·
`https://docs.pancake.biz/pos/st-f5/st-p1?lang=en` (customers) ·
`https://docs.pos.pages.fm/pos/english` · `https://pos.pages.fm/api/v1` (base URL) ·
`https://glama.ai/mcp/servers/nguyennguyenit/pancake-pos-mcp` (third-party wrapper)

**J&T** — `https://developer.jet.co.id/documentation` (Indonesian entity) ·
`https://www.aftership.com/carriers/jtexpress-ph/api` ·
`https://www.trackingmore.com/jtexpress-ph-tracking-api` ·
`https://www.track123.com/carriers/jtexpressph/api` ·
`https://www.tracktry.com/jt-express-tracking-api.html`

**WebCake** — `https://docs.webcake.io/en` ·
`https://docs.pancake.biz/webcake/intro?lang=en` ·
`https://docs.webcake.io/en/theo-doi-do-luong-landing-page/ma-chuyen-doi-facbook-pixel/2.1-install-a-custom-pixel-tracking-code` ·
`https://docs.pancake.biz/webcake/st-f4/st-p3/st-s2?lang=en` (custom pixel) ·
`https://docs.pancake.biz/webcake/st-f6/st-p5/st-s1?lang=en` (Connect API)

**Google** — `https://developers.google.com/workspace/sheets/api/limits` ·
`https://support.google.com/docs/thread/260003418` (10M cells) ·
Apps Script quota summaries (secondary, 2026)

**SMS providers** — `https://semaphore.co/` · `https://semaphore.co/docs` ·
`https://itexmo.com/sms-api-philippines` · `https://philsms.com/` ·
`https://www.cloudsms.io/` · `https://www.engagespark.com/support/2-way-sms-philippines/` ·
`https://api.support.vonage.com/hc/en-us/articles/204017413-Philippines-SMS-Features-and-Restrictions` ·
`https://support.cpaas.8x8.com/hc/en-us/articles/4408634760601-Step-by-Step-Guide-to-Register-Your-Alphanumeric-Sender-ID-in-The-Philippines` ·
`https://support.app.sinch.com/hc/en-us/articles/13995288504847-Philippines-Sending-Requirements` ·
`https://knowledgebase.smsglobal.com/en/articles/5185786-philippines-laws-and-restrictions` ·
`https://www.infobip.com/docs/essentials/asia-registration/philippines-letter-of-authorization-loa-guidelines` ·
`https://docs.aws.amazon.com/sms-voice/latest/userguide/registrations-philippines.html` ·
`https://www.cast.ph/insights/sms-sender-id-philippines-guide-2026`

**Philippine law** — see [`PHILIPPINES_SMS_COMPLIANCE.md`](PHILIPPINES_SMS_COMPLIANCE.md) §7.

**Multi-SIM hardware** — vendor and community material from `starti.ai`,
`blog.telarvostore.com`, `sms8.io`, `docs.sms-gate.app`. **Commercial vendor
content; treat throughput claims as marketing.** Cited here only for the
carrier fair-use figures and for documenting the evasion features this project
prohibits.
