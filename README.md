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
| **SMS gateway** | Pre-dispatch customer confirmation messages |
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
    └── IMPLEMENTATION_ROADMAP.md   # Phases, gate-opening plan, build sequence
```

Application directories will be added once the stack is agreed.

---

## Next steps

Phase 1 of [`docs/IMPLEMENTATION_ROADMAP.md`](docs/IMPLEMENTATION_ROADMAP.md).
In order:

1. **Choose the technology stack** — blocks all implementation.
2. **Research the unknowns in parallel:** Pancake API documentation, the J&T
   access path, WebCake's custom-HTML constraints, and the current RTS baseline.
   Each can invalidate a large design decision, and each is cheap to check now.
3. **Add CI** with lint, tests and secret scanning before the first feature merge.
4. **Build the domain core on mocks**, writing the safety test suite first.
5. **Awareness and verification before anything else** — that is where most
   preventable RTS lives.

---

## Contributing

- Never commit `.env`, credential files, private keys, or exported customer data.
- Run a secret scan before pushing if you have touched configuration.
- If you believe a secret was committed, treat it as leaked: rotate the
  credential first, then clean history.

## License

Not yet specified.
