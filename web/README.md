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
| `php bin/console drain` | Pulls delivery events and inbound messages from the transport |
| `php bin/console gates` | Prints the safety flags and the active transport |

## Safety

`SMS_ALLOW_SEND` is closed and the transport is the in-memory fake. Messages are
written to the outbox and never transmitted; `php bin/console gates` shows the
current state, as does the **Safety** screen.

The gates fail closed: a flag that is missing, empty or misspelled is treated as
the safe value.

## Layout

```
src/Domain/         Pure logic - lifecycle rules, risk model, messaging types.
                    No I/O, no clock, no framework.
src/Application/    Wiring, the send pipeline, controllers.
src/Infrastructure/ Adapters - PDO repositories, the fake transport, HTTP.
templates/          Plain PHP templates. Every value is escaped.
public/             The only web-reachable directory.
```

See [`../docs/RTS_WEB_APPLICATION_PLAN.md`](../docs/RTS_WEB_APPLICATION_PLAN.md).
