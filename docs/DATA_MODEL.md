# Data Model

**RTS Prevention & Customer Communication Platform** — Google Sheets MVP store

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-22 |
| **Status** | Design. No application code exists. |
| **Authority** | Subordinate to [`CLAUDE.md`](../CLAUDE.md) §16. Where they conflict, `CLAUDE.md` wins. |

---

## Contents

1. [Storage position](#1-storage-position)
2. [Entity relationships](#2-entity-relationships)
3. [Conventions](#3-conventions)
4. [Dataset catalogue](#4-dataset-catalogue)
5. [Repository layer](#5-repository-layer)
6. [Sheets-specific design](#6-sheets-specific-design)
7. [PII, retention and access](#7-pii-retention-and-access)
8. [Migration path](#8-migration-path)

---

## 1. Storage position

Google Sheets is the **initial MVP store**: no infrastructure, and directly
legible to non-technical operators — which matters more than it sounds, because
the people tuning templates and working interventions can see the data.

It is explicitly a stepping stone. The limitations are known and designed around
from day one:

| Limitation | Mitigation |
| --- | --- |
| No transactions | Append-only patterns; idempotency keys; no cross-sheet atomic invariants |
| No referential integrity | Repository validates references; orphan detection job |
| Weak concurrency control | Single writer per dataset via a write queue; optimistic checks on update |
| API quota limits | Batching, coalescing, caching, circuit breaker (**quotas UNKNOWN — U10**) |
| Poor performance at scale | Hot-path caching; the migration trigger is defined in §8 |
| Type coercion surprises | Everything stored as text with an explicit codec |
| Per-file access control | PII segregation by sheet; least-privilege service account |

**The rule that makes the stepping stone workable:** no business logic may call
the Sheets API. Everything goes through the repository layer (§5).

---

## 2. Entity relationships

```
                    ┌──────────────┐
                    │  Customers   │ 1
                    └──────┬───────┘
                           │ *
                    ┌──────▼───────┐ 1      * ┌─────────────────┐
                    │   Orders     ├──────────▶   OrderItems    │
                    └──┬─┬─┬─┬─┬───┘          └─────────────────┘
                       │ │ │ │ │
      ┌────────────────┘ │ │ │ └──────────────────┐
      │ 1              1 │ │ │ 1                  │ 1
      ▼ *                ▼ │ ▼ *                  ▼ *
┌───────────┐  ┌──────────┐│┌──────────────────┐ ┌──────────────────┐
│ Shipments │  │OrderReview│││OrderChangeRequests│ │  RTSRiskScores   │
└─────┬─────┘  │  Tokens   │││        │          │ │  (append-only)   │
      │ 1      └─────┬─────┘││        │ 1        │ └──────────────────┘
      ▼ *            │ 1    ││        ▼ *        │
┌──────────────┐     ▼ *    ││ ┌──────────────────┐
│ShipmentEvents│  ┌──────────┴┴┐│ OrderChangeAudit │  (immutable)
│(append-only) │  │OrderReview ││└──────────────────┘
└──────────────┘  │Submissions ││
                  └────────────┘│
                                │ 1
      ┌─────────────────────────┼─────────────────────────┐
      ▼ *                       ▼ *                       ▼ *
┌──────────────┐      ┌──────────────────┐      ┌──────────────────┐
│   SMSLogs    │      │ RTSInterventions │      │    RTSCases      │
│(append-only) │      └──────────────────┘      └──────────────────┘
└──────┬───────┘
       │ 1
       ▼ *
┌──────────────────┐
│SMSDeliveryEvents │
└──────────────────┘

  Customer ──1:*──▶ Conversations ──1:*──▶ ConversationMessages
                                                    ▲
  InboundMessages ────────────────────────────────-─┘

  CONFIGURATION (no order FK):  SMSTemplates · Automations · CommunicationChannels
  OPERATIONAL (append-only):    AutomationRuns · AITasks · AuditLogs · SystemEvents
```

---

## 3. Conventions

Applied to every dataset without exception.

| Rule | Detail | Reason |
| --- | --- | --- |
| **Identity** | Platform-generated opaque IDs (`ord_…`, `cus_…`). **Never row numbers** | Rows move; identity must not |
| **Timestamps** | ISO-8601 with explicit offset, stored as **text** (`2026-08-22T14:30:00+08:00`) | Sheets coerces date-like values and destroys precision |
| **Timezone** | Asia/Manila for display; offsets always explicit in storage | — |
| **Money** | Decimal string + explicit currency column (`"1250.00"`, `PHP`) | Floats lose money; number cells reformat |
| **Phone** | E.164 text with leading `+` preserved (`+639XXXXXXXXX`, digits only in practice) | Sheets strips leading `+` from numbers |
| **Booleans** | Literal `TRUE`/`FALSE` text | Coercion safety |
| **Lists** | JSON array in a text cell (`["UNAVAILABLE","DELIVERY_SCHEDULING"]`) | No native arrays |
| **Nulls** | Empty cell = unknown. `""` is never a meaningful value | — |
| **Enums** | Exact `SCREAMING_SNAKE_CASE` from `CLAUDE.md` §21.5 | One vocabulary everywhere |
| **Idempotency** | `idempotency_key` on every mutating write | At-least-once delivery is certain |
| **Correlation** | `correlation_id` on every event-like row | End-to-end reconstruction |
| **Append-only** | Event-like datasets are never updated in place | History must survive |
| **Immutability** | `AuditLogs`, `OrderChangeAudit` — repository exposes no update or delete | The rule cannot be broken by caller error |

### 3.1 ID prefixes

`cus_` customer · `ord_` order · `oit_` order item · `shp_` shipment ·
`sev_` shipment event · `tok_` review token · `sub_` submission ·
`ocr_` change request · `oca_` change audit · `tpl_` template · `sms_` message ·
`sde_` delivery event · `inm_` inbound message · `cnv_` conversation ·
`cmg_` conversation message · `chn_` channel · `aut_` automation ·
`arn_` automation run · `rtc_` RTS case · `rsc_` risk score ·
`itv_` intervention · `ait_` AI task · `aud_` audit · `evt_` system event ·
`dev_` gateway device · `msg_` outbound gateway message

---

## 4. Dataset catalogue

Legend — **PII**: 🔴 yes · 🟡 partial · ⚪ none. **Mode**: A = append-only,
I = immutable, U = updatable.

### 4.1 `Customers` 🔴 U

| Column | Type | Notes |
| --- | --- | --- |
| `customer_id` | text | PK, `cus_…` |
| `pancake_customer_id` | text | Vendor key |
| `name` | text | PII |
| `phone_e164` | text | PII. Unique. Match key for inbound |
| `alt_phone` | text | PII |
| `consent_status` | enum | `NONE`\|`TRANSACTIONAL`\|`MARKETING` |
| `consent_source`, `consent_at` | text | Evidence and timestamp (CR-1) |
| `suppression_status` | enum | `NONE`\|`OPTED_OUT` |
| `suppressed_at`, `suppression_reason` | text | Never reversible by automation |
| `created_at`, `updated_at` | text | ISO-8601 |

### 4.2 `Orders` 🔴 U

| Column | Type | Notes |
| --- | --- | --- |
| `order_id` | text | PK, `ord_…` |
| `pancake_order_id` | text | Vendor key. Unique |
| `customer_id` | text | FK |
| `lifecycle_state` | enum | §5.1 states |
| `rts_risk_level` | enum | **Separate field** |
| `rts_risk_score` | number | Latest score (history in `RTSRiskScores`) |
| `order_reference` | text | Customer-facing |
| `total_amount`, `cod_amount`, `currency` | text | Decimal strings |
| `payment_method` | enum | `COD`\|`PREPAID`\|`UNKNOWN` |
| `address_line1`, `address_line2`, `address_barangay`, `address_city`, `address_province`, `address_postcode` | text | PII. PH components |
| `address_completeness` | enum | `COMPLETE`\|`INCOMPLETE`\|`UNKNOWN` |
| `contact_phone_e164` | text | PII. May differ from the customer's |
| `placed_at`, `created_at`, `updated_at`, `last_synced_at` | text | — |
| `source_channel` | text | Where the order came from |

### 4.3 `OrderItems` ⚪ U

`order_item_id` (PK) · `order_id` (FK) · `sku` · `name` · `qty` ·
`unit_price` · `line_total` · `currency`

### 4.4 `Shipments` 🟡 U

`shipment_id` (PK) · `order_id` (FK) · `waybill_no` · `courier` (`JNT`) ·
`status` · `raw_status` · `attempt_count` · `first_event_at` · `last_event_at` ·
`expected_delivery_date` · `rts_reason_code` (**UNKNOWN — U6**) ·
`created_at` · `updated_at`

### 4.5 `ShipmentEvents` 🟡 **A**

`event_id` (PK) · `shipment_id` (FK) · `order_id` · `source_event_id` (dedupe) ·
`raw_status` · `mapped_status` · `mapping_version` · `event_at` ·
`received_at` · `location` · `raw_payload_ref` · `correlation_id`

> Raw and mapped are both stored. A mapping error must always be recoverable by
> re-mapping history rather than by re-fetching from the courier.

### 4.6 `OrderReviewTokens` ⚪ U

`token_id` (PK) · `order_id` (FK) · **`token_hash`** · `issued_at` ·
`expires_at` · `used_at` · `revoked` · `revoked_at` · `revoked_reason` ·
`view_count` · `last_viewed_at`

> **The raw token is never stored, never logged, and never leaves the send
> pipeline.** Only the hash lives here.

### 4.7 `OrderReviewSubmissions` 🟡 A

`submission_id` (PK) · `order_id` · `token_id` · `action`
(`CONFIRMED`\|`CORRECTION_REQUESTED`) · `submitted_at` · `ip_hash` ·
`user_agent_hash` · `correlation_id`

> IP and user agent are hashed, not stored raw — enough for abuse detection,
> not a tracking record.

### 4.8 `OrderChangeRequests` 🔴 U

`request_id` (PK) · `order_id` · `customer_id` · `field` · `current_value` ·
`requested_value` · `source` (`CUSTOMER_FORM`\|`INBOUND_SMS`\|`STAFF`\|`AI`) ·
`source_ref` · `status` (`PENDING`\|`APPROVED`\|`REJECTED`\|`APPLIED`\|`FAILED`) ·
`review_route` (`AI_SAFE`\|`HUMAN`) · `priority` · `created_at` · `updated_at`

### 4.9 `OrderChangeAudit` 🔴 **I — IMMUTABLE**

`audit_id` (PK) · `order_id` · `request_id` · `field` · `before` · `after` ·
`actor_type` (`STAFF`\|`AI`\|`SYSTEM`) · `actor_id` · `approved_by` ·
`approval_ref` · `applied_at` · `result` (`SUCCESS`\|`FAILED`\|`SKIPPED_GATE`) ·
`error` · `idempotency_key` · `correlation_id`

> `SKIPPED_GATE` is a first-class result: when `PANCAKE_ALLOW_WRITES` is closed,
> the intended change is still recorded. The audit trail shows what *would* have
> happened, which is exactly what you need when opening the gate later.

### 4.10 `SMSTemplates` ⚪ U

`template_id` (PK) · `category` · `name` · `description` · `language` ·
`body` · `variables` (JSON) · `message_class`
(`TRANSACTIONAL`\|`PROMOTIONAL`) · **`expected_reply_context`** · `enabled` ·
`max_length` · `version` · `created_at` · `updated_at` · `updated_by`

> **`expected_reply_context`** ∈ `NONE` \| `ORDER_DETAILS_CONFIRMATION` \|
> `AVAILABILITY_QUERY` \| `RESCHEDULE_PROPOSAL` \| `CANCELLATION_CONFIRMATION` \|
> `CORRECTION_CONFIRMATION`. It declares what kind of reply the message invites,
> and it is what makes an inbound `"YES"` resolvable to a meaning. Without it,
> affirmatives and negations cannot be classified — see
> [`INBOUND_SMS_INTENT_CATALOG.md`](INBOUND_SMS_INTENT_CATALOG.md) §7.

### 4.11 `SMSLogs` 🔴 **A**

`sms_id` (PK) · `order_id` · `customer_id` · `channel_id` · `template_id` ·
`template_version` · `to_phone_masked` · `body_ref` · `message_class` ·
`status` (`QUEUED`\|`OUTBOX`\|`LEASED`\|`SENT`\|`DELIVERED`\|`DELIVERY_UNKNOWN`\|`FAILED`\|`EXPIRED`\|`SUPPRESSED`) ·
`device_id` · `lease_expires_at` · `segments_sent` · `segments_delivered` ·
`platform_result_code` · `attempt` ·
`suppression_reason` · `segments` · `cost`, `currency` · `queued_at` ·
`sent_at` · `provider_message_id` · **`expected_reply_context`** ·
**`reply_context_expires_at`** · `idempotency_key` · `correlation_id`

> The context is copied onto the sent message, not merely referenced from the
> template, so a reply arriving months later can still be resolved against what
> was actually asked at the time.

> `OUTBOX` is the status used when `SMS_ALLOW_SEND` is false — the message is
> fully rendered and recorded, just never transmitted.

### 4.12 `SMSDeliveryEvents` ⚪ A

`event_id` (PK) · `sms_id` (FK) · `status` · `provider_code` ·
`provider_message` · `received_at` · `correlation_id`

### 4.13 `InboundMessages` 🔴 **A — immutable content**

`message_id` (PK) · `channel_id` · `from_phone` (PII) · `to_phone` · `body` ·
`received_at` · `provider_message_id` (dedupe) · `customer_id` ·
`match_confidence` (`EXACT`\|`PROBABLE`\|`NONE`) · `order_id` ·
`order_match_method` (`EXPLICIT_REF`\|`RECENT_OUTBOUND`\|`SINGLE_ACTIVE`\|`AMBIGUOUS`\|`NONE`) ·
`quarantined` · `correlation_id`

> Every inbound message is stored, including unmatched ones. An unmatched
> message is still evidence of a live customer trying to reach the seller.

### 4.14 `Conversations` 🟡 U

`conversation_id` (PK) · `customer_id` · `order_id` · `inbound_channel_id` ·
`outbound_channel_id` · `state`
(`OPEN`\|`PENDING_CUSTOMER`\|`PENDING_STAFF`\|`RESOLVED`) ·
`assignee` · `last_inbound_at` · `last_outbound_at` ·
**`awaiting_reply_context`** · **`awaiting_since`** · `intervention_id` ·
`summary` · `created_at` · `updated_at`

> **Inbound and outbound channel are separate fields.** The feasibility research
> found that a registered Philippine alphanumeric sender ID is one-way, so the
> number a customer replies to may not be the number that messaged them. Modelling
> one `channel_id` would make that state unrepresentable.

### 4.15 `ConversationMessages` 🔴 A

| Column | Type | Notes |
| --- | --- | --- |
| `conv_message_id` | text | PK |
| `conversation_id` | text | FK |
| `direction` | enum | `INBOUND` \| `OUTBOUND` |
| `source_ref` | text | → `InboundMessages` / `SMSLogs` |
| `body_ref` | text | Reference to the stored body |
| `normalized_body_ref` | text | Derived; recomputable when rules change |
| `intents` | JSON list | **Always a list**, ranked by conflict-resolution order |
| `primary_intent` | enum | What the action policy acted on |
| `confidence` | decimal | 0.00–1.00 |
| `classification_method` | enum | `KEYWORD` \| `PATTERN` \| `AI` \| `HUMAN` |
| `matched_keywords` | JSON list | The exact dictionary entries that fired |
| `matched_patterns` | JSON list | Pattern identifiers, not raw regex |
| `extracted_entities` | JSON | Proposed phone / address text / date-time — **proposals only** |
| `conversation_context` | JSON | The context object as evaluated |
| `expected_reply_context` | enum | What the last outbound message invited |
| `order_state_at_classification` | enum | **Frozen** at classification time |
| `risk_level_at_classification` | enum | **Frozen** at classification time |
| `classifier_version` | text | Dictionary / model version |
| `classification_timestamp` | text | ISO-8601 with offset |
| `action_taken` | text | The action executed, or `NONE` |
| `action_refused_reason` | text | **Why no action was taken** |
| `resulting_order_state` | enum | After the action |
| `resulting_risk_level` | enum | After the risk update |
| `resulting_risk_score_id` | text | → `RTSRiskScores` |
| `human_intervention_id` | text | → `RTSInterventions` |
| `ai_task_id` | text | → `AITasks` |
| `escalated_to_human` | bool | |
| `human_correction` | JSON | Original vs corrected intent — **the tuning dataset** |
| `audit_ref` | text | → `AuditLogs` |
| `created_at` | text | |

> **Intents are a list.** *"Wala ako bukas, pwede ba Saturday?"* is
> `CUSTOMER_UNAVAILABLE` + `DELIVERY_SCHEDULING`, and collapsing it to one label
> loses the actionable half.
>
> **`order_state_at_classification` is frozen deliberately.** The order will have
> moved on; the classification must stay explainable against the state that
> actually produced it.
>
> **`action_refused_reason` is as important as `action_taken`.** "Classified as a
> cancellation, not actioned because the parcel was already in transit" is
> exactly what an operator or auditor needs to see.
>
> **`human_correction` is the tuning dataset.** Every operator override is a
> labelled example, and the only honest measure of classification accuracy.

### 4.16 `CommunicationChannels` 🟡 U

`channel_id` (PK) · `phone_number` (E.164 — **the real SIM MSISDN; the MVP
sender identity**) · `provider_type`
(`ANDROID_GATEWAY`\|`API_PROVIDER`\|`MOCK`) · **`business_id`** (the brand this
channel serves — the primary routing key) · `purpose`
(`TRANSACTIONAL`\|`SUPPORT`) · `status` · `inbound_enabled` ·
`outbound_enabled` · `rate_limit_per_minute/hour/day` · `health_status` ·
`last_health_check_at` · `last_successful_message_at` · `last_error` ·
`last_error_at` · `sent_count` · `delivered_count` · `failed_count` ·
`inbound_count` · `stats_period_start` · `sim_registration_status` ·
**`device_id`** (→ `GatewayDevices`) · `created_at` · `updated_at`

> **There is no `blocked` or `throttled` routing input, deliberately.** If a
> carrier throttles a number the platform stops and alerts; it does not shift
> traffic to another SIM. Multiple SIMs serve separate businesses and brands
> (`business_id`), never spam-control evasion.

### 4.16a `GatewayDevices` 🟡 U — *new*

The owner-operated Android devices that carry the MVP transport.

| Column | Type | Notes |
| --- | --- | --- |
| `device_id` | text | PK, `dev_…` |
| `label` | text | Human-facing ("Counter phone — Brand A") |
| `business_id` | text | Brand assignment |
| `channel_id` | text | → `CommunicationChannels` |
| `device_status` | enum | `PENDING_ENROLMENT`\|`REGISTERED`\|`ACTIVE`\|`DEGRADED`\|`UNHEALTHY`\|`OFFLINE`\|`SUSPENDED`\|`REVOKED` |
| `public_key` | text | Bound at enrolment; **no private key ever leaves the device** |
| `key_revoked`, `key_revoked_at` | bool/text | Revocation is immediate and one-sided |
| `device_fingerprint` | text | Manufacturer / model / build |
| `android_version`, `app_version` | text | |
| `sim_identity_hash` | text | **A hash, never the raw identifier** |
| `sim_identity_matches` | bool | False → auto-suspended |
| `registered_msisdn` | text | **Authoritative sender number** (registry, not device-reported) |
| `reported_msisdn` | text | Device-reported, **advisory only** |
| `last_heartbeat_at` | text | Drives offline detection |
| `battery_level`, `battery_charging` | number/bool | |
| `network_type`, `signal_level` | text/number | |
| `prepaid_balance`, `prepaid_balance_available` | text/bool | Null balance is **not** an error |
| `sim_operator_name` | text | Carrier as the SIM reports it, e.g. `Globe Telecom`. **Diagnostic only** — never a routing input. Null when unreadable or malformed |
| `sim_operator_numeric` | text | MCC+MNC, 5–6 digits, e.g. `51502`. Stored as **text** so a leading zero survives. Null when unreadable or malformed |
| `queue_depth`, `queue_oldest_age_seconds` | number | |
| `permissions_ok` | bool | SMS send/receive, restricted-settings unlock, battery exemption |
| `activated_by`, `activated_at` | text | **An operator activates; never automatic** |
| `suspended_reason`, `suspended_at` | text | |
| `config_version` | number | |
| `created_at`, `updated_at` | text | |

> **`registered_msisdn` and `reported_msisdn` are separate on purpose.** Android
> cannot reliably read its own number (**NEEDS VERIFICATION** V10), so the
> authoritative sender identity is what an operator recorded and confirmed by a
> test SMS.

> **`sim_operator_*` is attribution, not identity.** It names the *network*, so
> a health record — and any physical test result taken alongside it — can be
> tied to the carrier it came from. Stage-1 validation runs on a Globe or DITO
> SIM and stage 2 on the SMART SIM; a result from one closes nothing scoped to
> the other, and this column is what stops the two being confused later.
>
> It carries no subscriber identity: a value containing a long digit run is
> rejected at the device rather than reported, precisely so an MSISDN cannot
> arrive here by accident. Null is normal and is not an error state. Nothing in
> routing, pacing or channel selection reads it (`CLAUDE.md` §12.4).

### 4.16b `GatewayEvents` 🟡 A — *new*

`event_id` (PK) · `device_id` · `type` · `severity` · `payload_ref` · `at` ·
`correlation_id`

Types include `ENROLLED`, `ACTIVATED`, `HEARTBEAT_GAP`, `WENT_OFFLINE`,
`CAME_ONLINE`, `SIM_CHANGED` *(CRITICAL)*, `PERMISSION_LOST`,
`QUEUE_BACKPRESSURE`, `DEDUP_HIT_SPIKE`, `SUSPENDED`, `REVOKED`,
`CARRIER_THROTTLE_SUSPECTED`.

> `sim_registration_status` exists because compliance is per-number, and a
> channel that cannot be operated in compliance must not be used (`CLAUDE.md`
> §12.4).

### 4.17 `Automations` ⚪ U

`automation_id` (PK) · `name` · `description` · `enabled` · `trigger` ·
`conditions` (JSON, **structured data — never code**) · `actions` (JSON,
ordered) · `delay` (ISO-8601 duration) · `priority` · `max_retries` ·
`retry_backoff` · `rate_limit` (JSON) · `idempotency_key_template` ·
`version` · `created_at` · `updated_at` · `updated_by`

### 4.18 `AutomationRuns` 🟡 A

`run_id` (PK) · `automation_id` · `automation_version` · `trigger` ·
`order_id` · `source_event_id` · `idempotency_key` · `conditions_evaluated`
(JSON, per-condition results) · `condition_result` · `actions_attempted` (JSON) ·
`outcome` (`SUCCESS`\|`PARTIAL`\|`FAILED`\|`SKIPPED_DUPLICATE`\|`SKIPPED_CONDITIONS`\|`SKIPPED_RATE_LIMIT`\|`DRY_RUN`) ·
`error` · `started_at` · `finished_at` · `duration_ms` · `correlation_id`

> `conditions_evaluated` stores each condition **with its result**, not just the
> verdict. Without it, "why did this customer get this message?" is unanswerable.

### 4.19 `RTSCases` 🟡 U

`case_id` (PK) · `order_id` · `shipment_id` · `rts_reason` (courier) ·
`rts_reason_mapped` · `detected_at` · `preventable_assessment`
(`PREVENTABLE`\|`NOT_PREVENTABLE`\|`UNCLEAR`) · `assessment_by` ·
`missed_signals` (JSON) · `cost_estimate`, `currency` · `notes`

> `missed_signals` is the calibration input that matters most: which signals
> were present and under-weighted when this order shipped anyway.

### 4.20 `RTSRiskScores` ⚪ **A**

`score_id` (PK) · `order_id` · `score` · `level` · `reasons` (JSON: reason code,
weight, value, contribution) · `model_version` · `computed_at` ·
`trigger_event` · `correlation_id`

> Never updated. A new row per calculation. Historical scores stay explainable
> after weights are retuned, because the model version travels with the score.

### 4.21 `RTSInterventions` 🟡 U

`intervention_id` (PK) · `order_id` · `customer_id` · `type` ·
`trigger_reason` (JSON reason codes) · `risk_level_at_creation` ·
`risk_score_at_creation` · `status`
(`OPEN`\|`IN_PROGRESS`\|`RESOLVED`\|`FAILED`\|`EXPIRED`) · `assignee` ·
`created_at` · `due_at` · `actions_taken` (JSON) · `outcome` · `resolved_at` ·
`resolved_by` · `order_terminal_state` · `notes` · `correlation_id`

### 4.22 `AITasks` 🟡 A

`task_id` (PK) · `type` · `order_id` · `input_ref` · `model` ·
`model_version` · `status` · `tool_calls` (JSON: tool, arguments, result,
authorization outcome) · `output_ref` · `confidence` · `approved_by` ·
`approval_ref` · `created_at` · `completed_at` · `error` · `correlation_id`

### 4.23 `AuditLogs` 🟡 **I — IMMUTABLE**

`audit_id` (PK) · `actor_type` (`STAFF`\|`AI`\|`SYSTEM`\|`CUSTOMER`) ·
`actor_id` · `action` · `resource_type` · `resource_id` · `result`
(`SUCCESS`\|`DENIED`\|`FAILED`) · `reason` · `at` · `ip_hash` ·
`correlation_id`

> Covers **access** as well as change. Reading customer data is an audited
> event, not a free action.

### 4.24 `SystemEvents` 🟡 A

`event_id` (PK) · `type` · `severity` (`INFO`\|`WARN`\|`ERROR`\|`CRITICAL`) ·
`order_id` · `component` · `message` · `payload_ref` · `at` · `correlation_id`

Expected types include: `LIFECYCLE_TRANSITION`, `UNKNOWN_VENDOR_STATUS`,
`PANCAKE_DIVERGENCE`, `OUT_OF_ORDER_EVENT`, `TERMINAL_REGRESSION_REJECTED`,
`CHANNEL_HEALTH_CHANGED`, `CIRCUIT_BREAKER_OPENED`, `AI_SCOPE_VIOLATION`,
`TOKEN_VALIDATION_FAILURE`, `QUOTA_EXHAUSTED`.

---

## 5. Repository layer

**Mandatory.** No business logic may call the Sheets API. This single rule is
what makes Phase 6 migration a swap rather than a rewrite.

```
  RepositoryPort<T>
    findById(id)                    → T | null
    findBy(criteria, limit)         → T[]
    append(entity, idempotencyKey)  → T
    update(id, changes, expectedVersion?) → T     // absent on immutable datasets
    appendIfAbsent(key, entity)     → { entity, created: boolean }
```

Responsibilities: type codec (domain ↔ cell text), idempotency ledger, write
queue with batching, read cache with TTL, retry with backoff and circuit
breaker, reference validation, and PII masking helpers for log output.

**Immutable datasets expose no `update` and no `delete` at the type level.** The
immutability rule is enforced by the interface, not by developer discipline.

---

## 6. Sheets-specific design

### 6.1 Sheet layout

One tab per dataset. Row 1 is a frozen header. Column order is fixed and
versioned — a schema change appends columns, never reorders or repurposes them.
A `_meta` tab records schema version per dataset.

### 6.2 Write strategy

| Pattern | Used for | Mechanism |
| --- | --- | --- |
| Append | Event-like datasets | Batched appends; order preserved per dataset |
| Update by ID | `Orders`, `Customers`, `Conversations` | Index lookup → targeted range write |
| Read-modify-write | Avoided | No transactions; use append + derive instead |

### 6.3 Concurrency

Single logical writer per dataset via the write queue. Updates carry an
`updated_at` precondition; a mismatch fails the write and raises a
`SystemEvent` rather than silently overwriting a concurrent change.

### 6.4 Quota management

Batch, coalesce, cache reads of configuration data (templates, automations,
channels), and open a circuit breaker on 429s with queued writes draining on
recovery. **Actual quotas at expected volume are UNKNOWN (U10) and must be
measured in Phase 2 — with synthetic data — not assumed.**

### 6.5 What is deliberately not attempted

Cross-sheet transactions, foreign key enforcement in the sheet, formulas that
compute business state, and operators editing live operational data by hand.
Configuration tabs (templates, automations) may be hand-edited; operational
tabs must not be, and Phase 6 should make that a protection rather than a
convention.

---

## 7. PII, retention and access

### 7.1 Classification

| Class | Datasets |
| --- | --- |
| **🔴 High** | `Customers`, `Orders`, `OrderChangeRequests`, `OrderChangeAudit`, `SMSLogs`, `InboundMessages`, `ConversationMessages` |
| **🟡 Partial** | `Shipments`, `ShipmentEvents`, `OrderReviewSubmissions`, `Conversations`, `CommunicationChannels`, `AutomationRuns`, `RTSCases`, `RTSInterventions`, `AITasks`, `AuditLogs`, `SystemEvents` |
| **⚪ None** | `OrderItems`, `OrderReviewTokens`, `SMSTemplates`, `SMSDeliveryEvents`, `Automations`, `RTSRiskScores` |

### 7.2 Retention

> **All periods below are PLACEHOLDERS pending the §13.2 compliance review.**
> Do not implement a deletion job against these numbers until a reviewer has
> confirmed them against an authoritative source with a date recorded.

| Dataset group | Proposed retention | Note |
| --- | --- | --- |
| Order/customer records | Retain while commercially required | Tax/consumer-protection periods **UNVERIFIED** |
| Message bodies (in/out) | Shorter than order records | High PII density, low long-term value |
| Risk scores, automation runs | Medium | Calibration value |
| Audit logs | Longest | Compliance evidence |
| Tokens | Purge shortly after expiry | Hashes only; no reason to keep |
| Suppression list | **Indefinite** | Deleting it would resurrect opt-outs |

The suppression exception matters: honouring an opt-out permanently requires
remembering it permanently. That tension must be raised with the legal reviewer
explicitly, not resolved silently in code.

### 7.3 Access

Role-based per `CLAUDE.md` §19.2, least privilege, and every staff read of
customer data written to `AuditLogs`. The Sheets service account is scoped to
the specific spreadsheet — never Drive-wide.

---

## 8. Migration path

**Migration triggers** — move off Sheets when any of these is true:

1. Quota errors occur in normal operation (not bursts).
2. p95 read latency on the hot path exceeds ~2 s.
3. Any dataset approaches Sheets' row limits.
4. Concurrent-write conflicts appear in `SystemEvents` at a non-trivial rate.
5. Per-row access control becomes a compliance requirement.

**Procedure:** implement `PostgresRepository` against the same port → run in
shadow mode (write both, read Sheets, compare) → backfill and verify → switch
reads → switch writes → keep Sheets read-only as an operator view for a period.

**Success criterion:** zero changes in `domain/` and `application/`. If the
migration requires business-logic changes, the repository abstraction failed and
that is the thing to fix first.
