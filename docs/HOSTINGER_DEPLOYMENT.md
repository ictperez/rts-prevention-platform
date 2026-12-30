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
- **Write to Pancake, or connect to J&T.** Slice 10 (§9) only *reads* Pancake orders;
  `PANCAKE_ALLOW_WRITES` stays closed and J&T waits for its documentation (U5–U7).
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
  5.1. Opening the gateway app on the vivo got it moving; no force stop was needed. This points to vivo's background-app restrictions stopping the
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

---

## 9. Slice 10: read orders from Pancake POS (read-only)

This connects the platform to the owner's Pancake shop **for reading only**. New orders become
platform orders, their status follows Pancake, and an order created after the start takes the
same awareness path as `test-order`. Nothing is ever written to Pancake: the client can only
issue GET requests, and `PANCAKE_ALLOW_WRITES` stays closed.

**What it does not change:** who can receive an SMS. With `SMS_RECIPIENT_SCOPE` empty, only the
numbers on `SMS_RECIPIENT_ALLOWLIST` can be reached. A real customer's awareness message is
created and held `QUEUED` in the outbox, and **is never sent later**, even after the scope is
widened. Widening it to customers waits for SMART's written answer (U17) and the owner's
decision.

### 9.1 Update the application

1. Back up the database first (§3.5): `cp ~/rts-data/rts.sqlite ~/rts-data/rts-before-slice10.sqlite`.
2. Upload the new `rts-web-<commit>.zip` to the home directory and extract it over the old one:
   `cd ~ && unzip -o rts-web-<commit>.zip`. The zip holds no `.env`, so your configuration is
   kept.
3. `cd ~/rts-app && php bin/console install && php bin/console doctor`. `install` adds the two
   new tables; it changes no existing data.

### 9.2 Create a read-only API key in Pancake POS

1. POS → **Settings → Apps → Webhook/API → API Key** → Add.
2. Give it **read-only** access (GET only) if offered, and restrict it to the server's IP if
   offered. The server's outgoing IP is shown in hPanel (CHECK where; it is usually on the
   hosting plan's overview page). An IP-restricted key that is used from anywhere else fails
   with error 114, which is the point.
3. **Do not paste the key into chat, email or a ticket.** It goes only into the server's `.env`.

### 9.3 Put the key in `.env` and find the shop

Over SSH:

```bash
cd ~/rts-app
nano .env
```

Set `PANCAKE_API_KEY=` to the key and `PANCAKE_ALLOW_READS=true`. Leave `PANCAKE_SHOP_ID` empty
for now. Save, then:

```bash
php bin/console pancake:shops
```

It prints each shop id and name the key can read. Put the right id into `.env` as
`PANCAKE_SHOP_ID=`.

### 9.4 Check the amounts before importing anything

```bash
php bin/console pancake:probe
```

It reads up to five orders changed in the last 7 days (`pancake:probe 30` for 30 days) and
prints, for each, the Pancake status and what the platform maps it to, `order_currency`, `cod`,
`total_price`, `money_to_collect`, and the COD amount the platform would show the customer.
Phones are masked; no names or addresses are printed.

**Open the same orders in the POS and compare the COD amounts.** They must match exactly. If the
platform shows 100 times too much or too little, stop and report it: the currency unit is
documented but has not yet been observed on a real shop.

The first two lines report whether Pancake reads the date window as seconds or milliseconds
(not documented). If it prints a `WARNING`, stop and report it.

### 9.5 Start, then schedule the sync

```bash
php bin/console pancake:start
php bin/console pancake:sync -v
```

`pancake:start` marks *now*: orders created after it get the awareness message (subject to the
gates); orders created before it are imported as history and never messaged. Running it again
changes nothing.

Then add a cron job: hPanel → **Advanced → Cron Jobs**, command

```
/usr/bin/php /home/<account>/rts-app/bin/console pancake:sync
```

every **5 minutes** to start with. CHECK in hPanel which PHP path the cron form expects and
the shortest interval the plan allows. The sync is quiet when nothing changed, prints a summary
when it did, and exits non-zero only when a read failed. Two runs never overlap (file lock in
`rts-data/`). `doctor` warns when no complete pass has happened for 15 minutes.

### 9.6 The end-to-end test (staff phone only)

1. In Pancake POS, create an order whose **delivery phone is the staff test phone** (the one on
   `SMS_RECIPIENT_ALLOWLIST`), cash on delivery, any item.
2. Wait for the next cron run, or run `php bin/console pancake:sync -v` yourself. The order
   appears on the dashboard as `ord_pk_<pancake id>`.
3. With `SMS_ALLOW_SEND` closed, its awareness message is held in the outbox. To send it, the
   gate must be open **before** the sync imports the order: open `SMS_ALLOW_SEND`, create the
   order, let the sync run, check the phone, close the gate again. This needs the owner's
   written instruction, as for test 5.2.
4. Change the order's status in Pancake (for example to Confirmed, then Shipped) and watch the
   platform order follow it after each sync.

### 9.7 Undo

- Stop reading: clear `PANCAKE_ALLOW_READS` in `.env` and remove the cron job.
- Revoke the key in POS → Settings → Apps → Webhook/API if it may have leaked. Rotate first,
  then tell the owner (CLAUDE.md §3.3).

### 9.8 Status texts to the customer (added 2026-12-14)

The owner asked that the customer hear about each move of the order, in Taglish. Each text, and
why it helps prevent RTS (CLAUDE.md §2):

| Pancake status | Platform state | Text (Taglish) | Why it prevents RTS |
| --- | --- | --- | --- |
| Confirmed (1), or Restocking / Printing / Purchased | `ORDER_CONFIRMED` / `ORDER_PROCESSING` | "confirmed na po … inihahanda na namin. Mag-reply lang po dito kung may kailangang baguhin." | Last easy point to fix the address or phone before packing. Sent once, even if both states pass |
| Packaging / Waiting for pick up (8, 9) | `ORDER_PACKED` | "naka-pack na po … Pakihanda po ang PHP … pagdating." | The customer has the cash ready: fewer "no money now" refusals |
| Shipped (2) | `COURIER_HANDOVER` | "naipadala na po … via J&T, tracking no. … sagutin ang tawag ng rider." | Prevents "unknown parcel" refusals and unanswered rider calls |
| Received / Collected money (3, 16) | `DELIVERED` | "na-deliver na po … May tanong? Mag-reply lang po dito." | Closes the loop; a customer who did not get it can say so |

The first text, sent when the order is created, now says **"we received your order"** instead
of "is confirmed" (owner's wording, 2026-12-14): the order is only received at that point, and
"confirmed" has its own text later. `install` rewords an unedited copy of the old first text as
version 2; a first text an administrator edited is left alone.

**Revised by the owner later the same day:** *"the status of orders should be from pancake POS.
New Order (From Landing) - Order Received text. Pending Shipment - Packed text. Shipped - Shipped
to courier text together with J&T tracking number. Wait for J&T message for the next update."*
So only three status texts are on: New → "we received your order", Pending Shipment (and
Packaging) → packed, Shipped → shipped, now ending *"Hintayin lang po ang text ng J&T para sa
susunod na update."* The Confirmed and Delivered texts in the table above are **off** (kept, so an
administrator can turn them on); `install` turns them off on a server that had them on, unless
someone changed them. Cancelled (§9.9) stays.

Rules built in:

- **Only after the awareness text.** An order gets status texts only if its awareness text was
  created on the platform. History from before `pancake:start` gets none.
- **Shipped needs the J&T tracking number** (Pancake `partner.extend_code`). If the order is
  marked Shipped in POS without a J&T booking, no Shipped text is sent (fails closed, recorded
  on the automation run).
- **Same gates.** With `SMS_ALLOW_SEND` closed, or to any number off the allowlist, the text is
  held `QUEUED` and never sent later.
- **Polling sees one status per sync.** If the order moves Confirmed → Shipped between two syncs,
  only the Shipped text goes. For the test, change one status per sync.
- Cancelled (6): see §9.9.

**Update steps** (with the new `rts-web-<commit>.zip`): back up the database
(`cp ~/rts-data/rts.sqlite ~/rts-data/rts-before-status-texts.sqlite`), upload and
`cd ~ && unzip -o rts-web-<commit>.zip`, then `cd ~/rts-app && php bin/console install && php
bin/console doctor`. `install` adds the four Taglish templates and five status automations if
they are missing; it changes nothing else.

**Re-run of the §9.6 test (staff phone only, owner's instruction of 2026-12-14):** open
`SMS_ALLOW_SEND`; create the order to the staff phone; `pancake:sync -v` (awareness text);
set Confirmed, sync (confirmed text); set Packaging, sync (packed text); ship through J&T so the
tracking number exists, sync (shipped text); close `SMS_ALLOW_SEND`. Delivered arrives days later;
with the gate closed by then, that text is held, not sent.

### 9.9 Cancelled orders (D7, decided by the owner 2026-12-14)

The owner wrote: *"make cancelled orders stop further texts. last text for cancelled orders
should have customers received like an invitation to just check out our website again if they
change their mind or if they want order in the future."*

What happens when Pancake shows **Canceled (6)**:

1. The order moves to `ORDER_CANCELLED`, a final state. A later status in Pancake (for
   example, un-cancelled and shipped) is recorded as an anomaly and texts nothing.
2. Texts for that order still waiting to go are stopped (marked `CANCELLED`). A text a phone
   has already picked up is left alone: it may be on its way.
3. The order's review link is switched off.
4. One closing text, Taglish: *"[Brand]: Hi [name], na-cancel na po ang order [no.]. Kung
   magbago ang isip ninyo o gusto ninyong umorder ulit, mag-reply lang po dito. Salamat po!"* Only for orders that got the first text, never to a customer who replied that
   they did not place the order, and the same send gates apply.

**No links in any text** (owner, 2026-12-14). A first version named the shop website; it was
replaced the same day with "mag-reply lang po dito". The renderer now refuses any template whose
wording contains a link or web address. CHECK before customers are reached:

- **§13:** the "order again" sentence looks forward to a future purchase. Whether that makes the
  message promotional under Philippine rules (and so needs marketing consent) is unverified.

Opt-out now also stops texts waiting in the phone gateway's queue, not only in the outbox (the
same mechanism as cancellation; before this, a text already queued for the phone could still be
sent after an opt-out).

### 9.10 Store name in texts (built in slice 11, 2026-12-14)

The owner: *"VELOTIX should be replaced with the store name. we have different stores. you can
get the store name in the pancake order using the webcake landing id/name."* Which field of a
Pancake order carries the store is not documented, so the platform does not guess: each order
records where Pancake says it came from (page, order source, landing account, ad source,
`p_utm_*`), and staff link those sources to named stores on the **Stores** screen. The linked
store's name then starts every text to that order's customer; an order linked to no store keeps
the default `VELOTIX`. See §10.

### Owner instruction for the Pancake end-to-end test (2026-12-14)

The owner wrote: *"yes, open sending to 0917 for the test"*. This authorises opening
`SMS_ALLOW_SEND` for the §9.6 test only, with `SMS_RECIPIENT_SCOPE` empty, so only the
allowlisted staff phone (+63••••••9727) can be reached, and closing it again straight after.
It does not authorise sending to customers. A customer order imported while the gate is open is
blocked by the allowlist and held in the outbox; held messages are never released later.

### Pancake end-to-end test result (2026-12-14)

**Awareness SMS from a real Pancake order: passed.** The owner created an order in Pancake POS
addressed to the staff phone; the sync imported it on the awareness path and the
`ORDER_CONFIRMATION` text arrived on the staff phone through the SMART gateway.

**Status following: not yet shown.** The owner moved the order to Confirmed, then Shipped, then
cancelled it, all between two syncs. Polling sees only the status at the moment it reads, so
the platform saw Canceled (6) directly; 6 has no approved mapping (D7), so it was recorded as
unknown and the order stayed `ORDER_CREATED`, as designed. To be re-run with one status change
per sync. Until D7 is decided, a cancelled Pancake order stays where it was on the platform.

## 10. Slice 11: staff screens for a team (2026-12-14)

The owner asked for: a smarter flagged-order view that checks the address, a button that asks a
high- or critical-risk customer to confirm (a confirming reply brings the risk to None), Pancake-
style filters and sorting including by store, templates editable in the platform, action buttons
on conversations, accounts for several operators, and screens that work on a phone.

### 10.1 What changed

- **Address check.** Each order's address is checked for missing parts, placeholder text
  (`n/a`, `wala`, `test`, `same`…) and for a street line a rider would struggle with (numbers
  only, just the barangay or city again, very short, or no house number and no landmark word such
  as blk, lot, purok, street, near, tapat). A missing part raises `INCOMPLETE_ADDRESS` as
  before; a complete but vague one raises the new, lighter `ADDRESS_UNCLEAR`. Both show on the
  order screen in plain words.
- **Ask customer to confirm.** On an order (and in its conversation) an agent can send the
  `ORDER_REVIEW` text "paki-confirm lang po … mag-reply lang ng OO o YES". At most three per
  order, twelve hours apart, never to an opted-out customer or a closed order. It goes through
  the same send gates as every other text: with sending closed it waits in the outbox. When the
  customer replies `OO`, `OPO`, `YES`, `TAMA` and similar **to that sent text**, the order is
  confirmed and the signals observed before the reply are cleared, so the risk falls to None
  unless something remains that a yes cannot fix. A reply never clears a denial ("hindi ako
  umorder"), a cancellation request, a pending correction or a missing address part, and a
  failure *after* the confirmation counts again. Staff can also record a confirmation made by
  phone call or chat.
- **Orders screen.** Status tabs in Pancake's words (New, Confirmed, Packing, Pending shipment,
  Shipped, Delivery failed, Delivered, Returned, Cancelled), search by order number, name, phone
  digits or waybill, filters for store, risk and date, "needs attention only", and sorting by
  newest, oldest, risk, amount, store or last update. Fifty per page.
- **Stores.** A Stores screen lists the sources seen on orders, most common first; a supervisor
  links each to a store. (Since §10.6 a source is the page or account name only.) A store name may hold letters, digits, spaces and `&'_-` only: a dot
  would put a web address in every text.
- **Templates.** A supervisor edits a template's wording on its own screen, sees a preview with
  sample values and the SMS part count, and saves. A save is a new version (who and when is
  recorded); a wording with a link or an unknown `{{variable}}` is refused.
- **Conversations.** Buttons: ask to confirm, customer confirmed, mark done / reopen, open the
  order, opt the customer out (with a confirmation tick), resolve or fail a case, and a free-text
  reply. A reply is limited to 300 characters, starts with the store name, may not carry a link,
  and goes through the send gates.
- **Accounts and roles.** Everyone signs in as themselves. Viewer: looks only. Agent: works
  orders and chats. Supervisor: also templates, stores and the activity log. Admin: also staff
  accounts. Nobody can demote or disable their own account. Every button press that changed
  something is written to an append-only activity log with the person's email.
- **Phone layout.** A top bar with a Menu button replaces the sidebar on narrow screens; tables
  become cards. Still no JavaScript: the pages keep their strict content-security policy.

### 10.2 Update the application

On your computer, in Command Prompt (the zip is in Downloads):

```
cd %USERPROFILE%\Downloads
scp -P 65002 rts-web-<version>.zip u870133341@37.44.245.104:~/
```

On the server (`ssh -p 65002 u870133341@37.44.245.104`):

```
cp ~/rts-data/rts.sqlite ~/rts-data/rts-before-slice11.sqlite
cd ~ && unzip -o rts-web-<version>.zip
cd ~/rts-app && php bin/console install && php bin/console doctor
```

`install` adds the new tables (stores, order source keys, the activity log) and the new
confirmation template; it changes no existing order. `doctor` must say PASS.

### 10.3 Record the stores of orders already synced

Orders synced before this release do not know their source yet. Read it once (GET only):

```
cd ~/rts-app && php bin/console pancake:stores-backfill
```

It checks up to 200 orders per run, pausing between reads; run it again if it says some are
left. Then open **Stores** in the platform, add each store by the name customers should see, and
link each source to its store. Open one of a source's orders in Pancake if unsure which store it
is.

### 10.4 Add the team

Open **Staff accounts** (admins only), add each person with their own email, a role and a
starting password of at least 12 characters, and tell them the password privately. They change
it under **My account**. Give Agent to people who answer customers, Supervisor to whoever edits
texts and stores, Admin to as few people as possible.

### 10.5 Undo

```
cp ~/rts-data/rts-before-slice11.sqlite ~/rts-data/rts.sqlite
```

then unzip the previous release over `~/rts-app`. The new tables are ignored by the old release.

### 10.6 Revision after the owner's feedback (2026-12-14)

The owner, on release `289f5ef`: *"Source should just be Account/page name. layout is cropped.
should be responsive and in full screen. make it more user-friendly and best in ux practices.
easily understandable but don't lessen the functions"*, and *"you can refer to our main website
for the color scheme and design"* (velotix.de).

What changed:

- **Store source = page name.** Each order now records one source: the Facebook page or account
  name Pancake gives (`account_name`, else the page's name from Pancake's page list). The other
  kinds shown before (order source, UTM, ads, ids) are gone. `install` clears them once; a store
  linked to an account name stays linked, a store linked to a page id moves to that page's name,
  and **every other link has to be made again** on Stores, now as one row per page.
- **Velotix look.** Ink and teal from velotix.de, its Outfit font and its white logo (owner's
  choice, on the dark sidebar, phone top bar and sign-in page). The font and logo are files in
  `public/assets/`, served by this site; the screens still load nothing from anywhere else and
  still run no script.
- **Full screen.** No fixed page width: the screens use the whole window on a wide monitor,
  tabs wrap instead of hiding off the edge, wide tables scroll inside their card on a tablet and
  turn into cards on a phone. Checked at 1920, 1366, 1024, 820 and 390 pixels wide.
- **Plain language.** Each order opens with **What to do next**: one step per reason it is
  flagged, most serious first, above the buttons. The dashboard opens with a to-do list. Codes
  are shown as words (the codes are still there, small, for whoever needs them). Filters show
  as removable chips; risk can be filtered by several levels at once. Short help notes explain
  stores, roles, text statuses and the safety switches. Messages is now **Texts sent** and
  Safety gates **Safety switches**. Nothing was removed.

Install it as in §10.2 (back up the database first, with a new name such as
`rts-before-pages.sqlite`), then name the orders already synced and link the pages:

```
cd ~/rts-app && php bin/console pancake:stores-backfill
```

Run it again while it says some are left. Then open **Stores**, and for each row under **Pages
not linked to a store** pick the store and press **Link**. A row that reads "Page 1234 (Pancake
gives no name)" is a page Pancake has no name for; open one of its orders in Pancake to see
which store it is.

### 10.7 To-do, clearing old checkout names, cleaner headings (2026-12-14)

The owner: *"improve Your to-do. clear all stored orders from the old store names (Healwell
Checkout v3, gentle nights, TrueForm Checkout, Mulleora Checkout); these checkout names are
outdated"*, *"remove order care under VELOTIX"*, *"remove captions above header texts"*, and
*"update the nav bar of mobile to dark"*.

What changed:

- **Your to-do** lists jobs, most urgent first, each marked **Urgent**, **Today** or **When you
  can**, with up to three of the actual orders or customers and why it matters: orders to stop
  before they ship (cancellation or "did not order"); customers waiting for a reply (urgent after
  2 hours, longest wait first); cases past due; corrections to decide; other open cases; flagged
  orders nobody is working on yet, each with its first step; and, for supervisors and admins,
  pages not linked to a store. An order is listed under one job only.
- **Clear stored orders of a page name no longer used.** Admin only: on **Stores**, *Clear its
  orders* next to the page name opens a page showing what would happen; nothing is cleared until
  the box is ticked and **Clear** pressed. Or on the server, for several names at once (below).
  - **Only this platform's copy is removed. Pancake is not read or changed.** The cleared Pancake
    order numbers are remembered, so the next sync does not bring them back even when they change
    in Pancake.
  - **Kept, whatever is asked:** an order whose customer was texted (a text reached the phone) or
    who texted back, chatted or asked for a correction; the activity log and the correction
    history; any customer who asked to stop receiving texts.
  - Removed with each order: its timeline, risk history, unsent texts, automation runs, cases and
    review links. A customer left with no order and no texts is removed too, and a store link on a
    name with no orders left.
  - Orders not yet delivered, returned or cancelled are counted in the preview: once cleared,
    nobody here watches them for return risk.
- The "Order care" line under the logo and the small captions above page headings are gone.
- **The logo and font now load on this server.** With the shim (§3.3) the subdomain folder holds
  only `index.php` and `.htaccess`, so `/assets/...` was not a real file there and answered
  "not found": the logo was missing and the Outfit font fell back to the system font. The
  application now serves its own `assets/` files (plain file names, known types only); nothing
  needs copying into `public_html`.
- The phone top bar is dark, as on the desktop (it already was since `674d26a`; a white bar means
  an older release is still installed).

Install as in §10.2 (back up the database first, e.g. `rts-before-clear.sqlite`). Then, on the
server, see what clearing the four old names would do; this changes nothing:

```
cd ~/rts-app && php bin/console orders:clear-source "Healwell Checkout v3" "gentle nights" "TrueForm Checkout" "Mulleora Checkout"
```

Names match whatever the letter case. If the numbers look right, run the same line again with
`--confirm` at the end. To undo, put the backup back (§10.5).

**Dashboard redesign (owner, same day):** *"I still don't like Your to-do ... it looks wordy or
overwhelming"*, *"remove the highlight at the left"*, *"remove similar subtexts under header on
all pages"*, *"it's not inviting"*. The dashboard now opens with a dark Velotix band holding the
date, the texts on/off switch and the four numbers. Under it, **To do** is one line per task,
starting with what to do ("Reply to Maria Santos", "Check order 5003", "Get the full address"),
with an icon coloured by urgency and one button; the first 8 show, with "Show all". Beside it,
**Orders by risk** is a thin bar split by level with a labelled count for each, and **Texts**
counts texts by status. The coloured left edges on cards and the explanation lines under every
page heading are gone; the Corrections page keeps one line saying nothing changes on an order
until a person changes it in Pancake.


### 10.8 Safety switches on the screen, search, customers, automations (2026-12-14)

The owner: *"update safety switches so we can switch everything anytime"*, *"add a smart
search ... so it suggests stored data already"*, *"in Customers, update the information"*,
*"in SMS Templates, remove the version"*, *"improve Automations"*, *"Staff phone is just for
testing ... if on test mode, that's where the staff phone number only would go"*, *"brand
name should be changed to the store name"*, and a new favicon.

What changed:

- **Safety switches: Live or Test mode** (owner: *"it should just have Live and Test Mode.
  Live is for all customers. Test Mode is for the staff phone"*). A choice made here is stored
  in the database and **replaces the value in `.env`** until changed again; until then the
  screen says "From the setup file". Each change is in the activity log with the person's name.
  - **Test mode**: texts go only to the staff test phones. Customers get nothing. Texts queued
    for customers while Live are held and expire. Leaving Live for test mode is open to
    supervisors, so anyone senior can stop customer texts at once.
  - **Live**: every customer gets the texts for their own orders. Admin only; it needs the word
    `LIVE` typed. **Do not go live until SMART has answered in writing and the legal review is
    done (§8).**
  - With the current `.env` (`SMS_ALLOW_SEND=false`) the screen shows Test mode as **not
    started**: nothing is sent, not even to the test phones, until an admin presses **Start test
    mode**.
- **Test phones** and **SIMs** have their own boxes. An admin adds a test phone; a supervisor can
  remove one; a number that belongs to a customer is refused. The SIM list shows each phone's
  masked number, whether it is online and how many texts wait. A new SIM is still added on the
  server (§4: `gateway:issue-code`, then `gateway:activate`); it then appears in the list.
- **Orders from Pancake** has its own on/off switch (on: admin; off: supervisor and up).
- **Search** on every screen (the box in the side bar; the magnifier on a phone), and the
  search boxes on Orders, Customers and the automation test. Once something is typed, they
  suggest stores, order numbers, customer names, products, cities and waybills already
  stored; nothing is suggested in an empty box, and phone numbers never are. An exact order
  number or waybill opens the order. (This uses one small script file of the site's own,
  `assets/suggest.js`; the screens still work without it, without suggestions.)
- **Customers**: tabs (not delivered yet, at risk now, returned before, ordered 2+ times, asked not
  to be texted), and a page per customer with orders, how many were received or returned,
  amounts paid and still to collect, conversations and the last texts. Each row says how many orders the customer has
  in words ("2 orders", "1 not delivered yet · ₱649 to collect"); an order counts as not
  delivered from the moment it comes in, shipped or not.
- **SMS Templates** no longer show version numbers (each save is still kept). The store name
  in a text is now written `{{store_name}}`; `install` renames `{{brand_name}}` in the saved
  templates, keeping the rest of the wording.
- **Automations** are listed in order-journey order with an on/off switch and what each did
  in the last 30 days. A supervisor can switch one on or off and add rules: order amount between two values, risk
  level at most, complete address only, chosen stores. *Try it on an order* shows whether it
  would send, rule by rule, and sends nothing.
- A new tab icon (favicon).

Install as in §10.2, backing up the database first (e.g. `rts-before-switches.sqlite`). After
`install`, open **Safety switches**: with nothing changed on the screen it shows Test mode,
not started, and your test phone. Press **Start test mode** only when you want the test
phone to receive texts.

To undo a switch, use the screen. To undo the release, put the backup back (§10.5).

### 10.9 Text wording, more professional (2026-12-15)

The owner: *"change SMS templates to something more professional but still friendly to all
ages."* Every text now opens the same way, `[Store]: Hello [name],`, uses complete sentences
and "po" throughout, spells words out ("Tracking number", not "tracking no.") and avoids slang
("nakaempake", not "naka-pack"; "kinansela", not "na-cancel"). The first text stays in English,
the others in Taglish, as before. What each text says is unchanged.

No text costs more than before: with typical names and addresses, every text takes the same
number of parts as its old wording or fewer (the first text drops from 3 parts to 2, the
cancelled text stays at 1). A test checks this for every text.

| Text | New wording |
| --- | --- |
| First text (order received) | Hello [name], we have received your order [no.] ([items]). Please prepare [amount] for payment on delivery to [address]. If all details are correct, no action is needed. To change anything, just reply here. For questions, reply HELP. |
| Confirmed (off by default) | Hello [name], kumpirmado na po ang inyong order [no.] at inihahanda na namin. Mag-reply lang po kung may nais baguhin. |
| Packed | Hello [name], nakaempake na po ang inyong order [no.] at hinihintay na ang courier. Pakihanda po ang [amount] pagdating. |
| Shipped | Hello [name], naipadala na po ang inyong order [no.] sa J&T Express. Tracking number: [no.]. Pakihanda po ang [amount] at sagutin ang tawag ng rider. Ang J&T na po ang magte-text ng susunod na update. Salamat po. |
| Delivered (off by default) | Hello [name], naihatid na po ang inyong order [no.]. Maraming salamat po sa inyong pagbili! Para sa tanong, mag-reply lang po. |
| Cancelled | Hello [name], kinansela na po ang inyong order [no.]. Kung nais po ninyong umorder muli, mag-reply lang po. Salamat po. |
| Ask customer to confirm (staff) | Hello [name], pakikumpirma po ang inyong order [no.]: [items], [amount] na babayaran pagdating, ihahatid sa [full address]. Kung tama po ang lahat, mag-reply ng OO o YES. Kung may mali, i-reply po ang tamang detalye. Salamat po. |

Each begins with the store name and a colon. Install as in §10.2. `install` changes a saved
text only if its wording is still exactly one of the earlier defaults; a text someone edited on
**SMS Templates** is left as it is. Whether a text is on or off does not change.

### 10.10 Hiding product names, per store (2026-12-15)

The owner: *"create a feature if we want a privacy order text message just like for hemorrhoid
spray. but keep the product name on that product for now. switch on each store."*

Each store on the **Stores** screen has a switch, **Hide product names in texts**. **Off for
every store**, including after this install: texts name the product as before, because naming
it is what lets a customer recognise the order (CLAUDE.md §6.3). Switched on, that store's
texts say how many pieces were ordered instead of naming the product: "we have received your
order 1234 (1 item)", and "pakikumpirma po ang inyong order 1234: 2 items, ...". Only the two
texts that list the items change; the store name still leads every text.

- Who can switch it: `SUPERVISOR` and `ADMIN`. Every change is in the activity log.
- Staff screens still show the product. Only the customer's text leaves it out.
- It applies to texts made after the switch. A text already waiting to go keeps its wording.
- An order whose page is not linked to a store names the product.

Install as in §10.2; `install` adds the switch to the database, off.

### 10.11 Two texts on, new texts and automations from the screens, clearing queued texts (2026-12-15)

The owner: *"there are so many sms templates right now that are turned on. if we only have 2
then retain that. i want to be able to create sms template in-page. then have categories of On
and Off like in automations. in automations i want to be able to create automations in-page
too."* And: *"can we also be able to clear all queued messages from the existing orders now?
most of it uses the outdated message templates."*

**Only two texts are on.** The first text ("we have received your order") and the shipped
text (with the J&T tracking number). Everything else is off: order confirmed, being prepared,
packed, delivered, cancelled, and the "Ask customer to confirm" text. `install` switches off
each of these only where nobody changed it; a text or automation a person switched on or
edited stays as they left it. The packed and cancelled automations are switched off the same
way.

- The **Ask customer to confirm** button on an order now says its text is off. A supervisor
  switches the "Confirmation request (sent by staff)" text on under SMS templates to use it.
- A cancelled order no longer gets the closing text unless that text and its automation are
  both switched on again.

**SMS templates** and **Automations** each list what is on first, then what is off. Each text
has its own on/off switch on the list.

**New text** (SMS templates, `SUPERVISOR` and up): a name, Filipino/Taglish or English, and
the wording. The wording must start with `{{store_name}}`, may use only the variables listed
beside the form, and may contain no link; **Check preview** shows it filled in with a sample
order and its SMS part count. A new text sends nothing by itself: an automation must use it.
A text made on the screen can be removed while no automation uses it; the built-in texts
cannot be removed, only switched off.

**New automation** (Automations, `SUPERVISOR` and up): a name, when it runs (a new order, or
an order confirmed, being prepared, packed, shipped, delivered, returned or cancelled), and
which text it sends. It keeps the platform's own rules: never to a customer who opted out,
and, except for a new order, only to orders that got the first text. Extra rules and the
dry-run test are on its page, as for the built-in ones. One made on the screen can be removed
there; the built-in ones can only be switched off. Each automation sends a text once per
order. Test mode or Live still decides who receives it.

**Cancel all queued texts** (`ADMIN`; removed again in §10.14, now done by itself). On **Texts sent**, "Cancel all N queued texts", with a
box to tick, marks every text that has not gone yet as cancelled, so the old wording cannot
go out later. Texts already sent are untouched; the cancelled ones stay listed as cancelled,
and the activity log records who did it and how many. A text the phone is sending at that
moment is left to finish. From SSH:

```
cd ~/rts-app && php bin/console outbox:cancel-queued
```

shows how many are waiting and changes nothing;

```
cd ~/rts-app && php bin/console outbox:cancel-queued --confirm
```

cancels them. Install as in §10.2.

### 10.12 Texts by area, removing any text or automation, sending cancelled texts again (2026-12-15)

The owner: *"all luzon customers should get the tagalog message and all visayas and mindanao
location should receive the english message"*, *"for Palawan, use tagalog. Romblon, Marinduque,
Masbate in english"*, *"a switcher if we want to switch back to tagalog dialect for non-luzon
customers and vice-versa"*, *"function where we can delete an sms template and automation"*, and
*"for all cancelled queued messages, can we queue the new sms template to the existing orders
synced right now?"*

**Every text has two wordings.** Each card on **SMS templates** shows the Tagalog wording
(Luzon) beside the English one (the Visayas and Mindanao). `install` adds the missing wording
of every built-in text: a Tagalog first text ("natanggap na po namin ang order...") and an
English one for each status text. A new wording starts on or off as its text is, and is never
longer in SMS parts than the other. One switch turns both wordings of a text on or off.

**Which wording a customer gets** is decided from the order's delivery province, at the moment
the text is made:

| Province | Wording |
| --- | --- |
| Luzon, including Metro Manila and Palawan | Tagalog |
| The Visayas and Mindanao, plus Romblon, Marinduque and Masbate | English |
| Missing, or a name not on the official province list | English |

- **Switch an area:** the box at the top of SMS templates sets Luzon, the Visayas and Mindanao
  each to Tagalog or English (`SUPERVISOR` and up, logged). The four exceptions above stay as
  they are whatever the area is set to.
- **Switch one customer:** on the customer's page, under **Language of texts**, choose "Always
  Tagalog" or "Always English" (`AGENT` and up, logged). That wins over the area. "By their
  province" goes back to the area.
- The order page shows which wording the customer gets and why, under **Texts in**.
- If a text has only one wording, everyone gets that one. **Add Tagalog wording** or **Add
  English wording** on its card writes the other.
- This chooses wording only. Who is texted, how often, and the risk score are unchanged.

**New text** now has a Tagalog box and an English box. Fill in both, or one; leave the other
box as it starts, and everyone gets the one you wrote.

**Removing.** Every text and every automation can now be removed, built-in ones included
(`SUPERVISOR` and up, with a box to tick; logged):

- **Remove this text** removes both wordings. It is refused while an automation sends the text,
  and names that automation: remove or change the automation first.
- **Remove the English wording** (or Tagalog) removes one; everyone then gets the other.
- **Remove** on an automation's card, or on its page. Its past runs stay in the log.
- A removed built-in text or automation stays removed through `install`. **Bring them back**,
  at the bottom of SMS templates or Automations, restores every removed built-in as first
  shipped.
- Removing the first text or its automation stops first texts altogether. `doctor` then shows a
  WARN, not a FAIL.

**Sending cancelled texts again** (`ADMIN`; removed again in §10.14, now done by itself). After **Cancel all queued texts**, **Texts sent**
shows **Send cancelled texts again with the new wording**, with how many would go and how many
are left out and why. It queues today's wording, in each customer's language, once per text,
only where it still fits the order:

- the first text, to an order still at New;
- the shipped text, to an order still shipped with a tracking number;
- nothing to a delivered, returned or cancelled order, or to an order that already got the
  text again.

Test mode or Live still decides who receives them. From SSH:

```
cd ~/rts-app && php bin/console outbox:resend-cancelled
```

shows the count and changes nothing;

```
cd ~/rts-app && php bin/console outbox:resend-cancelled --confirm
```

queues them. Install as in §10.2.

### 10.13 Sorting orders by clicking a heading (2026-12-15)

The owner: *"i should be able to click RISK in Orders page to sort it faster. also with Order
and date"*.

On **Orders**, the **Order**, **Risk**, **To collect** and **Placed** headings can be clicked.
The first click sorts by that column (highest risk, highest order number, highest amount, newest
first); clicking the same heading again turns the order round. An arrow shows which column is in
use (↓ or ↑); the others show ↕. The tab, store, dates, risk boxes and search stay as they were.
On a phone, where the list shows cards instead of columns, the same four buttons (Risk, Order,
Date, Amount) sit above the list. The **Sort by** box under "Filter and sort" still works and
offers the same choices.

Nothing to set up: upload the zip, run `install` and `doctor` as in §10.12.

### 10.14 One Messages screen; waiting texts in the current wording by themselves (2026-12-15)

The owner: *"the cancel all queued and send cancelled text with new wording should be removed in
there. you just should have done it internally. so all synced orders in pancake POS now should
be sent with the new SMS template"*, and *"Texts sent should have the list and like a
conversation like window. so conversations and texts sent i think should only be one?"*

**Texts waiting to go follow the current wording.** The two buttons on Texts sent and the
`outbox:cancel-queued` and `outbox:resend-cancelled` commands are gone. Instead, `install` and
every `pancake:sync` (the cron, every few minutes) look at each automatic text that no phone has
taken yet:

| The waiting text | What happens |
| --- | --- |
| Same words as the current wording | Left as it is |
| Different words (a text edited, an area or a customer switched language, a store renamed) | Cancelled ("replaced by the current wording") and queued again in the current wording |
| Its text is now off | Cancelled ("the text is off now") |
| First text, order no longer New; shipped text, order no longer shipped with a tracking number; any other text, the order delivered, returned or cancelled | Cancelled ("the order has moved on") |

Texts cancelled earlier by the old button are queued again once, in the current wording, where
they still fit the order. Test mode or Live still decides who receives any of them; staff
replies and confirmation requests are never changed. `install` prints what it did, for example:

```
queued texts: 2 put in the current wording, 0 queued again after being cancelled, 2 stopped (text off or order moved on)
```

This covers the orders that had a text queued. An order synced before `pancake:start` that never
got a first text still gets none (§9).

**Messages.** Conversations and Texts sent are now one screen, **Messages**, in the menu with
the number of customers waiting for a reply. The owner, on the first version: *"we may have
thousands of customers and threads in the messages. it should be just like a table and can be
clicked to open the conversation"*.

- **The list** is a full-width table, 50 customers a page, the most recent texts first:
  customer and masked phone, their latest order with its risk, the last text (ours or theirs),
  a status (Needs reply, Waiting on customer, "N in Outbox", or the last text's status), and
  when. Customers who need a reply have a dot. Tabs: All, Needs reply, Waiting on customer, Not
  sent yet. Search by name, order number or the last 4 digits of the phone. Measured on a test
  copy with 5,000 customers: about 30 ms a page, searching included.
- **Click a row** to open that customer's texts both ways, in order, on a page of its own. Each
  of ours says whether it was queued, sent, delivered or cancelled, and why it was cancelled.
  The buttons (ask to confirm, customer confirmed, mark done, open order) and the reply box are
  with the chat; the order and its cases are beside it. "All messages" goes back to the same
  tab, search and page.
- On a phone the table becomes one card per customer.
- "Our texts by status" and "Texts from unknown numbers" sit under the table.
- Old links to Conversations still work and open the same customer.
- `install` adds two database indexes for this (texts by customer, orders by customer).

Nothing to set up: upload the zip, run `install` and `doctor` as in §10.12.

### 10.15 Live is green, test mode yellow (2026-12-15)

The owner: *"update this to LIVE and TEST MODE only"*, *"LIVE is green TEST MODE yellow"*,
*"even in Safety Switches"*. The dashboard's top-right pill says only **Live** (green) or
**Test mode** (yellow), instead of "Texts on · ALL_CUSTOMERS - an open SMS_ALLOW_SEND reaches
any customer". Test mode includes "not started" (nothing sent, not even to the test phones);
the Safety switches screen still says which. On Safety switches, the status pill and the chosen
card use the same colours: green for Live, yellow for Test mode. Grey still means no SIM is
connected. The console's `gates` command keeps its technical wording.

**Messages tabs (2026-12-15).** The owner: *"add Delivered in Messages category"* and *"Not yet
sent should be Outbox"*. The tabs are now All, Needs reply, Waiting on customer, **Outbox**
(customers with a text still waiting to go; each row says "N in Outbox") and **Delivered**
(customers whose latest text from us reached their phone, as the network confirmed).


### 10.16 Texts stuck in the Outbox go out (2026-12-15)

The owner: *"why some of the messages are still in outbox and queued? can we send it manually so
that it will be delivered and not wait?"*

**Why they waited.** A text is given to the phone at the moment it is made. If sending was off
then, if it was test mode and the text was for a customer, or if no phone was connected, it
stayed on the server as Queued, and nothing ever offered it again, even after going Live. That
is fixed:

- **By itself:** `install` and every `pancake:sync` (the cron) hand each held text to the phone,
  under the same id and through the same send pipeline, once the Safety switches allow it and a
  phone is connected, if the text is **under a day old** (the time a text stays worth sending).
  The console line says how many were given to the phone and how many are still held.
- **The button:** Messages › **Outbox** › **Send waiting texts now** (`SUPERVISOR` and up; logged
  in the activity log as `SEND_WAITING_TEXTS`). It does the same at once, without waiting for the
  cron, and deals with texts **over a day old**: an automatic text that still fits the order
  (the first text while the order is New, the shipped text while it is shipped with a tracking
  number) is queued again in the current wording; a staff reply or confirmation request is
  marked **Expired** and not sent, because a day-old answer is not what it was written for.
- The Outbox tab now says **why** each text waits: with the phone (goes when it next checks in),
  sending off, test mode (only the test phones get texts), no phone connected, or over a day old;
  and when the phone last checked in, in red if not in the last 10 minutes. In a customer's chat
  each waiting text says the same.

**What it cannot do.** The server never sends a text itself: the phone takes texts from its list
when it checks in (every minute or two while the gateway app runs). A text "with the phone" that
does not go means the phone is off, offline, or the app is stopped: open the gateway app.

**Owner steps.** Back up, install the zip, `php bin/console install` (its line now also says
"given to the phone" and "still held"). **The server is in Live, so this install hands the held
texts under a day old to the phone for every customer.** To see the rest, open Messages ›
Outbox; press **Send waiting texts now** only if you want the older ones sent in today's wording.

### 10.17 Outbox actions, Pancake re-check, replies that need no answer (2026-12-15)

**Outbox: tick and act** (owner: *"batch actions for the queued messages"*, *"remove why these are
waiting bar"*). The "Why these are waiting" card and the single button of §10.16 are gone.
Messages › **Outbox** is now a table of the texts waiting to go, with a tick box on each row,
"Tick all on this page", and "All N in the Outbox":

- **Send now** (`SUPERVISOR` and up, logged as `OUTBOX_SEND_NOW`): hands the ticked texts to the
  phone at once, as §10.16 described for the button (older than a day: automatic texts queued again
  in today's wording, old replies and confirmation requests marked Expired).
- **Don't send** (`AGENT` and up, logged as `OUTBOX_STOP`): cancels the ticked texts; they are not
  queued again. A text already taken by the phone cannot be called back.
- Each row's status says where it is: **On the phone**, **Phone picks it up next**, **Held: sending
  is off**, **Held: test mode**, **Held: no phone connected**, **Held over a day**.

**Why "On the phone" texts wait anyway.** The phone sends at a safe pace to protect the SIM: at
least 8 seconds apart and at most 20 SMS parts per 30 minutes (a first text is 2 parts, so about 10
texts every 30 minutes). The server cannot make the phone go faster. Raising that limit is the
owner's decision and depends on SMART's fair-use answer (U17), which is still unknown.

**Pancake orders read again.** Order 131692 (a Messenger order whose address, amount and items were
filled in after it was placed) showed no address, ₱0.00 and a different name; order 131660 was
cancelled in Pancake but stayed New and High risk. Two causes, both fixed:

- The sync refreshed an order through the ordinary save, which on purpose never changes an address
  or amount. It now uses a separate path, for the Pancake sync only, that takes Pancake's address,
  amount and customer, and the customer's name.
- Pancake's "updated" list did not always report the change. Every `pancake:sync` now also reads
  again up to 40 open orders of the last 30 days (oldest-read first), so a missed change arrives
  within a few runs. `php bin/console pancake:recheck 131692 131660` reads given orders at once.
- An order cancelled in Pancake now closes its open cases, and the dashboard to-do no longer lists
  cases on orders that have ended.

**Replies that need no answer** (owner: *"if the customer replies in the first automated text with
Ok, okay, noted... don't include it in... needs reply"*). A reply to an automatic text (the first
text, packed, shipped, delivered) that is only an acknowledgement ("ok", "okay po", "noted",
"salamat po", "thank you", and misspellings and shortcuts such as "k", "oki", "okey", "nted",
"tnx", "ty", "slmt", 👍) is filed as done: it is not in Needs reply or the to-do, and it does **not**
count as confirming the order. A "yes" or "tama po" to the first text still confirms, and needs no
answer either. Any question ("kailan", "kelan", "kln", "when", "saan", "pano", "magkano", "hm", a
"?") or anything else goes to Needs reply, and so does any new text after **Mark done** (before,
a thread marked done stayed done). The rule is shown on the Automations screen.

**Text any customer.** A customer's messages page has a **Text the customer** box even if they have
never replied; it starts the conversation about their latest order. Same Live / Test mode gates,
same no-links rule, same opted-out block.

**Dashboard.** The texts card is called **Messages**, says "N Total", and its rows open Messages
(Queued opens the Outbox, Delivered the Delivered tab); "Sent through" is gone. Each colour of the
"Orders by risk" bar, and each line under it, opens Orders filtered to that risk.

**Owner steps.** Back up, install the zip, `php bin/console install`, then optionally
`php bin/console pancake:sync -v` to see the re-check fix 131692 and 131660 at once.

### 10.18 Recycle bin; removing switched-off texts; Outbox select-all (2026-12-15)

The owner: *"the turned off sms templates can't be deleted... also create a recycle bin for
automations and sms templates"*; *"replace Tick all on this page... a checkbox on the left side of
the CUSTOMER label"*.

- **Removing a text** is refused only while a **switched-on** automation sends it ("Switch it off
  or remove it first"). A text sent only by switched-off automations can be removed: those
  automations go to the recycle bin with it, as one entry, and come back with it.
- **Recycle bin**, at the bottom of SMS templates and of Automations (`SUPERVISOR` and up). A
  removed text, wording or automation waits there as it was, edits and on/off included. **Restore**
  puts it back exactly so (an automation whose text is also in the bin brings the text back with
  it); **Delete for good** (tick to confirm) empties it. Both are in the activity log
  (`RESTORE_FROM_BIN`, `DELETE_FOREVER`). `install` does not re-add a built-in text or automation
  while it is in the bin or after it was deleted for good; **Bring back as first shipped**, under
  the bin, restores those as shipped. Built-ins removed before this release show there too.
- **Outbox select-all:** a check box in the table head, left of Customer, ticks every text on the
  page (on a phone, "Select all" above the list). "All N in the Outbox" stays for more than one
  page. It uses the one staff script file already allowed (`public/assets/suggest.js`); without
  scripts a "Select all" link does the same.

**Owner steps.** Back up, install the zip, `php bin/console install` (adds the `recycle_bin` table).

**Follow-up (same day).** The select-all box did nothing on the server because browsers keep
`/assets/` files for a week, so they still ran the old script. The page now asks for
`suggest.js?v=<content hash>`, which changes whenever the script does, so a new release is always
picked up. The phone's last check-in and pace now sit in the row with **Send now** / **Don't send**
(their own line on a phone). At the bottom of Messages, **Our texts by status** (a count per status
and what each means) and **Texts from unknown numbers** are two separate cards, side by side on a
wide screen.

### 10.19 Missing first texts, saved texts by hand, reply keywords, cancel to-do (2026-12-15)

The owner: *"Error when clicking 'ask customer to confirm by text'"*; *"some of orders were not
sent an automatic sms after ordering"*; *"send an sms template just in case automation fails"*;
*"add keyword creation"*; *"add cancellation of orders in sms automation and goes in to-do list so
we will be alerted to cancel it in our POS"*.

- **Ask customer to confirm.** Its text, "Confirmation request (sent by staff)", was switched off
  with the automatic texts in §10.11, so the button could only fail. It goes only when a person
  presses the button, so it is **on** again: `install` switches it back on unless a person switched
  it off themselves. While it is off, the order page says so instead of showing a button.
- **Why first texts were missing.** Two causes, both fixed:
  1. *The text could not be made when the order came in.* A Messenger order can reach the
     platform before Pancake has its address or name; a text with a blank where the address goes is
     never sent (§7.4), and nothing tried again. Now every `pancake:sync` and `install` makes the
     first text for orders placed in the **last 2 days**, **not yet shipped**, that came in after
     `pancake:start`, once it can be made. Not when staff pressed **Don't send**, the customer opted
     out or said they did not order, or the first-text automation is off.
  2. *The order moved on before the phone took it.* An order moved to Pending shipment within
     minutes had its waiting first text cancelled. "We received your order" stays true until the
     parcel ships, so it now goes until then; ones stopped that way are made again (rule 1).
  Such an order also still gets its shipped text. The order page now says, under **Texts to the
  customer**, whether the **first text** was sent, is waiting (and why), or why not.
  `php bin/console texts:missing [days]` lists the orders of the last days (default 3) without one,
  with the reason (order numbers only, no names or phones).
- **Send a saved text** (Messages, a customer's page, `AGENT` and up): pick a text and the order,
  **Preview** shows it as this customer would get it (their language), **Send this text** sends it
  through the same pipeline and gates as any text. A text switched off for automatic sending can
  still be sent here; the confirmation request is not listed (it has its own button and limits).
  The same text to the same order is refused within 10 minutes (double presses). The order page
  links here when the first text did not go. Logged as `SEND_SAVED_TEXT`.
- **Reply keywords** (Setup › Automations › Reply keywords, since §10.22; `SUPERVISOR` and up adds and removes, logged as
  `ADD_KEYWORD` / `REMOVE_KEYWORD`). A word or phrase and what it means, from a fixed list: no
  answer needed, a question, yes the order is correct, wants to cancel, will not be there, says
  when to deliver, asks where the order is, wants a call, the address is wrong, did not order, stop
  texting me. Capitals, accents and held letters do not matter. "Yes, the order is correct" and
  "Stop texting me" count only as the whole reply (an opt-out cannot be undone by staff, §9.4), and
  "yes" only after a text that asked (§9.3). A word the platform already understands cannot be
  given another meaning there, so a keyword can only add understanding. Used from the next reply.
- **Customer asks to cancel** (shown on Automations, always on). A text asking to cancel, or saying
  they did not order, puts an urgent **Cancel order … in Pancake POS** on the dashboard to-do (the
  order is at Critical risk). The order page says the same with **Done: cancelled in Pancake**. The
  platform never changes Pancake (`PANCAKE_ALLOW_WRITES` stays closed); the to-do also clears by
  itself once the sync reads the order as cancelled. Asked after it shipped: **Call about order …:
  it has already shipped**.

**Owner steps.** Back up, install the zip, `php bin/console install` (adds the `reply_keywords`
table, switches the confirmation request back on, and makes the first texts that can now be made:
with the server in Live these go to customers, at the phone's usual pace). Then, to see what is
still missing: `php bin/console texts:missing 3`.

### 10.20 Address check text (owner, 2026-12-15)

The owner asked for "sms template of address confirmation. This is different to order
confirmation. For the to-do list with orders that has suspicious address."

- **A new built-in text, "Address check (sent by staff)"** (category `ADDRESS_CHECK`, Tagalog and
  English, on). It asks about the delivery address only: no items, no amount, so it stays at 2 SMS
  parts with an ordinary address. A reply of OO or YES clears an unclear address (`ADDRESS_UNCLEAR`)
  the same way a confirmation does; it never clears a missing part (`INCOMPLETE_ADDRESS`): fix that
  address in Pancake POS and the next sync reads it. Editable, switchable and removable on SMS
  templates like any text; never sent by an automation or as a saved text.
- **Order page.** When the address check finds the address unclear or missing a part, "What to do
  next" leads with **Ask customer to confirm the address**, and the Address check card shows the
  exact text the customer will get, the button, and when it was last sent. Same limits as the
  confirmation request, counted on their own: at most 3 per order, 12 hours apart. `AGENT` and up;
  logged as `REQUEST_ADDRESS_CHECK`. Same send pipeline and gates as every text.
- **Dashboard to-do.** A flagged order whose address raises its risk is one job that moves on by
  itself: **Confirm the address of order …** (button **Ask**, straight to the Address check card),
  then **Waiting for the address reply on order …** (later), then **Call about the address of
  order …** after a day without a reply, or **Check the address reply for order …** when the
  customer answered with something other than yes.

**Owner steps.** Back up, install the zip, `php bin/console install` (adds the new text, on). Nothing
is sent by the install: the address check goes only when a person presses the button.

### 10.21 One action bar on orders and Messages (owner, 2026-12-15)

The order page and a customer's Messages page share one row of buttons, each opening its own
panel below (no script):

- **Ask to confirm**: choose **Ask to confirm order** or **Ask to confirm address** (and the
  order, on Messages), press **Preview** to see the exact text, then **Send**. The panel says when
  it cannot go now (asked 3 times, or less than 12 hours ago) and disables Send.
- **Send a saved text**: as before (§10.19), now beside the other two.
- **Mark as confirmed** (was "The customer already confirmed by phone or chat" and "Customer
  confirmed"): pick how they confirmed and press **Mark as confirmed**.

The order page is shorter: "Why it is flagged" and the Address check card are gone: the reasons
are a warning icon beside the risk in **Order details** (hover or tap to read them), and an unclear
or missing part of the address is flagged on its own row. Nothing to run on the server beyond
installing the zip.

### 10.22 Fewer repeats, keywords on Automations (owner, 2026-12-15)

- **What to do** no longer repeats the buttons: a step that **Ask to confirm** does (confirm the
  order, confirm the address) is not listed; any other step (cancel in Pancake POS, fix the address
  in Pancake POS) is one plain line.
- **Nothing is selected when a page opens.** The three buttons look alike until one is pressed;
  the pressed one turns dark and opens its panel. The dashboard to-do opens the order page with no
  panel open (its button says **Open**).
- **Reply keywords** moved to the bottom of **Automations** (add a word and what it means, the list,
  Remove). The separate Reply keywords screen is gone from the menu; an old `/keywords` link goes to
  that part of Automations.

Nothing to run on the server beyond installing the zip.

### 10.23 Owner's feedback of 2026-12-21

- **Conversation on the order page.** "Texts to the customer" is now **Conversation**: the
  customer's texts and ours, oldest first, each with its date and time. The customer's texts sit
  on the left with a dark edge and a "Customer" label; ours sit on the right and say what they were
  (automatic text, confirmation request, address check, saved text, staff reply). **Open messages**
  is still there.
- **The to-do quotes the customer.** Under "Reply to …" the customer's latest text is shown in one
  or two lines (cut with "...") with when it came in.
- **A name on every row.** Names were missing because the screens loaded only the first 500
  customers in alphabetical order; a customer further down showed as a blank or "a customer". The
  names were in the platform all along (Pancake sends them). Every screen now looks the customer up
  by id. A customer with no name shows the masked number and "(no name on record)".
- **Case reasons are listed once** ("Did not order", not "Did not order, Did not order").
- **Priority customers.** A customer with at least one delivered order is a priority customer
  automatically. A switch on the customer page and on their Messages page sets it on or off by hand
  (`AGENT` and up, logged as `CUSTOMER_PRIORITY`), and **Use automatic** gives the choice back.
  A star badge shows on the dashboard to-do, Messages, Orders and Customers, and each of those lists
  can show priority customers only. Priority never changes risk, texts or who is texted.
- **Search the words of texts.** Messages has a **Words in a text** box that searches the customer's
  texts and ours, and **When** (Today, Yesterday, Last 7 days, Between dates), which can be used
  with the words or on their own. Each row shows the matching text with the words highlighted and
  opens the conversation. The **Search** box in the menu still suggests stores, order numbers,
  names, products, cities and waybills; it does not search the words of texts.
- **First text wording.** The item ("(1 item)") is no longer in the first text, and the closing
  asks about the address alone: "Kung may itatama sa address, i-reply lang po ang kumpletong
  address." / "If your address needs correcting, just reply with the complete address." `install`
  makes this change **once** to both wordings, including wordings staff edited (the owner asked for
  every store and language), as a new version by `system`; a wording written after that is left as
  written. A space before a full stop or comma ("order 1234 .") is removed from every text before
  it goes. Texts still waiting to go are put in the new wording by `install` and every sync.
- **Shipped orders.** A cancel request or "did not order" on an order that is already with J&T no
  longer says "Cancel in Pancake POS before it ships": the step and the to-do say to call the
  customer and ask J&T to stop the delivery and return it.
- **Cases close themselves** once their order is delivered, returned or cancelled (closed as
  expired, with the ending noted; nobody's work is claimed). `install` closes the ones already
  left open and prints how many.

Nothing to run on the server beyond installing the zip; `install` does the wording change and the
case clean-up.

### 10.24 Paragraphs in texts (owner, 2026-12-30)

A line break typed into a wording now stays in the text the customer gets. Before, saving a
wording (and **Check preview**) turned every line break into a space, so the text arrived as one
block although the edit box showed paragraphs.

- **What is kept:** each line break, and one empty line between paragraphs. More than one empty
  line in a row becomes one, and spaces at the start or end of a line go; nothing else changes.
- **Cost:** a line break is one character, an empty line between paragraphs two. The preview's
  character count and SMS parts include them, so check the part count after adding paragraphs.
- **Order data never adds a line:** a name or address with a line break in it still comes out on
  one line.
- **Staff replies** keep their paragraphs too, the same way.
- Every text bubble on screen (previews, the order's Conversation card, Messages) shows the line
  breaks.
- The built-in wordings are not changed: they stay one paragraph until someone edits them.

Nothing to run on the server beyond installing the zip. Wordings saved before this update were
stored without their line breaks: open each one you want in paragraphs, add the breaks again and
save.
