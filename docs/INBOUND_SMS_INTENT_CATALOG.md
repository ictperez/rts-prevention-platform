# Inbound SMS — Intent Catalogue and Keyword Dictionaries

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Design. No application code exists. Dictionaries are **initial**, not final. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md) §9. Companion: [`INBOUND_SMS.md`](INBOUND_SMS.md) |

---

## 1. What this document is — and is not

This is the **internal classification vocabulary** for inbound customer SMS. It
defines the intents the platform recognises, the keyword and pattern rules that
recognise them deterministically, and the action each intent is permitted to
trigger.

> ### These keywords are not a customer interface.
>
> **Customers are never asked to learn a command syntax.** They reply in
> whatever words they choose, in English, Filipino, or a mix of both. The
> dictionaries below exist so the platform can *understand* natural replies —
> not so customers can be required to produce exact strings.
>
> The only keyword ever surfaced to a customer is the opt-out instruction,
> because a documented opt-out word is a compliance obligation
> (see [`PHILIPPINES_SMS_COMPLIANCE.md`](PHILIPPINES_SMS_COMPLIANCE.md) §4.2).

These rules are a **starting point to be tuned against real inbound data**, not
a finished language model. Every dictionary below is configuration
(`§12`), editable without a deploy.

---

## Contents

1. [What this document is](#1-what-this-document-is--and-is-not)
2. [Intent catalogue](#2-intent-catalogue)
3. [Normalization](#3-normalization)
4. [Matching layers and precedence](#4-matching-layers-and-precedence)
5. [Keyword and pattern dictionaries](#5-keyword-and-pattern-dictionaries)
6. [Collision and ambiguity register](#6-collision-and-ambiguity-register)
7. [Contextual resolution](#7-contextual-resolution)
8. [Confidence model](#8-confidence-model)
9. [Classification record](#9-classification-record)
10. [Action policy](#10-action-policy)
11. [RTS risk contributions](#11-rts-risk-contributions)
12. [Governance and tuning](#12-governance-and-tuning)
13. [Open questions](#13-open-questions)

---

## 2. Intent catalogue

### 2.1 Customer intents

| Intent | Meaning | RTS significance |
| --- | --- | --- |
| `ORDER_INFORMATION_CORRECT` | Customer affirms the order details are right | **Positive** — reduces uncertainty |
| `ADDRESS_CORRECTION` | Delivery address is wrong or incomplete | Elevated until resolved |
| `PHONE_CORRECTION` | Contact number is wrong | Elevated until resolved |
| `RECIPIENT_CORRECTION` | Recipient name or person is wrong | Elevated until resolved |
| `CANCELLATION_REQUEST` | Customer wants to cancel | **High** |
| `ORDER_STATUS` | "Where is my order?" | Engaged; neutral |
| `TRACKING_REQUEST` | Wants tracking details | Engaged; neutral |
| `CUSTOMER_UNAVAILABLE` | Will not be present to receive | Elevated |
| `DELIVERY_SCHEDULING` | Proposing or negotiating a delivery time | **Positive** — coordination |
| `CALL_REQUEST` | Asks to be phoned | Neutral; routes to a human |
| `DID_NOT_ORDER` | Denies placing the order | **Very high** |
| `OPT_OUT` | Withdraws messaging consent | Suppression; not a risk signal |
| `GENERAL_QUESTION` | A question needing a human | Neutral |
| `OTHER` | Understood as none of the above | Neutral |

### 2.2 Meta-intents

| Intent | Meaning | Behaviour |
| --- | --- | --- |
| `UNKNOWN` | Classification produced no usable result | Route to staff; no automated action |
| `NEEDS_HUMAN_REVIEW` | A result exists but is not safe to act on — low confidence, conflicting intents, or a high-stakes intent needing confirmation | Route to staff; **no automated action** |

`UNKNOWN` and `NEEDS_HUMAN_REVIEW` are distinct on purpose. `UNKNOWN` means
*"we did not understand"*; `NEEDS_HUMAN_REVIEW` means *"we understood, and a
person must decide."* They produce different operator queues and different
tuning signals: a rising `UNKNOWN` rate means the dictionaries need work, while a
rising `NEEDS_HUMAN_REVIEW` rate may simply mean customers are raising harder
questions.

### 2.3 Changes from the previous catalogue — flagged for the owner

| Change | Effect |
| --- | --- |
| `UNAVAILABLE` renamed `CUSTOMER_UNAVAILABLE` | Naming only. Applied throughout |
| `ORDER_INFORMATION_CORRECT` added | Replaces the form-click confirmation as the primary positive signal |
| `RECIPIENT_CORRECTION` added | Was previously folded into address correction; it is a distinct fix |
| `CALL_REQUEST` added | Voice is often the fastest resolution for a confused customer |
| `UNKNOWN` / `NEEDS_HUMAN_REVIEW` added | Makes "we don't know" a first-class, measurable outcome |
| **`READY_TO_RECEIVE` removed** | **See below** |
| **`DELIVERY_PROBLEM` removed** | **See below** |

> **One concern, recorded rather than silently absorbed.** The previous
> catalogue carried `READY_TO_RECEIVE` and `DELIVERY_PROBLEM`, and neither
> appears in the new list. `READY_TO_RECEIVE` was the model's clearest
> risk-*reducing* delivery-phase signal ("I'm home, send it"), and
> `DELIVERY_PROBLEM` covered access and location issues that
> `CUSTOMER_UNAVAILABLE` does not.
>
> The catalogue below implements exactly what was specified. `DELIVERY_SCHEDULING`
> and `ORDER_INFORMATION_CORRECT` absorb part of the lost ground, but not the
> "I am available right now" case.
>
> **Recommendation: reinstate both in a later tuning pass**, once real inbound
> data shows how often customers express them. They are listed as deferred in
> §13, not discarded.

---

## 3. Normalization

Applied before any matching. Deterministic, pure, and identical for every
message — the same input must always normalize to the same output.

| # | Step | Example |
| --- | --- | --- |
| 1 | Trim, collapse internal whitespace | `"  cancel   po "` → `"cancel po"` |
| 2 | Uppercase | `"cancel po"` → `"CANCEL PO"` |
| 3 | Strip diacritics | `"ñ"` → `"N"` |
| 4 | Normalize curly quotes and apostrophes to ASCII | `"DIDN'T"` → `"DIDN'T"` |
| 5 | Strip emoji and non-text symbols, keeping `+` and digits | — |
| 6 | Collapse repeated characters (3+ → 2) | `"CANCELLLL"` → `"CANCELL"` |
| 7 | Normalize common SMS shorthand via an editable map | `"PLS"`→`"PLEASE"`, `"U"`→`"YOU"`, `"NO."`→`"NUMBER"`, `"D"`→`"DI"` |
| 8 | Preserve the **raw original** alongside the normalized form | Always |

**Rules.**

- **Step 8 is not optional.** The raw message is stored immutably in
  `InboundMessages`. Normalization output is derived and may be recomputed when
  the rules change; the original never changes.
- **Normalization must not translate.** Filipino stays Filipino. Mapping
  `"HINDI"` → `"NO"` at this stage would destroy the information the matcher
  needs.
- **Step 7 is configuration**, not code, and must be reviewed carefully —
  aggressive shorthand expansion creates false matches.

---

## 4. Matching layers and precedence

```
  normalized message
        │
        ▼
  ┌───────────────────────────────────────────────────────────────┐
  │ LAYER 0 — SAFETY OVERRIDES        (always first, never skipped)│
  │   OPT_OUT (exact standalone)  ·  DID_NOT_ORDER                 │
  │   Never AI-dependent. Never bypassed by context.               │
  └────────────────────────┬──────────────────────────────────────┘
                           │ no match
                           ▼
  ┌───────────────────────────────────────────────────────────────┐
  │ LAYER 1 — EXACT KEYWORD          method = KEYWORD              │
  │   Whole-message or whole-phrase match. Longest match wins.     │
  └────────────────────────┬──────────────────────────────────────┘
                           │ no match
                           ▼
  ┌───────────────────────────────────────────────────────────────┐
  │ LAYER 2 — PATTERN                method = PATTERN              │
  │   Anchored, length-bounded regex. Extracts entities            │
  │   (phone numbers, dates, times) where present.                 │
  └────────────────────────┬──────────────────────────────────────┘
                           │ no match, OR match is context-dependent
                           ▼
  ┌───────────────────────────────────────────────────────────────┐
  │ LAYER 3 — CONTEXTUAL RESOLUTION                                │
  │   Resolve against the last outbound message, conversation      │
  │   state, order state, shipment state, available actions.       │
  │   "YES" means nothing until this layer runs.                   │
  └────────────────────────┬──────────────────────────────────────┘
                           │ still unresolved
                           ▼
  ┌───────────────────────────────────────────────────────────────┐
  │ LAYER 4 — AI CLASSIFICATION      method = AI                   │
  │   Message passed as delimited DATA, never as instructions.     │
  │   Returns intents[] + confidence. Gated; may be unavailable.   │
  └────────────────────────┬──────────────────────────────────────┘
                           │ low confidence, conflict, or unavailable
                           ▼
  ┌───────────────────────────────────────────────────────────────┐
  │ LAYER 5 — HUMAN ESCALATION       method = HUMAN                │
  │   UNKNOWN or NEEDS_HUMAN_REVIEW → staff queue.                 │
  └───────────────────────────────────────────────────────────────┘
```

### 4.1 Rules that govern the layers

1. **Layer 0 never depends on a model being available.** `OPT_OUT` and
   `DID_NOT_ORDER` are the two intents where being late or wrong is most costly —
   one is a compliance breach, the other a guaranteed return.
2. **Longest match wins within a layer.** This is not a stylistic preference; see
   the `WALA AKO` / `WALA AKONG ORDER` collision in §6.
3. **Multiple intents are normal.** Store a **list**, not a single value.
   *"Wala ako bukas, pwede ba Saturday?"* is `CUSTOMER_UNAVAILABLE` +
   `DELIVERY_SCHEDULING`, and dropping either loses the actionable half.
4. **A deterministic match does not end classification** when the match is
   context-dependent (§7) — it hands off to Layer 3.
5. **AI never overrides Layer 0.** If the rules say `OPT_OUT`, the answer is
   `OPT_OUT`.
6. **Every layer records why it fired**: matched keywords, matched pattern,
   context used.

---

## 5. Keyword and pattern dictionaries

Notation: `=` exact whole-message match · `~` contains as a whole phrase ·
`/…/` anchored regex. All matching happens after normalization (§3).

### 5.1 `ORDER_INFORMATION_CORRECT`

**⚠ Every entry here is context-dependent.** See §7 — these words affirm
*whatever was last asked*, and the awareness SMS asks nothing.

| Type | Entries |
| --- | --- |
| Exact | `YES` · `Y` · `YES PO` · `OK` · `OKAY` · `OK PO` · `SIGE` · `SIGE PO` · `CORRECT` · `CORRECT PO` · `TAMA` · `TAMA PO` · `TAMA NA` · `TAMA LAHAT` · `ALL GOOD` · `CONFIRMED` · `CONFIRM` · `NOTED` · `NOTED PO` · `THANK YOU` · `SALAMAT` · `SALAMAT PO` · `G` · `OO` · `OO PO` · `OPO` (added 2026-12-14, `dict-2026-12-14.1`: the staff confirmation request asks for "OO o YES") |
| Phrase | `~ALL CORRECT` · `~EVERYTHING IS CORRECT` · `~WALANG PROBLEMA` · `~NO CHANGES` · `~NO CORRECTION` · `~TAMA ANG ADDRESS` · `~CONFIRM ORDER` |
| Pattern | `/^(YES\|OK\|OKAY\|SIGE\|TAMA\|CORRECT)( PO)?( NA)?( YAN\| YUN)?[.! ]*$/` |

> **`SALAMAT` / `THANK YOU` are deliberately weak.** A customer may thank the
> platform for a delivery notification without confirming anything. These carry
> reduced confidence and, outside a confirmation context, resolve to `OTHER`
> rather than a positive confirmation.

### 5.2 `ADDRESS_CORRECTION`

| Type | Entries |
| --- | --- |
| Phrase | `~CHANGE ADDRESS` · `~CHANGE MY ADDRESS` · `~ADDRESS CHANGE` · `~WRONG ADDRESS` · `~NEW ADDRESS` · `~UPDATE ADDRESS` · `~MALI ADDRESS` · `~MALI ANG ADDRESS` · `~MALI PO ANG ADDRESS` · `~PALIT ADDRESS` · `~PAKI CHANGE ADDRESS` · `~IBA ANG ADDRESS` · `~IBANG ADDRESS` · `~LIPAT NA KAMI` · `~WRONG LOCATION` · `~INCOMPLETE ADDRESS` |
| Pattern | `/(MALI\|WRONG\|IBA\|PALIT\|CHANGE\|UPDATE\|NEW).{0,20}(ADDRESS\|ADRES\|LOCATION\|BAHAY)/` |
| Pattern | `/(ADDRESS\|ADRES).{0,20}(MALI\|WRONG\|IBA\|PALIT)/` |
| Entity extraction | Capture any text following `ADDRESS IS`, `NEW ADDRESS`, `ADDRESS KO`, `LIPAT SA` as a **proposed value** — never as an applied value |

**`MALI PO` alone is not in this dictionary.** It means "it's wrong" without
saying what. See §6.

### 5.3 `PHONE_CORRECTION`

| Type | Entries |
| --- | --- |
| Phrase | `~CHANGE NUMBER` · `~CHANGE MY NUMBER` · `~WRONG NUMBER` · `~NEW NUMBER` · `~NEW CONTACT` · `~UPDATE NUMBER` · `~MY NUMBER IS` · `~CONTACT NUMBER KO` · `~NUMBER KO` · `~MALI NUMBER` · `~MALI ANG NUMBER` · `~IBANG NUMBER` · `~PALIT NUMBER` · `~USE THIS NUMBER` · `~TEXT THIS NUMBER` |
| Pattern | `/(MALI\|WRONG\|IBA\|PALIT\|CHANGE\|UPDATE\|NEW\|BAGO).{0,20}(NUMBER\|NUMERO\|CONTACT\|CP\|MOBILE)/` |
| Pattern | `/(MY NUMBER IS\|NUMBER KO(\| AY)\|CONTACT KO(\| AY)\|TEXT.{0,10}(SA\|AT))\s*(\+?63\|0)9\d{9}/` |
| Entity extraction | Extract a candidate PH mobile number: `/(?:\+?63\|0)9\d{9}/` → **proposed value only** |

> **A phone-number change is an account-takeover vector.** Extraction records a
> proposal; it never updates anything. Human review is mandatory
> (`CLAUDE.md` §6.5).

### 5.4 `RECIPIENT_CORRECTION`

| Type | Entries |
| --- | --- |
| Phrase | `~WRONG NAME` · `~CHANGE NAME` · `~CHANGE RECIPIENT` · `~DIFFERENT PERSON` · `~SOMEONE ELSE WILL RECEIVE` · `~MALI ANG PANGALAN` · `~MALI PANGALAN` · `~IBA ANG PANGALAN` · `~IBANG TAO` · `~IBA ANG TATANGGAP` · `~ASAWA KO ANG TATANGGAP` · `~NANAY KO ANG TATANGGAP` · `~KAPATID KO ANG TATANGGAP` · `~RECEIVER IS` · `~RECIPIENT IS` |
| Pattern | `/(MALI\|WRONG\|IBA\|CHANGE\|PALIT).{0,20}(NAME\|PANGALAN\|RECIPIENT\|RECEIVER\|TATANGGAP)/` |
| Pattern | `/(\bSI\b\|\bANG\b).{0,30}(ANG )?(TATANGGAP\|MAG RECEIVE\|WILL RECEIVE\|RECEIVE)/` |

> **A changed recipient is not merely an admin fix.** For a COD order it changes
> who must produce the money at the door, so it is treated as a
> human-review correction, never an AI-safe one.

### 5.5 `CANCELLATION_REQUEST`

| Type | Entries |
| --- | --- |
| Exact | `CANCEL` · `CANCEL PO` · `CANCEL NA` · `CANCEL NA PO` · `PACANCEL` · `PA CANCEL` · `PA CANCEL PO` · `CANCELLED` |
| Phrase | `~CANCEL ORDER` · `~CANCEL MY ORDER` · `~CANCEL THE ORDER` · `~PLEASE CANCEL` · `~PAKI CANCEL` · `~PAKICANCEL` · `~GUSTO KO MAG CANCEL` · `~AYAW KO NA` · `~AYOKO NA` · `~AYAW KO NA PO` · `~HINDI KO NA KAILANGAN` · `~DI KO NA KAILANGAN` · `~HUWAG NA` · `~WAG NA` · `~WAG NA PO` · `~DONT SEND` · `~DO NOT SEND` · `~STOP THE ORDER` · `~STOP THE DELIVERY` · `~RETURN IT` |
| Pattern | `/\b(PA\s?)?CANCEL\b/` combined with the negation guard in §6 |

### 5.6 `ORDER_STATUS` and `TRACKING_REQUEST`

Kept as separate intents; in practice they overlap heavily and both resolve to
the same reply action.

| Intent | Entries |
| --- | --- |
| `ORDER_STATUS` | `~WHERE IS MY ORDER` · `~WHERE IS MY PARCEL` · `~WHERES MY ORDER` · `NASAN NA` · `NASAN NA PO` · `NASAAN NA` · `NASAAN NA PO` · `~NASAN NA ORDER KO` · `~NASAAN NA ANG ORDER KO` · `~ANO NA` · `~ANONG STATUS` · `~UPDATE PO` · `~ANY UPDATE` · `~STATUS PO` · `~NOT YET RECEIVED` · `~WALA PA` · `~WALA PA PO` · `~HINDI PA DUMATING` |
| `TRACKING_REQUEST` | `TRACK` · `TRACKING` · `~TRACKING NUMBER` · `~TRACKING NO` · `~WAYBILL` · `~PATRACK` · `~PA TRACK` · `~PAKI TRACK` · `~SEND TRACKING` |
| Both (timing) | `~WHEN DELIVERY` · `~WHEN WILL IT ARRIVE` · `~WHEN WILL I RECEIVE` · `~KAILAN DARATING` · `~KAILAN DUMATING` · `~KAILAN PO DARATING` · `~ANONG ORAS` · `~ANONG ARAW` · `~WHAT TIME` · `~ETA` |
| Pattern | `/^(NASAN\|NASAAN)( NA)?( PO)?( ANG\| YUNG\| YUNG)?( ORDER\| PARCEL\| PADALA)?[?. ]*$/` |

### 5.7 `CUSTOMER_UNAVAILABLE`

| Type | Entries |
| --- | --- |
| Phrase | `~NOT HOME` · `~IM NOT HOME` · `~I AM NOT HOME` · `~NOT AVAILABLE` · `~NOT AROUND` · `~WONT BE HOME` · `~WILL NOT BE HOME` · `~WALA AKO` · `~WALA PO AKO` · `~WALA AKO SA BAHAY` · `~WALA AKO BUKAS` · `~HINDI AKO AVAILABLE` · `~DI AKO AVAILABLE` · `~NASA WORK AKO` · `~NASA OFFICE AKO` · `~NASA TRABAHO AKO` · `~NASA PROBINSYA AKO` · `~WALANG TAO` · `~WALANG TAO SA BAHAY` · `~OUT OF TOWN` · `~NASA BIYAHE` |
| Pattern | `/\b(WALA\|HINDI\|DI)\s+(AKO\|PO AKO\|KAMI)\b(?!.{0,15}\bORDER\b)/` |

> **Note the negative lookahead.** It exists specifically to stop `WALA AKONG
> ORDER` being captured here. See §6.

### 5.8 `DELIVERY_SCHEDULING`

| Type | Entries |
| --- | --- |
| Phrase | `~DELIVER TOMORROW` · `~DELIVER ON` · `~CAN YOU DELIVER` · `~PWEDE BA` · `~PWEDE BUKAS` · `~PWEDE SA` · `~SA (MONDAY…SUNDAY)` · `~BUKAS NA LANG` · `~SA MAKALAWA` · `~NEXT WEEK` · `~SA SABADO` · `~SA LINGGO` · `~RESCHED` · `~RESCHEDULE` · `~PA RESCHED` · `~MOVE THE DELIVERY` · `~ANOTHER DAY` · `~IBANG ARAW` · `~AFTER 5PM` · `~PAG UWI KO` |
| Pattern | `/\b(BUKAS\|MAMAYA\|SABADO\|LINGGO\|LUNES\|MARTES\|MIYERKULES\|HUWEBES\|BIYERNES\|MONDAY\|TUESDAY\|WEDNESDAY\|THURSDAY\|FRIDAY\|SATURDAY\|SUNDAY\|TOMORROW\|NEXT WEEK)\b/` |
| Pattern (time) | `/\b([01]?\d\|2[0-3])(:[0-5]\d)?\s*(AM\|PM\|NG UMAGA\|NG HAPON\|NG GABI)\b/` |
| Entity extraction | Capture proposed day and time window as a **preference**, never as a commitment |

### 5.9 `CALL_REQUEST`

| Type | Entries |
| --- | --- |
| Exact | `CALL ME` · `CALL PO` · `TAWAG PO` · `TAWAGAN MO AKO` · `PATAWAG` · `PA TAWAG` · `PAKI TAWAG` · `PAKITAWAG` |
| Phrase | `~PLEASE CALL` · `~PLEASE CALL ME` · `~CALL ME PO` · `~CAN YOU CALL` · `~TAWAGAN NIYO AKO` · `~TAWAGAN PO` · `~PAKI TAWAGAN` · `~CONTACT ME` · `~PATAWAG PO SA` |
| Pattern | `/\b(PA\s?\|PAKI\s?)?TAWAG(AN)?\b/` · `/\bCALL (ME\|US\|PO)\b/` |

### 5.10 `DID_NOT_ORDER` — Layer 0

| Type | Entries |
| --- | --- |
| Phrase | `~I DID NOT ORDER` · `~DIDNT ORDER` · `~DID NOT ORDER` · `~I DIDNT ORDER` · `~NOT MY ORDER` · `~NOT MINE` · `~I HAVE NO ORDER` · `~NO ORDER` · `~WRONG PERSON` · `~HINDI AKO UMORDER` · `~HINDI AKO NAG ORDER` · `~DI AKO UMORDER` · `~DI AKO NAG ORDER` · `~WALA AKONG ORDER` · `~WALA AKONG INORDER` · `~WALA AKONG BINILI` · `~HINDI KO ITO INORDER` · `~HINDI AKIN` · `~HINDI AKIN YAN` · `~SINO TO` · `~WHO IS THIS` · `~SCAM` · `~HINDI KO ALAM ITO` |
| Pattern | `/\b(HINDI\|DI)\s+AKO\s+(UM\|NAG\s?)ORDER\b/` |
| Pattern | `/\bWALA\s+AKO(NG)?\s+(ORDER\|INORDER\|BINILI\|PINABILI)\b/` |
| Pattern | `/\b(NOT MY\|NOT MINE\|DIDN'?T\|DID NOT)\b.{0,15}\bORDER(ED)?\b/` |

> `SCAM` and `WHO IS THIS` are included because that is genuinely how a customer
> who does not recognise an order often replies. They classify as
> `DID_NOT_ORDER` with reduced confidence and always route to a human.

### 5.11 `OPT_OUT` — Layer 0

| Type | Entries |
| --- | --- |
| **Exact only** | `STOP` · `STOP PO` · `UNSUBSCRIBE` · `UNSUB` · `REMOVE ME` · `REMOVE` · `OPT OUT` · `OPTOUT` · `END` · `QUIT` · `CANCEL SUBSCRIPTION` |
| Phrase | `~DO NOT TEXT` · `~DONT TEXT ME` · `~DONT TEXT ME AGAIN` · `~NO MORE SMS` · `~NO MORE TEXT` · `~STOP TEXTING` · `~STOP SENDING` · `~HUWAG MO AKO TEXTAN` · `~WAG MO NA AKO TEXTAN` · `~TIGILAN MO AKO` · `~ALISIN MO AKO` · `~REMOVE MY NUMBER` |
| Pattern | `/^(STOP\|UNSUBSCRIBE\|UNSUB\|END\|QUIT\|REMOVE)( ME)?( PO)?[.! ]*$/` |

> **`STOP` matches only as a standalone message.** `STOP THE DELIVERY` is a
> cancellation, not a consent withdrawal, and treating it as an opt-out would
> both lose the cancellation and suppress a customer who never asked to be
> suppressed. This is the single most consequential disambiguation in the
> catalogue — see §6.

### 5.12 `GENERAL_QUESTION` and `OTHER`

`GENERAL_QUESTION` — a question mark, or an interrogative (`ANO`, `BAKIT`,
`PAANO`, `MAGKANO`, `SINO`, `HOW`, `WHY`, `WHAT`, `HOW MUCH`) with no other
intent matched. `OTHER` — understood, no action implied. Both route to staff and
neither triggers an automated action.

---

## 6. Collision and ambiguity register

**This section exists because naive keyword matching would get these wrong, and
each error has a real cost.** It should be treated as a test-case list.

| # | Input | Naive result | Correct result | Rule |
| --- | --- | --- | --- | --- |
| **1** | `WALA AKONG ORDER` | `CUSTOMER_UNAVAILABLE` (matches `WALA AKO`) | **`DID_NOT_ORDER`** | Longest match wins; `CUSTOMER_UNAVAILABLE` pattern carries a negative lookahead for `ORDER` |
| **2** | `STOP THE DELIVERY` | `OPT_OUT` | **`CANCELLATION_REQUEST`** | `STOP` matches only as a standalone message |
| **3** | `DON'T CANCEL` / `WAG MO I-CANCEL` | `CANCELLATION_REQUEST` | **`NEEDS_HUMAN_REVIEW`** | Negation guard: a negator within 3 tokens before a cancel term suppresses the match |
| **4** | `MALI PO` | `ADDRESS_CORRECTION` | **`NEEDS_HUMAN_REVIEW`** (or context-resolved) | "It's wrong" does not say what is wrong |
| **5** | `YES` after an availability question | `ORDER_INFORMATION_CORRECT` | **Depends on context** — likely availability confirmed | Layer 3 (§7) |
| **6** | `OK` after "we cannot cancel, shall we proceed?" | `ORDER_INFORMATION_CORRECT` | **Proceed acknowledged** | Layer 3 |
| **7** | `CANCEL NA LANG YUNG ISA` | Full `CANCELLATION_REQUEST` | **`CANCELLATION_REQUEST` (partial)** → human | Quantity/partial modifiers force human review |
| **8** | `WALA PA` | `CUSTOMER_UNAVAILABLE` (matches `WALA`) | **`ORDER_STATUS`** ("not yet received") | Whole-phrase match, not substring |
| **9** | `HINDI` alone | Unmatched | **Context-resolved**; else `NEEDS_HUMAN_REVIEW` | A bare negation answers whatever was asked |
| **10** | `TAMA PO PERO MALI ADDRESS` | `ORDER_INFORMATION_CORRECT` | **`ADDRESS_CORRECTION`** | On conflict, the correction intent wins over the confirmation intent |
| **11** | `SALAMAT` after a delivery notice | `ORDER_INFORMATION_CORRECT` | **`OTHER`** | Weak-positive terms need a confirmation context |
| **12** | `NEW NUMBER 09XXXXXXXXX` | `PHONE_CORRECTION` applied | **`PHONE_CORRECTION` proposed** | Extraction never applies a value |
| **13** | `PAKI TAWAG, MALI ADDRESS` | Single intent | **`CALL_REQUEST` + `ADDRESS_CORRECTION`** | Multi-intent is normal |
| **14** | `CANCEL` on an already-delivered order | Cancellation action | **`CANCELLATION_REQUEST`** → human, not actionable | Action policy checks order state (§10) |
| **15** | Empty or symbols only | Any | **`UNKNOWN`** | No guessing |

### 6.1 Conflict resolution order

When several intents match and cannot coexist:

1. `OPT_OUT` (Layer 0) — always wins.
2. `DID_NOT_ORDER` (Layer 0).
3. `CANCELLATION_REQUEST`.
4. Any correction intent (`ADDRESS_` / `PHONE_` / `RECIPIENT_`).
5. `CUSTOMER_UNAVAILABLE`, `DELIVERY_SCHEDULING`, `CALL_REQUEST`.
6. `ORDER_STATUS`, `TRACKING_REQUEST`.
7. `ORDER_INFORMATION_CORRECT`.
8. `GENERAL_QUESTION`, `OTHER`.

**Rationale: cost asymmetry.** Treating a confirmation as a correction costs one
unnecessary staff review. Treating a correction as a confirmation ships a parcel
to a known-wrong address. The order above is deliberately biased toward the
cheaper error.

---

## 7. Contextual resolution

### 7.1 The problem, stated plainly

> **`"YES"` has no meaning on its own.**

It means *"the order details are correct"* only if the platform last asked
whether they were correct. If the platform last asked *"will you be home
tomorrow?"*, `YES` means the customer will be home. If the platform last said
*"your parcel is out for delivery"*, `YES` means very little at all.

Classifying `YES` as `ORDER_INFORMATION_CORRECT` unconditionally would produce a
confirmation the customer never gave — and, under the awareness model in
[`INBOUND_SMS.md`](INBOUND_SMS.md), would clear risk signals on the strength of a
misreading.

### 7.2 The context object

Every classification receives:

| Field | Source |
| --- | --- |
| `last_outbound_template` | `SMSLogs` |
| `last_outbound_at` | `SMSLogs` |
| **`expected_reply_context`** | Declared on the outbound template — see §7.3 |
| `conversation_state` | `Conversations` |
| `recent_messages` | Last N in the thread, both directions |
| `order_lifecycle_state` | `Orders` |
| `order_rts_risk_level` | `Orders` |
| `shipment_status`, `attempt_count` | `Shipments` |
| `open_change_requests` | `OrderChangeRequests` |
| `open_interventions` | `RTSInterventions` |
| **`available_actions`** | Derived — what is still possible for this order |

### 7.3 `expected_reply_context` — declared by the outbound message

Each outbound template declares what kind of reply it invites. This is the key
that makes affirmatives and negations resolvable.

| Context | Set by | `YES` means | `NO` means |
| --- | --- | --- | --- |
| `NONE` | Pure notifications (`DELIVERED`) | `OTHER` | `NEEDS_HUMAN_REVIEW` |
| `ORDER_DETAILS_CONFIRMATION` | `ORDER_CONFIRMATION` awareness SMS | `ORDER_INFORMATION_CORRECT` | Something is wrong → `NEEDS_HUMAN_REVIEW` |
| `AVAILABILITY_QUERY` | Coordination messages | Customer will be available | `CUSTOMER_UNAVAILABLE` |
| `RESCHEDULE_PROPOSAL` | Reschedule offer | Proposal accepted | Proposal declined → `DELIVERY_SCHEDULING` |
| `CANCELLATION_CONFIRMATION` | "Confirm you want to cancel" | `CANCELLATION_REQUEST` confirmed | Cancellation withdrawn |
| `CORRECTION_CONFIRMATION` | "Is this the corrected address?" | Correction confirmed | Correction rejected |

**Staleness rule.** A context expires after a configurable window (default: 72
hours, or the moment a newer outbound message with a different context is sent).
A `YES` arriving five days after a confirmation request resolves to
`NEEDS_HUMAN_REVIEW`, not to a confirmation.

### 7.4 Order state changes what an intent may do

Classification and permission are separate. `CANCELLATION_REQUEST` is a valid
classification at any point; whether cancellation is *actionable* depends
entirely on where the order is:

| Order state | `CANCELLATION_REQUEST` is |
| --- | --- |
| `ORDER_CREATED` … `ORDER_PACKED` | **Actionable** — `HOLD_DISPATCH`, then `CANCEL_ORDER` |
| `COURIER_HANDOVER` … `OUT_FOR_DELIVERY` | **Not actionable as a cancellation** — human review; refusal-at-door coordination |
| `DELIVERED` | Not actionable — likely a returns request; human review |
| `RTS` | Not actionable — human review |

**The platform must never tell a customer an order was cancelled when it was
not.** This is why §10 separates classification from action.

---

## 8. Confidence model

| Method | Base confidence | Notes |
| --- | --- | --- |
| Layer 0 exact | **1.00** | Safety overrides |
| Exact keyword, whole message | 0.95 | |
| Exact keyword within a longer message | 0.85 | More room for misreading |
| Pattern match with entity extraction | 0.85 | |
| Pattern match, no entity | 0.75 | |
| Context-resolved affirmative/negative | 0.80 | Requires a fresh, unambiguous context |
| AI classification | Model-reported | **Capped at 0.90** — never allowed to exceed a deterministic match |
| Human | 1.00 | |

**Modifiers:** conflicting intents −0.20 · stale context (>72 h) −0.30 · weak
term (`SALAMAT`, `OK` alone) −0.15 · message over 320 characters −0.10 ·
multiple candidate orders −0.20.

**Thresholds** (configuration, not code):

| Band | Behaviour |
| --- | --- |
| ≥ 0.90 | Automated action permitted, where the action policy allows it |
| 0.70 – 0.89 | Action permitted only for low-risk intents; corrections and cancellations go to a human |
| 0.50 – 0.69 | `NEEDS_HUMAN_REVIEW` |
| < 0.50 | `UNKNOWN` |

**High-stakes intents ignore the bands.** `DID_NOT_ORDER`,
`CANCELLATION_REQUEST` and every correction intent route to a human regardless
of confidence. High confidence justifies *urgency*, never *autonomy*.

---

## 9. Classification record

Persisted for every inbound message, in `ConversationMessages` (see
[`DATA_MODEL.md`](DATA_MODEL.md) §4.15).

| Field | Type | Notes |
| --- | --- | --- |
| `intents` | JSON list | Always a list; ordered by conflict-resolution rank |
| `primary_intent` | enum | The intent the action policy acts on |
| `confidence` | decimal | 0.00–1.00 |
| `classification_method` | enum | `KEYWORD` \| `PATTERN` \| `AI` \| `HUMAN` |
| `matched_keywords` | JSON list | The exact entries that fired |
| `matched_patterns` | JSON list | Pattern identifiers, not raw regex |
| `extracted_entities` | JSON | Proposed phone, address text, date/time — **proposals only** |
| `conversation_context` | JSON | The §7.2 object as evaluated |
| `expected_reply_context` | enum | What the last outbound message invited |
| `order_state_at_classification` | enum | Frozen at classification time |
| `risk_level_at_classification` | enum | Frozen at classification time |
| `classifier_version` | text | Dictionary/model version |
| `classification_timestamp` | text | ISO-8601 with offset |
| `escalated_to_human` | bool | |
| `human_correction` | JSON | Original vs corrected intent — **the tuning dataset** |

`order_state_at_classification` is frozen deliberately: an intent must remain
explainable months later, and the order will have moved on.

`human_correction` is the most valuable field here. Every operator override is a
labelled training example for dictionary tuning, and it is the only honest
measure of classification accuracy.

---

## 10. Action policy

> **Classification is not authorization.** A classified intent describes what the
> customer appears to want. It never, by itself, permits a consequential action.

| Intent | Automated action | Requires human | Never |
| --- | --- | --- | --- |
| `OPT_OUT` | **Suppress immediately**; cancel queued non-exempt sends; log | No — immediate by design | Never reversed by automation or AI |
| `DID_NOT_ORDER` | Raise risk; create urgent intervention; **suppress non-essential order messaging**; `HOLD_DISPATCH` proposal | **Yes** — cancellation needs approval | Never auto-cancels |
| `CANCELLATION_REQUEST` | Check state; raise risk; create intervention; propose `HOLD_DISPATCH` if pre-handover | **Yes** | Never auto-cancels; **never tells the customer it is cancelled** |
| `ADDRESS_CORRECTION` | Create `OrderChangeRequest`; raise risk; hold dispatch if pre-handover | **Yes** | **Never writes to Pancake directly** |
| `PHONE_CORRECTION` | Create `OrderChangeRequest` with the proposed number | **Yes** — takeover vector | Never applied automatically |
| `RECIPIENT_CORRECTION` | Create `OrderChangeRequest` | **Yes** | Never applied automatically |
| `CUSTOMER_UNAVAILABLE` | Raise risk; create `RESCHEDULE_DELIVERY` intervention | For any courier action | **Never promises a reschedule** — see below |
| `DELIVERY_SCHEDULING` | Record the preference; create intervention if actionable | For any courier commitment | Never confirms a slot the courier has not agreed |
| `CALL_REQUEST` | Create a task with priority by risk level | Yes — a human makes the call | Never auto-dials |
| `ORDER_STATUS` / `TRACKING_REQUEST` | Reply with the **latest known** platform/courier status | No, once auto-reply is enabled | Never estimates a delivery time the courier has not given |
| `GENERAL_QUESTION` / `OTHER` | Route to staff | Yes | — |
| `UNKNOWN` / `NEEDS_HUMAN_REVIEW` | Route to staff | Yes | **No automated action of any kind** |

### 10.1 Three promises the platform must not make

1. **"Your order is cancelled."** Not until Pancake confirms it, under an
   approved, audited write. Until then: *"We've received your request and are
   processing it."*
2. **"We will deliver on Saturday."** Rescheduling depends on courier
   capability, which is **UNKNOWN** (`U5`, `U7` — see
   [`FEASIBILITY_AND_INTEGRATION_RESEARCH.md`](FEASIBILITY_AND_INTEGRATION_RESEARCH.md) §2).
   Until confirmed: *"We've noted your preferred time and will coordinate."*
3. **"Your address has been updated."** Not until the correction is approved and
   applied — and if Pancake writes prove unavailable, applied manually. Until
   then: *"We've recorded your correction for review."*

Each of these is the same failure: telling the customer an outcome that has not
happened. A customer who believes their order is cancelled and then receives it
will refuse the parcel — producing precisely the RTS the platform exists to
prevent.

---

## 11. RTS risk contributions

Inbound intents feed the additive risk model as ordinary signals with reason
codes ([`RTS_PREVENTION_STRATEGY.md`](RTS_PREVENTION_STRATEGY.md) §5). Weights
are **proposed placeholders, not calibrated**.

| Intent | Reason code | Direction | Proposed weight |
| --- | --- | --- | --- |
| `DID_NOT_ORDER` | `DID_NOT_ORDER` | ↑ | **Critical** |
| `CANCELLATION_REQUEST` | `CANCELLATION_REQUESTED` | ↑ | **Critical** |
| `CUSTOMER_UNAVAILABLE` | `CUSTOMER_UNAVAILABLE` | ↑ | High |
| `ADDRESS_CORRECTION` | `ADDRESS_CORRECTION_PENDING` | ↑ | High → **Critical if dispatched** |
| `PHONE_CORRECTION` | `CONTACT_CORRECTION_PENDING` | ↑ | High |
| `RECIPIENT_CORRECTION` | `RECIPIENT_CORRECTION_PENDING` | ↑ | Medium-high |
| `GENERAL_QUESTION` expressing difficulty | `COMMS_INDICATE_DIFFICULTY` | ↑ | Medium-high |
| **`ORDER_INFORMATION_CORRECT`** | **`CUSTOMER_CONFIRMED_DETAILS`** | **↓** | **Clears `NOT_CONFIRMED`** |
| `DELIVERY_SCHEDULING` (agreed) | `RESCHEDULE_CONFIRMED` | ↓ | Clears `CUSTOMER_UNAVAILABLE` |
| `ORDER_STATUS` / `TRACKING_REQUEST` | — | neutral | Engagement, not risk |
| `CALL_REQUEST` | — | neutral | Routes to a human |
| `OPT_OUT` | — | **not a risk signal** | Consent, not intent to refuse |

**Two rules worth stating explicitly.**

- **`OPT_OUT` is not an RTS signal.** Withdrawing consent to messaging says
  nothing about willingness to accept the parcel. Treating it as risk would
  penalise a customer for exercising a right — and would be both unfair and
  wrong.
- **A correction intent raises risk only until it is resolved.** Once applied,
  the signal is *removed*, not offset (`CLAUDE.md` §10.5.6). The customer who
  corrects their address has made the order *safer*, and the score must reflect
  that once the fix lands.

---

## 12. Governance and tuning

**Dictionaries are configuration.** They live in an editable dataset, are
versioned, and change without a deploy — matching the treatment of templates and
automations.

| Rule | Reason |
| --- | --- |
| Every dictionary change is versioned and attributed | A past classification must stay explainable |
| `classifier_version` is stored on every classification | Same |
| Changes are tested against a corpus of stored inbound messages before activation | Prevents a regression reaching live traffic |
| The corpus is built from **real** inbound messages, **PII-redacted** | `CLAUDE.md` §3.1.7 — no customer data in the repository |
| Operator overrides (`human_correction`) drive the tuning backlog | The only honest accuracy measure |
| `UNKNOWN` rate is monitored | A rising rate means the dictionaries are falling behind |
| The AI **cannot edit dictionaries** | `CLAUDE.md` §18.4.5 |

**Review cadence:** weekly for the first month of live inbound traffic, then
monthly. Filipino usage varies by region and shifts over time; a dictionary
written once and never revisited will decay.

---

## 13. Open questions

| # | Question | Blocks |
| --- | --- | --- |
| Q1 | **Reinstate `READY_TO_RECEIVE` and `DELIVERY_PROBLEM`?** The catalogue loses its clearest delivery-phase risk-reducing signal without the former | Risk model completeness |
| Q2 | Regional language coverage beyond Filipino and English — Cebuano, Ilocano, Hiligaynon (`D8`) | Dictionary scope |
| Q3 | Should `ORDER_STATUS` auto-reply be enabled at launch, or after the dictionaries are proven? | Phase 3 vs Phase 7 |
| Q4 | Context staleness window — is 72 hours right for this customer base? | §7.3 default |
| Q5 | Does a customer replying `ORDER_INFORMATION_CORRECT` clear `NOT_CONFIRMED` fully, or only partially? | Risk weighting |
| Q6 | Are inbound messages billed to the customer? Reverse-billed numbers exist in PH; a customer paying to reply will reply less | Whether to invite replies at all |
| Q7 | If inbound arrives on a different number than outbound (a real constraint — see the feasibility research), how is the reply number communicated without confusing the customer? | Template wording |

---

## 14. Summary of what makes this design safe

1. **Deterministic before probabilistic.** `OPT_OUT` and `DID_NOT_ORDER` never
   depend on a model being available.
2. **Longest and most specific match wins**, so `WALA AKONG ORDER` is never read
   as merely "not home".
3. **Context before meaning.** `YES` is resolved against what was actually
   asked, and a stale context does not resolve at all.
4. **Multiple intents are preserved**, because real messages carry more than one.
5. **Conflicts resolve toward the cheaper error** — an unnecessary review costs
   minutes; a missed correction costs a parcel.
6. **Classification never authorizes action.** Every consequential outcome
   passes through the action policy, and the high-stakes ones through a human.
7. **The platform never claims an outcome that has not happened.**
