# RTS Prevention Platform — web application

The product. The Android SMS gateway is transport underneath it.

## Run it locally

Requires PHP 8.2+ (8.4 works) with `pdo_sqlite`, and Composer. Nothing else -
no Android device, no hosting, no credentials.

```bash
cd web
composer install
php bin/console migrate
php bin/console seed          # synthetic demo orders
php -S localhost:8000 -t public
```

Then open **http://localhost:8000**

## Tests

```bash
php vendor/bin/phpunit
```

## Commands

| Command | What it does |
| --- | --- |
| `php bin/console migrate` | Creates the schema |
| `php bin/console seed` | Loads synthetic demo orders |
| `php bin/console templates` | Shows the stored SMS templates and their variables |
| `php bin/console automations` | Shows the stored automations, their conditions and actions |
| `php bin/console runs` | Shows the most recent automation runs |
| `php bin/console dry-run <order_id> [TRIGGER]` | Evaluates automations against a real order, executing nothing (§8.7) |
| `php bin/console inbound <+63…> "<message>"` | Classifies a reply and prints the decision, including what was refused |
| `php bin/console review-link <order_id>` | Mints a review token and prints its URL — **once** |
| `php bin/console changes` | Shows the pending change-request queue |
| `php bin/console audit` | Shows the immutable change audit |
| `php bin/console interventions` | Shows the open intervention queue |
| `php bin/console gateway:issue-code --business B --label L --msisdn +63…` | Issues a single-use enrolment code — printed **once** |
| `php bin/console gateway:devices` | Lists enrolled devices |
| `php bin/console gateway:activate <device_id> [operator]` | Activates a device. Only ACTIVE devices may send |
| `php bin/console gateway:suspend <device_id> [reason]` | Suspends, and revokes its tokens |
| `php bin/console gateway:revoke <device_id> [reason]` | Revokes, and revokes its tokens |
| `php bin/console conversations` | Shows the recent conversation threads |
| `php bin/console assess` | Re-derives signals for every order and rescores it |
| `php bin/console drain` | Pulls delivery events and inbound messages from the transport |
| `php bin/console gates` | Prints the safety flags and the active transport |

`dry-run` is how an automation is reviewed before it is enabled. It uses a
separate executor that holds no dispatcher, no repositories and no transport, so
it cannot send or write anything even if a branch were wrong.

`inbound` is the fastest way to see the central rule at work: a message reading
`CANCEL` produces an intervention a person must approve and prints
`REFUSED  the order is NOT cancelled`. Classification describes what the
customer appears to want; it never authorises anything.

`review-link` prints a customer URL once and never again — only the hash of the
token is stored, so there is nothing to print a second time. Open it to see the
customer form; submit a correction and it appears in `changes` as a proposal,
not as a change. It becomes a change only after a person approves it and it is
applied, and `audit` shows the before and after.

## The Android SMS gateway

This application **is** the backend the gateway talks to — not a separate cloud
product. Four endpoints under `/v1/`:

```
POST /v1/devices/enrol            an enrolment code for a device record
POST /v1/gateway/auth/challenge   a single-use nonce
POST /v1/gateway/auth/token       a P-256 proof for a short-lived token
POST /v1/gateway/heartbeat        device health; returns config and commands
```

Authentication is proof-of-possession of a key the handset generated inside its
Keystore and cannot export. There is no permanent bearer credential anywhere in
the design.

**The device requires HTTPS with a publicly trusted certificate and pins it**,
so a handset cannot talk to `php -S localhost:8000`. That is deliberate and is
not worked around here; see
[`../docs/GATEWAY_BACKEND_PHP.md`](../docs/GATEWAY_BACKEND_PHP.md) §6 for the
options.

## Safety

`SMS_ALLOW_SEND` is closed and the transport is the in-memory fake. Messages are
written to the outbox and never transmitted; `php bin/console gates` shows the
current state, as does the **Safety** screen.

The gates fail closed: a flag that is missing, empty or misspelled is treated as
the safe value.

`PANCAKE_ALLOW_WRITES` is closed too, so an applied correction updates the
platform's own copy of an order and nothing else. The audit row says so rather
than implying the seller's system agrees.

## Layout

```
src/Domain/         Pure logic - lifecycle rules, risk model, templates,
                    automation conditions, inbound classification, the action
                    policy, review tokens and change requests. No I/O, no
                    clock, no framework.
templates/review_*  The customer-facing form. Its own standalone layout, no
                    scripts, nothing loaded from a third party.
src/Application/    Wiring, the send pipeline, controllers.
src/Domain/Gateway/  The gateway contract - device status, error codes,
                    P-256 verification. Ported from the Kotlin bootstrap,
                    which remains the executable specification.
src/Infrastructure/ Adapters - PDO repositories, the fake transport, HTTP.
templates/          Plain PHP templates. Every value is escaped.
public/             The only web-reachable directory.
```

See [`../docs/RTS_WEB_APPLICATION_PLAN.md`](../docs/RTS_WEB_APPLICATION_PLAN.md).
