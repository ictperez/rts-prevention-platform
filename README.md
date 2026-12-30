# RTS Prevention Platform

A platform for reducing **RTS (Return-to-Sender)** losses on cash-on-delivery
e-commerce orders — by scoring order risk before dispatch, confirming intent
with the customer, and tracking courier outcomes back into the order system.

> **Status: pre-implementation.** This repository contains the project
> specification, architecture documentation, environment templates and safety
> rules. No application code has been written yet.

---

## The problem

For COD orders, the seller pays shipping both ways when a parcel is refused or
undeliverable. RTS is the single largest controllable loss for COD-heavy
merchants. Most RTS is predictable: bad addresses, unreachable phone numbers,
repeat refusers, duplicate orders, and impulse orders placed at high-risk hours.

## The intended approach

```
Pancake order  ──▶  Ingest  ──▶  Risk scoring  ──▶  Decision
                                                       │
                        ┌──────────────────────────────┼──────────────────┐
                        ▼                              ▼                  ▼
                    Low risk                      Medium risk         High risk
                  ship normally             SMS confirmation        hold for
                                            before dispatch       manual review
                                                       │
                                                       ▼
                                     J&T booking + tracking ──▶ outcome logged
                                                       │
                                                       ▼
                              Google Sheets reporting + scoring feedback loop
```

Four planned integration points:

| System | Role |
| --- | --- |
| **Pancake** | Source of orders and customer records; destination for status/tag updates |
| **J&T Express** | Shipment booking and delivery/RTS outcome tracking |
| **SMS gateway** | Two-way customer messaging — owner-operated Android device on a SMART prepaid SIM |
| **Google Sheets** | Operator-facing reporting and RTS logs |

---

## Safety rules (non-negotiable during development)

This project touches live money, live customers, and live logistics. Until an
explicit production release is authorized:

- **No production credentials.** Sandbox/test accounts only.
- **No real SMS sends.** `SMS_ALLOW_SEND=false` — messages go to a local outbox.
  On the live site an admin chooses Live or Test mode on the Safety screen;
  Live (customers) only after the owner's written decision.
- **No writes to real Pancake orders.** `PANCAKE_ALLOW_WRITES=false`.
- **No real courier bookings.** `JNT_ALLOW_BOOKING=false`.
- **No customer PII in the repository.** No CSV dumps, no screenshots with
  phone numbers, no sample data copied from production.
- **`DRY_RUN=true` by default.** Every outbound side effect is simulated and
  logged rather than executed.

See [`CLAUDE.md`](./CLAUDE.md) for the full working agreement.

---

## Getting started

Right now there is nothing to run. Setup is limited to preparing your local
environment file:

```bash
git clone https://github.com/ictperez/rts-prevention-platform.git
cd rts-prevention-platform

cp .env.example .env
# Fill in sandbox values only. .env is git-ignored — keep it that way.
```

The technology stack has **not** been chosen yet. Language, framework,
datastore, and deployment target are all open decisions — see *Next steps*.

---

## Repository layout

```
.
├── CLAUDE.md        # Master project specification — the authoritative reference
├── README.md        # This file
├── .env.example     # Environment variable names (no values, ever)
├── .gitignore       # Credential, log, and local-artifact exclusions
└── docs/
    ├── SYSTEM_ARCHITECTURE.md      # Components, layers, ports/adapters, flows
    ├── SYSTEM_REQUIREMENTS.md      # Numbered FR/NFR/SR/CR with RTS justification
    ├── ORDER_LIFECYCLE.md          # States, transitions, risk overlay, edge cases
    ├── DATA_MODEL.md               # The 24 Sheets datasets, conventions, migration
    ├── RTS_PREVENTION_STRATEGY.md  # Risk model, signals, intervention playbooks
    ├── INBOUND_SMS.md              # No-click awareness model + inbound pipeline
    ├── INBOUND_SMS_INTENT_CATALOG.md  # Intents, keyword rules, action policy
    ├── SMS_GATEWAY_ARCHITECTURE.md    # MVP transport: Android gateway + SMART SIM
    ├── ANDROID_GATEWAY_REQUIREMENTS.md # Device app requirements (AG-1 … AG-15)
    ├── SMS_GATEWAY_API_CONTRACT.md    # Cloud ↔ device API and event contracts
    ├── SMS_GATEWAY_SECURITY_MODEL.md  # Threat model, device identity, revocation
    ├── SMS_GATEWAY_TEST_PLAN.md       # Test levels and the verification matrix
    ├── ANDROID_GATEWAY_REFERENCE_RESEARCH.md # TextBee vs SMS Gate comparison
    ├── IMPLEMENTATION_ROADMAP.md   # Phases, gate-opening plan, build sequence
    ├── FEASIBILITY_AND_INTEGRATION_RESEARCH.md  # Vendor capability research
    ├── PHILIPPINES_SMS_COMPLIANCE.md            # PH SMS/privacy research register
    ├── RTS_BASELINE_DATA_REQUIREMENTS.md        # Baseline dataset specification
    ├── FEASIBILITY_DECISION.md                  # GO / NO-GO per subsystem
    ├── ANDROID_GATEWAY_REFERENCE_RESEARCH.md   # TextBee vs SMS Gate comparison
    ├── ANDROID_GATEWAY_IMPLEMENTATION.md       # Build, install, register, test
    ├── ANDROID_GATEWAY_VALIDATION_REPORT.md    # Audit, build attempt, safety review
    ├── ANDROID_GATEWAY_BUILD_PREREQUISITES.md  # Exact toolchain to build the APK (V-BUILD)
    ├── ANDROID_GATEWAY_VERIFICATION_REGISTER.md # 21 open NEEDS VERIFICATION items
    ├── ANDROID_GATEWAY_DEVICE_CHECKLIST.md     # A–Z physical device tests (stage 1)
    ├── GATEWAY_TEST_ENVIRONMENT_LOG.md         # Carrier/device/Android/SIM per run
    ├── SMART_VERIFICATION_CHECKLIST.md         # SMART-only; a Globe/DITO run closes nothing here
    └── HOSTINGER_DEPLOYMENT.md                 # Slices 9–10: rts.velotix.eu setup, live-loop test, Pancake sync
```

Two application modules exist. The first is `android-gateway/` — the MVP SMS transport
gateway. It contains **no RTS business logic**: no scoring, no classification,
no Pancake or J&T integration, no AI, no order or customer records. See
[`docs/ANDROID_GATEWAY_IMPLEMENTATION.md`](docs/ANDROID_GATEWAY_IMPLEMENTATION.md).

```
android-gateway/
├── gateway-core/   Pure Kotlin/JVM. Dedup, expiry, retry, pacing, boundary
│                   guard. 113 unit tests; no Android SDK required.
└── app/            Android adapters: Room, SmsManager, WorkManager, OkHttp,
                    Keystore, one dataSync foreground service, diagnostic UI.
```

The second is `cloud/` — the gateway's cloud bootstrap in Kotlin: device
enrolment, P-256 proof-of-possession authentication, and heartbeat.

**It is no longer a deployment target.** `web/` is the backend the device talks
to. `cloud/` is kept as the **executable reference and contract oracle**: it is
what the PHP was ported from, and its tests encode behaviour the PHP reproduces.
Do not deploy it separately. Whether it stays permanently as a cross-language
reference or is retired is an open decision.
See [`docs/adr/ADR-001-cloud-bootstrap.md`](docs/adr/ADR-001-cloud-bootstrap.md)
and [`docs/CLOUD_BOOTSTRAP_DEPLOYMENT.md`](docs/CLOUD_BOOTSTRAP_DEPLOYMENT.md).

The third is `web/` — **the RTS Prevention Platform itself**, and the backend the
Android gateway talks to: the dashboard, orders, customers, the risk model, the
SMS workflows, and the full gateway API. It talks to an `SmsTransport` port,
never to a phone, so the whole application is developed and tested against an
in-memory fake. Runs on PHP with no framework.

```
web/
├── src/Domain/          Pure logic: lifecycle rules, risk model, messaging types
├── src/Application/     Wiring, the single send pipeline, controllers
├── src/Infrastructure/  PDO repositories, the fake and gateway transports, HTTP
├── templates/           Plain PHP templates, every value escaped
├── tests/               853 tests: unit, integration, and contract parity
├── public/              The only web-reachable directory (index.php, .htaccess)
└── env.production.example  Names of the variables a deployment sets in .env
```

The operator screens require staff sign-in; the customer review form and the
gateway API are the only public routes. `php bin/console help` lists the
operator commands, including `install`, `doctor`, `staff:add` and
`test-order`.

See [`docs/RTS_WEB_APPLICATION_PLAN.md`](docs/RTS_WEB_APPLICATION_PLAN.md) for
the audit, the domain model and the slice plan.

```
cloud/
├── domain/   The four endpoints, transport-free and clock-injected
├── http/     JDK HttpServer, contract headers, idempotency replay
├── crypto/   P-256 parsing, SHA256withECDSA verification, hashing
└── store/    Repository interface + journaled implementation
```

---

## Next steps

Slices 1–9 are complete. Slice 9 is live at `https://rts.velotix.eu` with the
gateway enrolled on the SMART SIM. Live tests 5.1–5.3 passed on real radio,
staff phones only, and `SMS_ALLOW_SEND` is closed again
([`docs/HOSTINGER_DEPLOYMENT.md`](docs/HOSTINGER_DEPLOYMENT.md) §8).

**Slice 10 — reading orders from Pancake POS, read-only — is deployed and
syncing (2026-12-14).** What remains is the owner's, in
[`docs/HOSTINGER_DEPLOYMENT.md`](docs/HOSTINGER_DEPLOYMENT.md) §9:

1. Deploy the new release and create a read-only, IP-restricted shop API key
   in POS; put it in the server's `.env` only.
2. `pancake:shops`, then `pancake:probe`: check the COD amounts against the
   POS screen before anything is imported.
3. `pancake:start`, then a cron job for `pancake:sync`.
4. End-to-end test: a Pancake order addressed to the staff phone.
   Since 2026-12-14 the customer is texted on Pancake's own statuses: New
   (received), Pending Shipment (packed) and Shipped (with the J&T number;
   J&T's texts take over after that) (§9.8). Re-run the test one status per sync.
   A cancelled order (D7, decided) gets one closing text inviting a reply
   to order again, and nothing after it. No text ever carries a link (§9.9).
5. **Send the SMART enquiry** ([`docs/SMART_VERIFICATION_CHECKLIST.md`](docs/SMART_VERIFICATION_CHECKLIST.md)).
   Customers are reached only after its answer and the owner's decision to
   widen `SMS_RECIPIENT_SCOPE`.
6. Decide how cancelled, deleted and partially returned Pancake orders are
   modelled (D7, U4).

**Slice 11 — staff screens for a team (2026-12-14).** Address check with the
new `ADDRESS_UNCLEAR` signal; an "Ask customer to confirm" text whose `OO`/`YES`
reply brings the risk to None; Pancake-style order tabs, filters and sorting,
including by store; stores linked from Pancake order sources, whose names lead
the texts; templates edited in the platform; conversation buttons and staff
replies; Viewer/Agent/Supervisor/Admin accounts with an activity log; a phone
layout. Owner steps: [`docs/HOSTINGER_DEPLOYMENT.md`](docs/HOSTINGER_DEPLOYMENT.md) §10.

**Slice 11 revision (owner's feedback, 2026-12-14).** A store's source is now
just the Facebook page or account name; older source kinds are cleared once on
`install`. The staff screens take the Velotix look (palette, Outfit font and
logo, all served from this site), use the full width of the screen at every
size, and speak plain language: a "What to do next" list on each order, a
to-do on the dashboard, filter chips, help notes and icons. No function was
removed. Owner steps: §10.6.

**To-do and old checkout names (2026-12-14).** The dashboard to-do lists jobs
most urgent first, with the orders or customers in each. An admin can clear the
platform's stored orders from a page name no longer used (Stores screen, or
`orders:clear-source`): Pancake is untouched, orders with customer contact and
all audit stay, and the sync does not bring cleared orders back. Owner steps:
`docs/HOSTINGER_DEPLOYMENT.md` §10.7.

**Owner controls (2026-12-14).** The Safety screen is one choice: Live (texts
to every customer; admin only, typed out, and the owner's decision) or Test mode
(texts to the staff test phones only). Test phones, SIMs and reading Pancake
have their own boxes; every change is logged. Every search box suggests stored
data once something is typed;
customers have their own page with order history and returns; template screens
show no version numbers and the store name variable is `{{store_name}}`;
automations have an on/off switch, show recent results, take extra rules and can be tried on an order
without sending. Owner steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.8.

**Private texts (2026-12-15).** Each store has a "Hide product names in texts"
switch, off for every store; switched on, that store's texts say "1 item"
instead of the product. Owner steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.10.

**Two texts on (2026-12-15).** Only the first text and the shipped text are on
after `install` (unless staff changed one); SMS templates and Automations list
On and Off apart; supervisors create texts and automations on those screens;
texts waiting to go are kept in the current wording by themselves (§10.14). Owner steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.11.

**Texts by area (2026-12-15).** Every text has a Tagalog wording (Luzon,
Palawan) and an English one (the Visayas, Mindanao, Romblon, Marinduque,
Masbate, and unknown provinces); each area and each customer can be switched.
Any text or automation can be removed, built-in ones restored; an admin can
texts cancelled earlier are queued again with the new wording where they still
fit the order. Owner steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.12.

**Sorting by heading (2026-12-15).** On Orders, click Order, Risk, To collect
or Placed to sort; click again to reverse. Phones get the same buttons above
the list. Owner steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.13.

**Messages, and waiting texts in the current wording (2026-12-15).**
Conversations and Texts sent are one Messages screen: a paged table of
customers; a row opens that customer's texts both ways, with every text's
status. Texts still
waiting to go take the current wording by themselves at `install` and every
Pancake sync; the "cancel queued" and "send again" buttons are gone. Owner
steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.14.

**Held texts go out (2026-12-15).** A text held while sending was off, in
test mode, or with no phone connected is handed to the phone by itself once
the gates allow it, if under a day old; older ones on Messages › Outbox ›
"Send waiting texts now". The Outbox says why each text waits. Owner steps:
`docs/HOSTINGER_DEPLOYMENT.md` §10.16.

**Outbox actions, Pancake re-check, replies that need no answer (2026-12-15).**
The Outbox is a table with tick boxes, **Send now** and **Don't send**; each
text says where it is. The Pancake sync now takes Pancake's address, amount and
name, re-reads open orders every run, and closes cases on cancelled orders
(`pancake:recheck <id>` reads one at once). "Ok", "noted", "salamat po" and
their shortcuts, sent to an automatic text, stay out of Needs reply and do not
confirm the order; questions still need a reply. Staff can text any customer.
Owner steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.17.

**Recycle bin (2026-12-15).** Switched-off texts can be removed (with the
switched-off automations that send them). Removed texts and automations wait in
a recycle bin to be restored as they were or deleted for good. The Outbox has a
select-all box. Owner steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.18.

**First texts, saved texts, keywords, cancel to-do (2026-12-15).** "Ask
customer to confirm" works again. A first text that could not be made (no
address yet) or was stopped because the order moved on is made later, until
the parcel ships; each order says why it has no first text, and
`texts:missing` lists them. Staff can send any saved text by hand from
Messages, supervisors can teach the reply reader new words, and a customer's
cancel request becomes an urgent "Cancel order … in Pancake POS" to-do. Owner
steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.19.

**Address check (2026-12-15).** A separate "Address check (sent by staff)"
text asks the customer to confirm only the delivery address. Orders whose
address looks unclear or is missing a part get a "Confirm the address" to-do
and a button on the order page that shows the text first; a YES clears an
unclear address. Owner steps: `docs/HOSTINGER_DEPLOYMENT.md` §10.20.

**One action bar (2026-12-15).** Orders and Messages share Ask to confirm
(order or address, previewed), Send a saved text and Mark as confirmed. The
order page flags the reasons beside the order details instead of a separate
card. §10.21.

**Fewer repeats (2026-12-15).** What to do no longer repeats what the buttons
do, no panel is open when a page loads, and reply keywords are added at the
bottom of Automations instead of a screen of their own. §10.22.

**Owner's feedback (2026-12-21).** The order page shows the whole
conversation, both sides in time order; the to-do quotes the customer's last
text; every row has a customer name (the screens used to load only the first
500 customers); priority customers (a delivered order, or set by hand) have a
badge and a filter; Messages searches the words of texts by date; the first
text drops the item and asks about the address alone; shipped orders get a J&T
step instead of "cancel before it ships"; cases close once their order ends.
§10.23.

**Paragraphs in texts (2026-12-30).** A line break typed into a wording or a
staff reply reaches the customer (one empty line at most between paragraphs),
and every text bubble shows it. §10.24.

Still open from the feasibility pass: the WebCake compatibility test, the RTS
baseline, legal review (§13), and porting the schema to MySQL before volume
grows.

---

## Contributing

- Never commit `.env`, credential files, private keys, or exported customer data.
- Run a secret scan before pushing if you have touched configuration.
- If you believe a secret was committed, treat it as leaked: rotate the
  credential first, then clean history.

## License

Not yet specified.
