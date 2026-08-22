# RTS Baseline Data Requirements

**RTS Prevention & Customer Communication Platform**

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Data collection specification. No data collected yet. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md) §2. Resolves `U12`. |

---

## 1. Why this blocks everything measurable

`U12` — the current RTS rate and order volume — is **UNKNOWN**. Until it is
answered, four things are impossible:

| Blocked | Because |
| --- | --- |
| **Proving the platform works** | With no "before", there is no "after". Any improvement claim is unfalsifiable |
| **Setting a target** | "Reduce RTS" is not a goal; "reduce RTS from X% to Y%" is |
| **Sizing the system** | Sheets quota headroom, SMS cost, staffing all scale with order volume (research §4.2) |
| **Calibrating risk weights** | The weights in the strategy document are hypotheses; only outcome data makes them measurements |

There is a fifth, quieter reason. **Baseline data will change what gets built.**
If most RTS traces to failed delivery attempts in specific areas, the
delivery-phase features matter more than assumed. If most traces to orders the
customer never acknowledged, the awareness message is nearly the whole product.
The design currently assumes the latter — on reasoning, not evidence.

> **Collect this before writing application code.** It is business analysis, not
> engineering, and it can proceed in parallel with everything else in Phase 1.

---

## 2. Minimum viable dataset

**The floor: 3 months of dispatched orders, or 300 RTS cases, whichever gives
more RTS cases.**

| Window | RTS cases (at ~10% RTS) | What it supports |
| --- | --- | --- |
| 1 month | ~30–100 | Rate only. Too thin for cause analysis |
| **3 months** | **~100–300** | **Minimum: rate, top causes, coarse segmentation** |
| 6 months | ~200–600 | Adds seasonality and weight calibration |
| 12 months | ~400–1,200 | Full seasonality; ideal, not required |

Reasoning: reliable proportions need roughly 100+ cases per category compared.
Below ~100 RTS cases, apparent differences between segments are noise.

**Also required: at least one full peak period** (payday weeks, 11.11/12.12,
Christmas). RTS behaves differently under promotional volume, and a baseline
drawn only from quiet weeks will flatter the platform's later results.

---

## 3. Field specification

Grouped by how hard each is to obtain. **Tier 1 is mandatory; without it there
is no baseline.**

### Tier 1 — mandatory

| Field | Type | Source | Why |
| --- | --- | --- | --- |
| `order_id` | text | Pancake | Join key |
| `order_date` | date | Pancake | Cohorting, seasonality |
| `dispatch_date` | date | Pancake/J&T | **Denominator: RTS rate is per *dispatched* order** |
| `order_value` | decimal | Pancake | Value-vs-RTS correlation; loss sizing |
| `cod_amount` | decimal | Pancake | The amount the customer must produce at the door |
| `payment_method` | enum | Pancake | **COD vs prepaid — the platform's core premise** |
| `courier` | text | Pancake | J&T vs others |
| `tracking_number` | text | Pancake/J&T | Join to courier data |
| `final_status` | enum | J&T | `DELIVERED` / `RTS` / `LOST` / `CANCELLED` / `IN_PROGRESS` |
| `rts_flag` | bool | Derived | The outcome variable |
| `customer_id` | text | Pancake | Repeat-behaviour analysis |
| `city_municipality` | text | Pancake | **Aggregate analysis only — see §6** |
| `province` | text | Pancake | Same |

**Tier 1 alone yields:** the RTS rate, its trend, RTS by order value, by
payment method, by courier, and by region. That is enough to set a target.

### Tier 2 — high value, usually obtainable

| Field | Type | Source | Why |
| --- | --- | --- | --- |
| `delivery_attempts` | int | J&T | **How many orders die after one attempt vs several** — sizes the recovery window |
| `first_attempt_date` | date | J&T | Dispatch-to-attempt latency |
| `rts_date` | date | J&T | Attempt-to-RTS window — how long an intervention has |
| `rts_reason_code` | text | J&T | **The single most valuable field for prioritisation** |
| `rts_reason_text` | text | J&T | Free text where codes are coarse |
| `customer_is_new` | bool | Derived | First-time vs repeat |
| `customer_prior_orders` | int | Derived | History depth |
| `customer_prior_rts` | int | Derived | **Repeat-refuser detection** |
| `order_source_channel` | text | Pancake | Facebook / live / marketplace / web |
| `order_hour` | int | Pancake | Impulse-hour hypothesis |
| `item_count`, `item_categories` | int/text | Pancake | Category-level RTS variation |
| `address_completeness` | enum | Derived | Manual or scripted judgement of whether the address was deliverable as written |
| `phone_valid_format` | bool | Derived | Cheap proxy for `INVALID_PHONE` |

### Tier 3 — best effort, high analytical value

| Field | Type | Source | Why |
| --- | --- | --- | --- |
| `order_confirmed` | bool | Pancake/manual | **Directly tests the platform's central hypothesis** |
| `confirmation_method` | enum | Manual | Call / chat / auto / none |
| `confirmation_date` | date | Manual | Confirmation-to-dispatch lag |
| `customer_contacted_pre_dispatch` | bool | Manual | Any pre-dispatch contact at all |
| `customer_responded` | bool | Manual | Engagement vs silence |
| `contact_channel` | enum | Manual | SMS / call / Messenger / none |
| `staff_notes` | text | Manual | Where the real reasons hide |
| `cancelled_before_dispatch` | bool | Pancake | **Cancellations are prevention successes — count them separately** |

> **Tier 3 is where the answer probably lives.** If confirmed orders show a
> materially lower RTS rate than unconfirmed ones in the existing data, the
> platform's core thesis is evidenced before a line of code is written. If they
> show no difference, the thesis needs re-examination — and it is far better to
> learn that now.

---

## 4. Collection template

One row per **dispatched** order. CSV or a spreadsheet is fine.

```
order_id, order_date, dispatch_date, order_value, cod_amount, payment_method,
courier, tracking_number, final_status, rts_flag, customer_id,
city_municipality, province,
delivery_attempts, first_attempt_date, rts_date, rts_reason_code,
rts_reason_text, customer_is_new, customer_prior_orders, customer_prior_rts,
order_source_channel, order_hour, item_count, item_categories,
address_completeness, phone_valid_format,
order_confirmed, confirmation_method, confirmation_date,
customer_contacted_pre_dispatch, customer_responded, contact_channel,
cancelled_before_dispatch, staff_notes
```

### 4.1 Handling rules

- **Denominator is dispatched orders**, not created orders. Orders cancelled
  before dispatch are excluded from the RTS rate and counted separately — they
  are the outcome the platform wants *more* of.
- **Exclude in-flight orders.** An order still in transit has no outcome yet;
  including it depresses the apparent rate.
- **Blank ≠ zero.** An unknown attempt count is blank, never `0`.
- **Do not back-fill by guessing.** A missing `rts_reason_code` stays missing.
- **One row per order**, not per shipment event.

---

## 5. Privacy — how to collect this safely

**This dataset describes real customers. `CLAUDE.md` §3.1.7 forbids committing
real customer data to this repository, and that applies here without exception.**

| Rule | Detail |
| --- | --- |
| **Never commit this file** | `.gitignore` already blocks `*.csv.local`, `customers*.csv`, `orders*.csv`, `data/private/`, `exports/`. Keep it outside the repo entirely |
| **Pseudonymize on export** | Replace names and phone numbers with a stable hashed `customer_id` at extraction time |
| **Exclude free-text PII** | `staff_notes` may contain names, numbers or addresses — redact before sharing |
| **Location at aggregate level only** | City/province for analysis. **No street addresses in the analysis dataset** |
| **Minimize** | If a field will not be analysed, do not extract it |
| **Access control** | Restrict to whoever is doing the analysis |
| **Delete when done** | The analysis output is aggregate statistics; the row-level extract should not outlive the analysis |
| **Record the basis** | This is processing for business analysis — note it for the compliance review |

**Deliverable from this exercise is aggregate statistics, not the raw file.**
Nothing customer-identifiable should ever reach this repository or any document
in it.

---

## 6. Fairness constraint on location data

`city_municipality` and `province` are collected for **aggregate analysis
only** — to understand where losses concentrate and where operations need
attention.

**They must not become risk-model features.** The strategy document's fairness
constraint (§12) prohibits scoring by barangay or postcode alone, because
area-level statistics proxy for socio-economic status and would systematically
deprioritize customers by where they live, on evidence unrelated to their own
conduct.

The distinction is real and worth stating plainly: *"RTS is high in area X, so
we should investigate our coverage there"* is legitimate operational analysis.
*"This order is from area X, so raise its risk score"* is not, and is prohibited
without explicit owner review.

---

## 7. Analysis to run once collected

| # | Question | Method | Decides |
| --- | --- | --- | --- |
| 1 | **What is the RTS rate?** | `rts_flag` / dispatched | The headline baseline |
| 2 | What does it cost? | RTS count × (outbound + return + handling) | Whether the project pays for itself |
| 3 | **What are the top RTS reasons?** | Frequency of `rts_reason_code` | Which levers matter most |
| 4 | **Confirmed vs unconfirmed RTS rate** | Compare by `order_confirmed` | **Tests the central hypothesis** |
| 5 | How many die after one attempt? | Distribution of `delivery_attempts` | Value of the recovery window |
| 6 | How long from attempt to RTS? | `rts_date − first_attempt_date` | How much time an intervention has |
| 7 | New vs repeat customers | By `customer_is_new` | Whether history is predictive |
| 8 | Repeat refusers | `customer_prior_rts` distribution | Whether a history signal is warranted |
| 9 | Value correlation | RTS rate by value band | Whether to prioritise by value |
| 10 | Source channel | By `order_source_channel` | Where risky orders originate |
| 11 | Seasonality | Rate by week/period | Capacity planning |
| 12 | Regional concentration | By province — **operational only** | Coverage problems, not scoring |
| 13 | Address quality | By `address_completeness` | Sizes the verification lever |
| 14 | Order volume and trend | Orders/day | **Sizing input for research §4.2** |

### 7.1 Outputs to record permanently

1. **Baseline RTS rate** with the measurement window and definition used.
2. **Baseline cost per RTS** and total periodic loss.
3. **Top five RTS causes** by frequency and by cost.
4. **Order volume** — mean and peak per day.
5. **Confirmed-vs-unconfirmed differential** — the headline hypothesis test.
6. **Attempt distribution** — how many are lost after a single failure.

These six numbers become the reference against which every later claim is
measured. Record them in `CLAUDE.md` §22.2 when `U12` closes, with the date and
the method.

---

## 8. What good and bad look like

| Finding | Reading |
| --- | --- |
| RTS 5–15%, mostly unconfirmed orders and bad addresses | **The platform's thesis holds.** Proceed as designed |
| RTS >20% | Serious, and worth investigating whether something upstream (ad targeting, fake orders, unclear pricing) is generating unwanted orders |
| RTS <3% | The opportunity may be too small to justify the build. **Say so — that is a legitimate outcome of a feasibility phase** |
| Mostly failed attempts, few refusals | Delivery-phase features matter more than assumed; re-weight the roadmap |
| Mostly refusals at the door | Awareness and verification are nearly the whole product |
| Confirmed and unconfirmed RTS rates are the same | **The central hypothesis is weakened.** Investigate before building the verification loop |
| Most orders prepaid, not COD | **`CLAUDE.md` assumption 22.3.1 is wrong** and the whole specification needs revisiting |

The last two rows are the ones worth taking seriously. A feasibility phase that
cannot return an inconvenient answer is not doing its job.
