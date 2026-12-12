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
    └── HOSTINGER_DEPLOYMENT.md                 # Slice 9: rts.velotix.eu setup and the live-loop test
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

Slices 1–8 of the web application are complete, and the gateway app has been
installed and launched on the production handset (vivo V2246, SMART SIM —
`docs/GATEWAY_TEST_ENVIRONMENT_LOG.md`, RUN-2026-12-10-A).

**Slice 9 — hosting and the live-loop test — is code-complete and not yet
deployed.** It added staff sign-in, a staff-numbers-only send allowlist, a
`test-order` command and gateway 0.2.0. What remains is the owner's:

1. **Provision Hostinger** for `rts.velotix.eu` with SSH, PHP 8.3 and SSL, then
   follow [`docs/HOSTINGER_DEPLOYMENT.md`](docs/HOSTINGER_DEPLOYMENT.md).
2. **Run live test 5.1** (inbound only, no sending): a staff phone texts the
   SMART number and the order's risk and intervention change on screen.
3. **Send the SMART enquiry** ([`docs/SMART_VERIFICATION_CHECKLIST.md`](docs/SMART_VERIFICATION_CHECKLIST.md)).
   Its answer, plus the owner's written OK, is what allows live test 5.2
   (one awareness SMS to a staff phone).
4. **Obtain the Pancake API documentation** — slice 10 cannot start without it.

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
