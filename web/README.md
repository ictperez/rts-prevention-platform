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
| `php bin/console interventions` | Shows the open intervention queue |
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

## Safety

`SMS_ALLOW_SEND` is closed and the transport is the in-memory fake. Messages are
written to the outbox and never transmitted; `php bin/console gates` shows the
current state, as does the **Safety** screen.

The gates fail closed: a flag that is missing, empty or misspelled is treated as
the safe value.

## Layout

```
src/Domain/         Pure logic - lifecycle rules, risk model, templates,
                    automation conditions, inbound classification and the
                    action policy. No I/O, no clock, no framework.
src/Application/    Wiring, the send pipeline, controllers.
src/Infrastructure/ Adapters - PDO repositories, the fake transport, HTTP.
templates/          Plain PHP templates. Every value is escaped.
public/             The only web-reachable directory.
```

See [`../docs/RTS_WEB_APPLICATION_PLAN.md`](../docs/RTS_WEB_APPLICATION_PLAN.md).
