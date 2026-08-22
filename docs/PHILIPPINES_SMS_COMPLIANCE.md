# Philippine SMS Compliance — Research Register

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Research performed** | 2026-08-22 |
| **Status** | Research findings for legal review. **Not a compliance assessment.** |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md) §13. |

---

## ⚠️ This document does not claim compliance

**Nothing here is legal advice, and nothing here establishes that this platform
complies with anything.**

Two limits apply to every statement below:

1. **No primary source was read directly.** This session's egress policy blocked
   direct page fetches to every host attempted, including `privacy.gov.ph`.
   Findings come from web search-result summaries. Statute numbers, titles and
   provisions surfaced consistently and match official-domain URLs, but the
   official text was not opened.
2. **No lawyer has reviewed this.** Statutory interpretation — especially the
   central question in §3.1, whether this platform's messages are "commercial or
   promotional" — is a legal judgement, not an engineering one.

**Before any real SMS is sent, a qualified Philippine practitioner must review
this and the register in §7 must be completed with dates and reviewer names.**

### Classification used throughout

| Tag | Meaning |
| --- | --- |
| **LEGAL REQUIREMENT** | Appears to arise from statute or regulation. **All are pending verification.** |
| **PROVIDER REQUIREMENT** | Imposed by telcos, aggregators or carriers as a condition of service |
| **BEST PRACTICE** | Not obligatory as far as found; reduces risk and protects the channel |
| **REQUIRES LEGAL REVIEW** | Cannot be resolved without qualified advice |

---

## Contents

1. [Instruments identified](#1-instruments-identified)
2. [Transactional vs promotional](#2-transactional-vs-promotional)
3. [The central open question](#3-the-central-open-question)
4. [Requirements by area](#4-requirements-by-area)
5. [Sender identity and SIM registration](#5-sender-identity-and-sim-registration)
6. [Platform controls mapped to requirements](#6-platform-controls-mapped-to-requirements)
7. [Source register — to be completed](#7-source-register--to-be-completed)
8. [Questions for the legal reviewer](#8-questions-for-the-legal-reviewer)

---

## 1. Instruments identified

| Instrument | Body | Relevance | Official URL surfaced |
| --- | --- | --- | --- |
| **RA 10173** — Data Privacy Act of 2012, and its IRR | NPC | Lawful basis, data subject rights, breach, retention | `officialgazette.gov.ph/2012/08/15/republic-act-no-10173/`; IRR at `elibrary.judiciary.gov.ph/thebookshelf/showdocs/2/70735` |
| **NTC MC No. 03-03-2005** — Rules and Regulations on Broadcast Messaging Service | NTC | **Opt-in, opt-out, quiet hours for commercial/promotional push messages** | `elibrary.judiciary.gov.ph/thebookshelf/showdocs/11/42711` |
| **RA 11934** — SIM Registration Act (2022) | NTC / DICT | Every sending SIM must be registered | `officialgazette.gov.ph/2022/10/10/republic-act-no-11934/`; `elibrary.judiciary.gov.ph/thebookshelf/showdocs/2/95890` |
| NPC advisory opinions | NPC | Consent, marketing, lawful basis | e.g. Advisory Opinion No. 2020-041 (PDF on `privacy.gov.ph`) |
| RA 7394 — Consumer Act | DTI | Consumer protection generally | Not researched this pass |
| RA 8792 — E-Commerce Act; Internet Transactions Act | DTI | Electronic transactions | Not researched this pass |

**Correction to the working assumption in `CLAUDE.md` §13.2:** that table
listed the SMS instrument as "NTC memorandum circulars on unsolicited commercial
messages" without a number. The specific instrument found is
**MC No. 03-03-2005 on Broadcast Messaging Service**, and its scope wording
matters a great deal — see §3.

---

## 2. Transactional vs promotional

### 2.1 What RA 10173 §12 appears to establish

Processing of personal information is permitted where at least one condition
exists, including:

- **§12(a)** the data subject has given consent; **or**
- **§12(b)** processing is **necessary and related to the fulfilment of a
  contract with the data subject**, or to take steps at the data subject's
  request prior to entering a contract.

**Why this matters more than anything else in this document.** A COD order is a
contract with the customer. Messages that exist to *perform* that contract —
confirming what was ordered, verifying the delivery address, coordinating the
delivery attempt — plausibly rest on **§12(b)**, not on marketing consent.

Promotional messages have no such basis and require consent obtained separately.

**Tag: LEGAL REQUIREMENT (pending verification) + REQUIRES LEGAL REVIEW.**

### 2.2 The platform's message classes against that distinction

| Template | Purpose | Likely class | Basis argued |
| --- | --- | --- | --- |
| `ORDER_CONFIRMATION` | Tell the customer the order exists, its contents, the COD total | Transactional | §12(b) |
| `ORDER_REVIEW` / `ORDER_REVIEW_REMINDER` | Verify address, phone, items before dispatch | Transactional | §12(b) |
| `ORDER_PROCESSING` / `ORDER_PACKED` | Fulfilment status | Transactional | §12(b) |
| `COURIER_RECEIVED` / `IN_TRANSIT` | Courier and tracking | Transactional | §12(b) |
| `OUT_FOR_DELIVERY` | Be available; prepare payment | Transactional | §12(b) |
| `DELIVERY_FAILED` / `RTS_WARNING` | Recover a failing delivery | Transactional | §12(b) |
| `DELIVERED` | Closure | Transactional | §12(b) |
| *(none today)* | Marketing | Promotional | **Consent only** |

**Every template in the initial set is transactional by design.** No promotional
template exists, and none should be added without a separate consent mechanism.

**Tag: BEST PRACTICE** — but it is also the strongest structural protection the
platform has, so §7.5 of the spec makes it mandatory rather than advisory.

---

## 3. The central open question

### 3.1 Does NTC MC 03-03-2005 apply to these messages?

What was found about the circular's scope:

- It governs **commercial and promotional** broadcast/push messages —
  "advertisements and surveys".
- Such messages may be sent **only to subscribers who have given prior consent
  or specifically opted in**. Non-response to an opt-in request counts as **not**
  opted in, and the broadcast must stop.
- Senders must provide a valid address/number and an **opt-out command**.
- **Messages may not be sent between 21:00 and 07:00**, except for paid
  subscription services.
- It **does not cover** emergency, distress, public service information
  messages, network advisories, and consumer welfare and protection advisories.

**The question that decides the platform's messaging model:**

> Is an order-confirmation or delivery-coordination SMS, sent to a customer who
> placed an order, a *"commercial or promotional broadcast/push message"* within
> this circular — or is it transactional correspondence performing a contract,
> outside its scope?

**A reasonable reading is that it falls outside**: these are neither
advertisements nor surveys, they are not broadcast to a list, and each is
triggered by the recipient's own order. But "reasonable reading" is not a legal
conclusion, and the consequences of being wrong are opposite:

| If **outside** scope | If **inside** scope |
| --- | --- |
| Transactional messages may be sent on the §12(b) contract basis | **Prior opt-in required before any message** |
| Quiet hours are a best practice | **21:00–07:00 is a hard prohibition** |
| Opt-out honoured as policy and under the DPA | Opt-out mechanism mandatory in-message |

**Tag: REQUIRES LEGAL REVIEW — this is question 1 for the reviewer.**

### 3.2 How the platform should behave until that is answered

**Design for the stricter reading.** Every control below is already in the
architecture, costs little, and makes the answer a configuration change rather
than a redesign:

1. Quiet hours **default to 21:00–07:00 Asia/Manila**, configurable, with
   exemptions only by explicit configuration — never a code default.
2. Every message carries opt-out instructions where length permits.
3. Suppression is immediate, permanent, and checked centrally at send time.
4. Consent is recorded as a first-class object even where §12(b) is the basis
   relied on, so the evidence exists either way.
5. Message class is stamped on every template and every sent message.

---

## 4. Requirements by area

### 4.1 Consent

| # | Requirement | Tag |
| --- | --- | --- |
| C1 | Record purpose, timestamp, source, scope and evidence for every consent | **LEGAL REQUIREMENT** (DPA accountability) |
| C2 | Never infer marketing consent from a purchase | **LEGAL REQUIREMENT** |
| C3 | Promotional sending requires separate opt-in | **LEGAL REQUIREMENT** (NTC MC 03-03-2005) |
| C4 | Non-response to an opt-in request is **not** consent | **LEGAL REQUIREMENT** |
| C5 | Consent must be withdrawable as easily as given | **LEGAL REQUIREMENT** |
| C6 | Record consent even where §12(b) is the basis | **BEST PRACTICE** |
| C7 | Whether the order form's terms constitute valid consent | **REQUIRES LEGAL REVIEW** |

### 4.2 Opt-out and suppression

| # | Requirement | Tag |
| --- | --- | --- |
| O1 | Provide an opt-out mechanism and a valid reply address/number | **LEGAL REQUIREMENT** |
| O2 | Honour opt-out immediately across **all** channels | **LEGAL REQUIREMENT** |
| O3 | Deterministic keyword matching, no AI in the path | **BEST PRACTICE** |
| O4 | Never reversible by automation or AI — only recorded re-consent | **BEST PRACTICE** |
| O5 | Cancel already-queued messages on opt-out | **BEST PRACTICE** |
| O6 | Retain the suppression list indefinitely, even past other retention limits | **REQUIRES LEGAL REVIEW** — honouring an opt-out forever requires remembering it forever, which is in tension with data minimization |
| O7 | Whether transactional delivery messages may continue after opt-out | **REQUIRES LEGAL REVIEW** — a customer awaiting a COD parcel may still need delivery contact |

> **O7 is a genuine conflict, not a technicality.** A customer who opts out
> still has a parcel arriving and money to pay. Suppressing the
> `OUT_FOR_DELIVERY` message may cause the failed delivery the platform exists
> to prevent. Do not resolve this in code — put it to the reviewer, and
> whatever the answer, document the exception rather than assuming it.

### 4.3 Timing and frequency

| # | Requirement | Tag |
| --- | --- | --- |
| T1 | No commercial/promotional messages 21:00–07:00 | **LEGAL REQUIREMENT** (scope per §3.1) |
| T2 | Apply quiet hours to transactional messages by default | **BEST PRACTICE** |
| T3 | Per-order and per-customer frequency caps | **BEST PRACTICE** — also a guardrail metric |
| T4 | No duplicate message for the same order/category/state | **BEST PRACTICE** |
| T5 | Whether a delivery-critical message may be exempted from quiet hours | **REQUIRES LEGAL REVIEW** |

### 4.4 Data privacy

| # | Requirement | Tag |
| --- | --- | --- |
| P1 | Establish and record a lawful basis per processing purpose | **LEGAL REQUIREMENT** |
| P2 | Data minimization — collect and retain only what is needed | **LEGAL REQUIREMENT** |
| P3 | Declared retention periods with enforced deletion/anonymization | **LEGAL REQUIREMENT** |
| P4 | Support access, correction, erasure, objection, portability | **LEGAL REQUIREMENT** |
| P5 | Breach notification to NPC and data subjects within the prescribed period | **LEGAL REQUIREMENT** — **period not verified** |
| P6 | Appoint a Data Protection Officer | **LEGAL REQUIREMENT** — applicability to this business unverified |
| P7 | NPC registration of the processing system | **REQUIRES LEGAL REVIEW** — thresholds unverified |
| P8 | Privacy impact assessment | **BEST PRACTICE / possibly required** |
| P9 | Security measures — encryption in transit and at rest, access control | **LEGAL REQUIREMENT** |
| P10 | Audit logs covering access as well as change | **BEST PRACTICE** |
| P11 | Cross-border transfer must be a recorded decision | **LEGAL REQUIREMENT** — depends on `D2` hosting |
| P12 | A tracking aggregator or SMS provider is a **data processor** requiring an agreement | **LEGAL REQUIREMENT** |
| P13 | Automated decisions (risk scoring) must be explainable | **REQUIRES LEGAL REVIEW** — extent of any DPA right unverified |

> **P12 has an architectural consequence.** Routing tracking through a
> third-party aggregator (research §2.3, path C) sends customer and shipment
> data to another company. That is a processing decision requiring an agreement
> and a privacy assessment — not merely an engineering convenience.

---

## 5. Sender identity and SIM registration

> ### ⚠️ §5.1 and §5.2 are SUPERSEDED by the MVP transport decision
>
> The MVP sends from a **real SMART prepaid SIM mobile number** via an
> owner-operated Android gateway. **No alphanumeric sender ID is registered,
> requested, or simulated**, so the registration process and the one-way
> limitation below do not apply to the MVP.
>
> **Net effect on compliance:**
> - Sender-ID registration (2–4 weeks per telco) — **no longer required**.
> - The two-way problem — **resolved**; one number sends and receives.
> - **RA 11934 SIM registration (§5.3) becomes the central obligation**, and
>   applies to every SIM the platform sends from or receives on.
> - **One fewer data processor**: no aggregator handles customer messages in the
>   MVP, which simplifies the Data Privacy Act position (P12).
> - **The gateway device itself becomes a processing location** and must appear
>   in the processing inventory.
>
> §5.1 and §5.2 remain relevant to any future migration to a commercial
> provider, and are retained for that reason.

### 5.1 Sender ID registration — **PROVIDER REQUIREMENT** *(superseded for MVP)*

| Finding | Detail |
| --- | --- |
| Pre-registration | **Required** for alphanumeric sender IDs; blocking of unregistered IDs was reported as enforced from Q1 2025 |
| Process | Per-telco (Globe, Smart, DITO), each with its own documentation and approval; usually via an accredited aggregator |
| Lead time | **2–4 weeks**, commonly free of charge |
| Format | Max **11 alphanumeric characters**; **no more than 5 numeric characters**; `TEST`, `MESSAGE`, `SMS` and permutations disallowed |
| Documents | Letter of Intent / Letter of Authorization, sample messages, business registration |

**Schedule consequence:** sender-ID registration must start **weeks before**
Phase 5.4. It is a lead-time item, not a configuration step.

### 5.2 The two-way problem — *(superseded for MVP — resolved by the physical SIM)*

| Finding | Consequence |
| --- | --- |
| Alphanumeric sender IDs are **one-way only** — the handset has no number to reply to | A branded sender **cannot receive replies** |
| In the Philippines, long numbers are reported to support **inbound (MO) only**, not outbound | A receiving number cannot be the sending number |
| Short codes support two-way, but are reported as available to **local Philippine businesses only** | Viable, with cost and lead time unverified |
| Two-way virtual numbers exist (e.g. `22585-xxx` format), reverse-billed, ~48 h setup | The most promising inbound route found |

**This contradicts a design assumption.** `CLAUDE.md` §12.3 requires sticky
routing — replies returning through the sending channel. **In the Philippine
market that may be impossible**: branded outbound and inbound replies appear to
require different identities.

**Recommended resolution** (for the owner, not to be assumed):

1. Keep the registered alphanumeric sender ID for outbound — deliverability and
   trust depend on it.
2. Obtain one inbound-capable number (provider virtual number, short code, or a
   single registered SIM).
3. **State the reply number explicitly in message bodies** that invite a reply,
   rather than relying on the handset's reply function.
4. Amend §12.3 of the specification: sticky routing becomes "replies route to a
   stable, advertised inbound identity", not "the sending channel".

### 5.3 SIM registration — **LEGAL REQUIREMENT**

RA 11934 requires SIM registration prior to activation; unregistered SIMs are
deactivated. For a business entity, registration requires a **Certificate of
Registration** and a **Board Resolution designating an authorized
representative** (or an SPA for other juridical entities).

**Applies to every SIM the platform sends from or receives on** — including the
MVP Android gateway SIM. A channel that cannot be operated in compliance must
not be used (`CLAUDE.md` §12.4).

> **This is now the platform's most immediate compliance prerequisite.** The MVP
> transport is a physical SIM, so RA 11934 registration in the business's name —
> with Certificate of Registration and Board Resolution — is a hard gate before
> gate 5.4 opens. It is recorded per channel in
> `CommunicationChannels.sim_registration_status`.

### 5.4 Anti-spam and blocking risk — **PROVIDER REQUIREMENT**

| Finding | Implication |
| --- | --- |
| Carrier fair-use for consumer SIMs is roughly **500–2,000 SMS/day/SIM** | Hardware channels cannot carry primary outbound volume |
| Carriers flag SIMs sending excessive volume from one device/IMEI | Scaling by adding SIMs invites blocking |
| Hardware vendors market **IMEI rotation, SIM switching and IP rotation** to defeat carrier detection | **Prohibited. Our gateway app does not implement these capabilities at all** — the feature is absent, not merely unused (`ANDROID_GATEWAY_REQUIREMENTS.md` AG-15.5) |
| Android's own outgoing-SMS guard (~30 per 30 min; each multipart part counts) | **A device setting on hardware we own, not a carrier control.** Adjusting it is device configuration. **Carrier fair-use limits are separate and are never to be circumvented** |
| Telcos operate SMS firewalls and scam filtering | Content and volume patterns affect deliverability |

**The platform's position, stated plainly:** capacity problems are solved by
using a provider with legitimate throughput, never by evading detection. If
outbound volume exceeds what registered channels permit, that is a commercial
conversation with a provider — not an engineering problem to route around.

---

## 6. Platform controls mapped to requirements

Every control below already exists in the approved architecture. This table is
the traceability the reviewer will ask for.

| Requirement | Control | Where |
| --- | --- | --- |
| Consent recorded (C1, C6) | `Customers.consent_status`, `consent_source`, `consent_at` | Data model §4.1 |
| Promotional needs opt-in (C3) | `message_class` on every template; consent check in the send pipeline | Spec §7.3, §7.5 |
| Opt-out mechanism (O1) | Opt-out text in templates; inbound `OPT_OUT` intent | Spec §9.4 |
| Immediate suppression (O2, O5) | Deterministic rules first; suppression checked centrally; queued sends cancelled | Architecture §10 |
| Not reversible by AI (O4) | Tool broker forbids it; append-only audit | Spec §18.4 |
| Quiet hours (T1, T2) | Configurable window, default 21:00–07:00 Asia/Manila | Send pipeline |
| Frequency caps (T3, T4) | Central caps + `(order, category, state)` dedup | Spec §7.5 |
| Lawful basis per purpose (P1) | Message class + consent record + this document | — |
| Minimization (P2) | Ingest only fields with a defined use | Spec §13.3.4 |
| Retention (P3) | Per-dataset periods, audited job | Data model §7.2 |
| Subject rights (P4) | Locate/export/delete by identifier | Requirements DR-11 |
| Security (P9) | Gates, RBAC, masking, hashed tokens, HTTPS | Spec §19 |
| Audit (P10) | Immutable `AuditLogs` covering access | Data model §4.23 |
| Cross-border (P11) | Recorded with `D2` | Roadmap 1.2 |
| Processor agreements (P12) | Required before any aggregator/provider | This doc |
| Explainability (P13) | Additive risk model with reason codes | Strategy §4 |
| Sender ID (§5.1) | `CommunicationChannels.purpose`, registered sender | Data model §4.16 |
| SIM registration (§5.3) | `CommunicationChannels.sim_registration_status` | Data model §4.16 |
| No evasion (§5.4) | Router selects on health and headroom only; no "which number is unblocked" input | Architecture §10.2 |

---

## 7. Source register — to be completed

**Every row must be filled in by a person who has opened and read the official
text.** `Date checked` stays blank until then.

| # | Area | Instrument | Body | Official URL (surfaced, unopened) | Read? | Date checked | Reviewer |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | Data privacy | RA 10173 | NPC | `officialgazette.gov.ph/2012/08/15/republic-act-no-10173/` | ☐ | — | — |
| 2 | Data privacy IRR | IRR of RA 10173 | NPC | `elibrary.judiciary.gov.ph/thebookshelf/showdocs/2/70735` | ☐ | — | — |
| 3 | **SMS scope** | **NTC MC 03-03-2005** | NTC | `elibrary.judiciary.gov.ph/thebookshelf/showdocs/11/42711` | ☐ | — | — |
| 4 | SIM registration | RA 11934 | NTC/DICT | `officialgazette.gov.ph/2022/10/10/republic-act-no-11934/` | ☐ | — | — |
| 5 | SIM registration FAQ | NTC guidance | NTC NCR | `ncr.ntc.gov.ph/?page_id=9038` | ☐ | — | — |
| 6 | Consent guidance | NPC advisory opinions | NPC | `privacy.gov.ph` (e.g. AO 2020-041) | ☐ | — | — |
| 7 | Consumer protection | RA 7394 | DTI | Not researched | ☐ | — | — |
| 8 | E-commerce | RA 8792 / Internet Transactions Act | DTI | Not researched | ☐ | — | — |
| 9 | Breach notification period | RA 10173 + NPC circular | NPC | Not verified | ☐ | — | — |
| 10 | DPO / registration thresholds | NPC circulars | NPC | Not verified | ☐ | — | — |

---

## 8. Questions for the legal reviewer

Ordered by consequence. Question 1 determines the platform's entire messaging
model.

1. **Does NTC MC 03-03-2005 apply to transactional order and delivery messages
   sent to a customer who placed an order** — or are these outside its scope as
   contract performance rather than commercial/promotional broadcast? (§3.1)
2. **Is RA 10173 §12(b) — necessity for contract fulfilment — a valid basis for
   these messages without separate marketing consent?** (§2.1)
3. **May transactional delivery messages continue after a customer opts out of
   marketing**, where a COD parcel is already in transit and the customer needs
   delivery contact? (O7)
4. **May the suppression list be retained indefinitely**, notwithstanding data
   minimization, since honouring an opt-out permanently requires remembering it
   permanently? (O6)
5. **Do quiet hours (21:00–07:00) bind transactional messages**, and may a
   delivery-critical message ever be exempt? (T1, T5)
6. **What are the breach notification obligations and timelines?** (P5)
7. **Does this business require a registered DPO and NPC system registration?**
   (P6, P7)
8. **Do the order form's terms constitute valid consent**, and for which
   purposes? (C7)
9. **What agreements are required with an SMS provider and any tracking
   aggregator as data processors**, and does hosting outside the Philippines
   trigger cross-border transfer obligations? (P11, P12)
10. **Does the customer have a right to an explanation of an automated risk
    score**, and if so in what form? (P13)
11. **Are there content requirements for transactional SMS** — mandatory sender
    identification, business identity, or specific disclosures?
12. **What record-keeping periods apply to COD transaction records**, which set
    the floor for order data retention?
