# Hostinger deployment and live-loop test (slice 9)

| | |
| --- | --- |
| **Version** | 1.0 |
| **Date** | 2026-12-12 |
| **Hostname** | `rts.velotix.eu` (chosen 2026-12-12; changing it needs a new gateway APK) |
| **Status** | **Live since 2026-12-12.** Gateway enrolled and ACTIVE; live test 5.1 passed. See §8 for what the first deploy found |

This document covers putting the RTS web application on Hostinger shared hosting under
`velotix.eu`, so that the Android gateway on the vivo phone can reach it. It then covers the
first live test with staff phones: a reply comes in, the platform reacts, and nothing reaches a
customer.

Statements about Hostinger below are marked **CHECK** where they come from general knowledge
rather than from Hostinger's own documentation or the owner's account. Confirm each one in
hPanel before relying on it (CLAUDE.md §20.5).

---

## 1. What has to be true before anything is uploaded

| # | Requirement | Why |
| --- | --- | --- |
| H1 | A Hostinger plan with **SSH access** — **CHECK**: believed to be Premium/Business and above, not the entry plan | The first staff account is created with `php bin/console staff:add`, which reads the password from the terminal. There is deliberately no web page that creates the first account |
| H2 | **PHP 8.3** selected for the site (8.2 minimum) — **CHECK** in hPanel → PHP Configuration | The code uses PHP 8.2+ syntax |
| H3 | PHP extensions **pdo_sqlite**, **mbstring**, **openssl** enabled — **CHECK**; `doctor` (§4) verifies | SQLite is the database; openssl verifies the gateway's signatures |
| H4 | A subdomain **`rts.velotix.eu`** with a **free SSL certificate** active — **CHECK** that Hostinger's SSL covers subdomains | The phone trusts only publicly trusted certificates. Without HTTPS the gateway cannot connect and staff cannot sign in (the cookie is `Secure`) |
| H5 | The subdomain's **document root can point at `rts-app/public`** — **CHECK**; §3.3 has a fallback if it cannot | Only `public/` may be reachable from the web. `src/`, `.env` and the database must not be |

### Why SQLite and not MySQL

Hostinger offers MySQL/MariaDB, and the plan (D1) named MySQL for production. **The current
schema does not run on MySQL or MariaDB.** It uses `TEXT PRIMARY KEY` (MySQL needs a key length)
and `INSERT … ON CONFLICT … DO UPDATE` (SQLite/PostgreSQL syntax, not MySQL's). Porting it is real
work and needs testing against a MySQL server, so the application now refuses a `mysql:`
`DATABASE_URL` at startup, with a message saying why, rather than failing on the first write.

SQLite is enough for the live test and the first weeks: one gateway phone polling every 15–60
seconds, a few staff browsers, and a database that fits in one file. The file lives **outside**
the document root. The port to MySQL is recorded as open work in `RTS_WEB_APPLICATION_PLAN.md`
and should happen before volume grows or a second web server is needed.

---

## 2. Folder layout on the server

```
/home/<account>/                      ← your Hostinger home directory (shown in hPanel / SSH)
├── rts-app/                          ← the contents of the repository's web/ folder
│   ├── public/                       ← the ONLY folder the web server serves
│   │   ├── index.php
│   │   └── .htaccess
│   ├── src/  templates/  bin/  vendor/
│   └── .env                          ← created on the server, never uploaded from git
└── rts-data/
    └── rts.sqlite                    ← created by `install`; back this up
```

`<account>` is the account's home directory (often a `u` followed by digits). It appears in the
SSH prompt and in hPanel. Use the full path everywhere below.

---

## 3. Steps

### 3.1 Upload the application

1. Take the release archive `rts-web-<commit>.zip` (it already contains `vendor/`, so Composer is
   not needed on the server).
2. Upload the zip to the **home directory itself** and extract it there. The zip already
   contains the `rts-app/` folder, so extracting it inside a folder you created yourself would
   give `rts-app/rts-app/`. Afterwards `~/rts-app/public/index.php` must exist. Over SSH:
   `cd ~ && unzip -o rts-web-<commit>.zip`.
3. Create `rts-data` beside it (not inside `rts-app/public`): `mkdir -p ~/rts-data`.

### 3.2 Create the configuration file

Over SSH:

```bash
cd ~/rts-app
cp env.production.example .env
chmod 600 .env
nano .env
```

Fill in **only** these for the first deploy:

| Variable | Value |
| --- | --- |
| `DATABASE_URL` | `sqlite:/home/<account>/rts-data/rts.sqlite` |
| `SMS_TRANSPORT` | `GATEWAY` |
| `GATEWAY_BUSINESS_ID` | `biz_main` |
| `SMS_RECIPIENT_ALLOWLIST` | the staff phone(s) used for testing, comma-separated, e.g. `09XXXXXXXXX` — **never a customer's** |

Leave `SMS_ALLOW_SEND`, `SMS_RECIPIENT_SCOPE`, `PANCAKE_ALLOW_WRITES`, `JNT_ALLOW_BOOKING` and
`AI_ALLOW_ACTIONS` **empty**. Empty means closed. The first test (§5.1) needs no gate open.

### 3.3 Point the subdomain at `public/`

hPanel → Domains → Subdomains → `rts` on `velotix.eu` → set the document root to
`/home/<account>/rts-app/public`.

**If hPanel only allows a folder inside `public_html`**, use that folder as a thin shim
instead. *Confirmed 2026-12-12 on the owner's Unlimited plan: hPanel put the subdomain at
`~/domains/velotix.eu/public_html/rts`, so the shim is what this deployment uses.*

1. Let hPanel create the subdomain folder (for example `public_html/rts`).
2. Put exactly two files in it:
   - `index.php` containing only:
     ```php
     <?php require '/home/<account>/rts-app/public/index.php';
     ```
   - a copy of `rts-app/public/.htaccess`.
3. Nothing else from `rts-app` goes under `public_html`.

Then enable SSL for `rts.velotix.eu` in hPanel → Security → SSL, and wait until
`https://rts.velotix.eu/login` shows the sign-in page.

> **Setting up the hosting can repoint the main domain.** On 2026-12-12, Hostinger's "set up
> website" wizard attached the plan to `velotix.eu` itself, so the bare domain began showing
> Hostinger's "Coming soon" page instead of redirecting to the business's main site. Only
> `rts.velotix.eu` needs this hosting. If a redirect from `velotix.eu` is restored later and it
> is done with a rule in `public_html/.htaccess`, check afterwards that `rts.velotix.eu/login`
> still loads: the subdomain's folder sits inside `public_html`, so that file's rules also
> apply to it.

### 3.4 Install, add yourself, check

```bash
cd ~/rts-app
php bin/console install
php bin/console staff:add you@yourdomain.example
php bin/console doctor
```

`staff:add` asks for the password twice without showing it (12 characters minimum). `doctor`
must print no `FAIL`. Then sign in at `https://rts.velotix.eu/login`.

> If `php` on the SSH command line is a different version from the site's PHP (CHECK — shared
> hosts sometimes differ), `doctor` will say so in its first line. Use the versioned binary
> Hostinger provides, for example `/opt/alt/php83/usr/bin/php`, if needed.

### 3.5 Back up the database

`rts-data/rts.sqlite` is the platform's whole memory: templates, orders, conversations,
interventions, gateway devices. Download a copy after the live test and before every
redeploy. **CHECK** whether Hostinger's own backups include files outside `public_html`.

---

## 4. Enrol the phone

1. Install gateway **0.2.0** on the vivo (over adb, as before — Play Protect blocks the file
   manager install). It replaces 0.1.0 and keeps its permissions.
2. Open it. The banner is now **red — NOT OPERATING** until it is enrolled; that is correct.
   On first start it deletes any texts version 0.1.0 stored before enrolment.
3. On the server, issue an enrolment code for the SMART number:
   ```bash
   php bin/console gateway:issue-code --business biz_main --label vivo-v2246 --msisdn +639XXXXXXXXX
   ```
   It prints the code once.
4. Type the code into the app. Then activate it on the server:
   ```bash
   php bin/console gateway:devices
   php bin/console gateway:activate <device_id> <your name>
   ```
5. The banner turns green within a minute. `gateway:devices` shows a recent heartbeat.

From this point the phone keeps every incoming text until the server confirms it received it,
including texts that arrive while the phone has no data.

---

## 5. The live-loop test

All three tests use **staff phones only**. Nothing in them can reach a customer: the only
customer-shaped record is a test order whose number must be on `SMS_RECIPIENT_ALLOWLIST`, and
`test-order` refuses any other number.

### 5.1 Inbound — a reply changes the order's risk (no sending, can run now)

| Step | Action | Expected |
| --- | --- | --- |
| 1 | `php bin/console test-order --phone 09XXXXXXXXX --name "Staff Test"` (a staff phone **other than** the SMART SIM) | Prints an `ord_test_…` id; the awareness message is `QUEUED` and **not sent** (gate closed) |
| 2 | From that staff phone, text the SMART number: `Wala ako sa bahay bukas` | — |
| 3 | Within a minute, open `https://rts.velotix.eu/conversations` | The message appears, matched to the test order |
| 4 | Open the order | Intent `CUSTOMER_UNAVAILABLE`, risk **HIGH**, an open `RESCHEDULE_DELIVERY` intervention, and a recorded refusal saying no delivery was rescheduled |
| 5 | Turn the vivo's mobile data off, send a second text, wait, turn data back on | The second text arrives on the server after reconnection — offline capture works |

This proves the whole inbound path on real radio: SIM → gateway → HTTPS → classification →
risk → intervention.

### 5.2 Outbound — the awareness SMS reaches a staff phone (needs two approvals)

**Do not run until both are true:**

1. SMART has answered the written enquiry (`SMART_VERIFICATION_CHECKLIST.md`): fair-use limits
   for a prepaid SIM sending transactional messages, and whether replies cost the customer.
2. The owner has written, in the repository or to the developer, an explicit instruction to
   open `SMS_ALLOW_SEND` for staff numbers (CLAUDE.md §3.1.2).

Then set `SMS_ALLOW_SEND=true` in `.env` — **leave `SMS_RECIPIENT_SCOPE` empty** — and create
a new test order. Expected: the staff phone receives one `VELOTIX: Hi Staff Test, your order
ord_test_… is confirmed…` message (two SMS segments), and the order's outbox shows `SENT`, then
`DELIVERED` if the network returns a delivery report. Any order for any other number stays
`QUEUED`. Close the gate again afterwards unless the next test follows immediately.

### 5.3 Contextual reply — "Yes" means yes only in context

Reply `Yes` to the message received in 5.2. Expected: classified `ORDER_INFORMATION_CORRECT`
because the last message actually sent invited that reply; `NOT_CONFIRMED` clears; no
intervention.

The opposite case can be checked during 5.1, with the gate still closed: reply `Yes` to the
test order whose awareness message was only queued. Expected: `NEEDS_HUMAN_REVIEW` and no
change to risk. A message held in the outbox asked the customer nothing, so a `Yes` cannot be
answering it (fixed 2026-12-12; before that it was read as a confirmation).

---

## 6. What this deployment deliberately does not do

- **Reach customers.** `SMS_RECIPIENT_SCOPE=ALL_CUSTOMERS` is a separate, later decision that
  needs the SMART answer, the owner's written approval and the §13 compliance review.
- **Connect to Pancake or J&T.** Slice 10, once their API documentation is in hand (U1–U7).
- **Run on MySQL.** See §1.
- **Pin the server certificate in the app.** The debug build does not pin. A Let's Encrypt
  certificate usually changes key on each renewal, so pinning the leaf would break the gateway
  every ~90 days; if pinning is wanted for a release build, pin the issuing intermediate plus a
  backup.

## 7. Undo

- Stop all sending at once: clear `SMS_ALLOW_SEND` in `.env` (takes effect on the next request).
- Stop the phone: `php bin/console gateway:suspend <device_id> "reason"`.
- Lock staff out: `php bin/console staff:disable <email>` ends every session for that account.
- Take the site down: remove the subdomain's document root or rename `rts-app/public`.

---

## 8. First deploy, 2026-12-12: what happened

| Item | Finding | Resolution |
| --- | --- | --- |
| Plan | Unlimited; SSH works on port 65002 | — |
| Server | Singapore data centre (hostname `sg-nme-web502`; confirmed by the owner in hPanel) | Recorded in CLAUDE.md D2; cross-border question for the §13 review |
| PHP | CLI 8.3; `pdo_sqlite`, `mbstring`, `openssl` present; `doctor` all PASS after the staff account existed | — |
| Subdomain | Folder inside `public_html`, so the §3.3 shim is in use | — |
| Main domain | The setup wizard took over `velotix.eu` (previously a redirect to the main site). The owner accepted this for now | See the warning in §3.3 before restoring a redirect |
| `staff:add` | Printed the prompt and exited. Hostinger disables `shell_exec`, which hid typing; the fatal error was not displayed | `staff:add` now explains and gives a `read -rs … \| php bin/console staff:add` line (f60e927). That line is how the first account was created |
| Gateway token | A dummy bearer token reached PHP (`unknown token`, not `missing bearer token`). Not recorded: whether the server's `.htaccess` had already been patched by hand when that probe ran | The `.htaccess` copy and `REDIRECT_HTTP_AUTHORIZATION` fallback are in the code either way (362edfb) and ship in the next zip |
| Device "never seen" | Enrolment did not schedule the heartbeat; the phone stayed unseen until the app restarted, and could not learn it was ACTIVE | Force stop + reopen fixed it live. Code fixed in 96ee72a; ships in the next APK |
| Heartbeat cadence | Every ~15 minutes (WorkManager minimum), not 60 s | Expected; "last seen" can be up to 15 min old |
| Allowlist | First set to the gateway SIM's own number by mistake | Corrected to the staff test phone before the test order was created |

### Live test 5.1 result

Staff phone (Globe) → SMART SIM → gateway → `https://rts.velotix.eu`. The reply
`Wala ako sa bahay bukas` arrived within a minute, matched to `ord_test_…`:
`CUSTOMER_UNAVAILABLE` (0.85, KEYWORD) plus `DELIVERY_SCHEDULING`; risk **HIGH, 50.0** (customer
unavailable + not confirmed); `RESCHEDULE_DELIVERY` intervention OPEN; refusal recorded: *no delivery
was rescheduled: what the courier supports is UNKNOWN (U5, U7)*. Nothing was sent. **Passed.**

Step 5, offline capture: with the vivo's data off, a second staff text arrived on the SMART SIM;
it appeared on the server after data was turned back on. **Passed** (owner's observation,
2026-12-12). This is the first time the enrolled-device spool was exercised on real hardware.

`Yes` to an unsent message: classified `NEEDS_HUMAN_REVIEW` (0.80, KEYWORD), *rule oic_exact_0
needed context and there was none*, action `ROUTE_TO_STAFF`, no automated action. **Passed**:
the fix in 09691c4 behaves on the live system as it did in tests.

**Live test 5.1 is complete.** The inbound path is proven end to end on real radio. Next is 5.2,
which needs SMART's answer and the owner's written instruction (§5.2).

### Owner instruction for test 5.2

2026-12-12, in the development conversation, the owner wrote: **"run test 5.2 first"**. They had
just been told that this means running 5.2 before SMART's written answer arrives, for a single
message to the staff phone only. This instruction opens `SMS_ALLOW_SEND` for that test, with
`SMS_RECIPIENT_SCOPE` left empty so only the allowlisted staff number (`+63••••••9727`) can be
reached. It does not widen the scope to customers. It does not waive SMART's written answer,
which is still required before anything goes to a customer (U17). Close the gate again after
the test.

A message held while the gate was closed is **not** released when it opens: it stays `QUEUED` in
the outbox and was never put on the device's queue. Only orders created after the gate opens are
sent.

### Live tests 5.2 and 5.3 results (2026-12-14)

**5.2 Outbound: passed.** Before the test, `gates` showed `SMS_ALLOW_SEND true`,
`SMS_RECIPIENT_SCOPE` empty and recipient scope `ALLOWLIST – only +63••••••9727`. `test-order`
created `ord_test_9827cf18`; its `ORDER_CONFIRMATION` went onto the device queue. The text
arrived on the staff phone from the SMART SIM. The queue entry ended `DONE`, `leases:1`,
`DELIVERED`.

- **The message first sat at `QUEUED leases:0`.** The phone had not polled in the two days since
  5.1. Opening the gateway app on the vivo got it moving; the owner had not yet said whether a
  force stop was also needed. This points to vivo's background-app restrictions stopping the
  foreground service. Before real use, the app needs an unrestricted battery setting, and stale
  polling needs an alert (a device with no lease attempts while work is waiting).
- **A SMART delivery report came back** (`DELIVERED`). This is one observation on one message.
  It is evidence for the U16 delivery-report item on the SMART SIM, not yet a closed
  verification.

**5.3 "Yes" in context: passed.** The staff phone replied `Yes`. Classified
`ORDER_INFORMATION_CORRECT` (0.80, KEYWORD), *rule oic_exact_0 resolved against
ORDER_DETAILS_CONFIRMATION*; `NOT_CONFIRMED` cleared and risk went to **NONE, 0.0**; no
intervention. This is the mirror image of the 5.1 check, where the same word on an unsent
message went to a human.

**Gate closed again** right after: `gates` showed `SMS_ALLOW_SEND false`.

The live loop is now proven in both directions on real radio, staff phones only.
