# RTS Prevention Platform

A platform for reducing **RTS (Return-to-Sender)** losses on cash-on-delivery
e-commerce orders — by scoring order risk before dispatch, confirming intent
with the customer, and tracking courier outcomes back into the order system.

> **Status: pre-implementation.** This repository currently contains project
> scaffolding only — documentation, environment templates, and safety rules.
> No application code has been written yet.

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
├── CLAUDE.md        # Working agreement, safety rules, architecture intent
├── README.md        # This file
├── .env.example     # Environment variable names (no values, ever)
└── .gitignore       # Credential, log, and local-artifact exclusions
```

Application directories will be added once the stack is agreed.

---

## Next steps

1. Choose the technology stack (runtime, framework, datastore).
2. Define the canonical order + customer data model.
3. Specify the risk-scoring signals and their weights.
4. Build integration adapters behind interfaces, each with a mock/sandbox
   implementation used by default.
5. Add CI (lint, tests, secret scanning) before the first feature merges.

---

## Contributing

- Never commit `.env`, credential files, private keys, or exported customer data.
- Run a secret scan before pushing if you have touched configuration.
- If you believe a secret was committed, treat it as leaked: rotate the
  credential first, then clean history.

## License

Not yet specified.
