# CLAUDE.md

Guidance for Claude Code (and any AI assistant) working in this repository.

---

## 1. What this project is

The **RTS Prevention Platform** reduces Return-to-Sender losses on
cash-on-delivery e-commerce orders. It ingests orders from **Pancake**, scores
each one for RTS risk, optionally confirms intent with the customer over
**SMS**, dispatches through **J&T Express**, and reports outcomes to
**Google Sheets** — feeding results back into the scoring model.

**Current state: scaffolding only.** As of the last update, the repository
contains `CLAUDE.md`, `README.md`, `.gitignore`, and `.env.example`. There is
no application code, no stack decision, no CI.

---

## 2. Hard safety rules

These are not preferences. Violating any of them can cost real money, spam real
customers, or corrupt a live order book.

### Never, without an explicit written instruction from the repository owner:

1. **Never connect to a production service.** Sandbox and test endpoints only.
2. **Never send a real SMS.** Every send path must be gated. When the gate is
   closed, write the message to a local outbox and log it.
3. **Never create, modify, cancel, or tag a real Pancake order.**
4. **Never create a real J&T booking, waybill, or pickup request.**
5. **Never use production credentials** — not in `.env`, not in a test, not in
   a one-off script, not "just to check the response shape".
6. **Never commit a secret.** Not `.env`, not a service-account JSON, not a key
   pasted into a code comment or a test fixture.
7. **Never commit real customer data.** No phone numbers, addresses, names, or
   order exports — not in fixtures, not in docs, not in screenshots.
8. **Never delete or overwrite existing work** without saying so first, and
   explaining why.

### Default-off gates

Every outbound side effect sits behind an environment flag that defaults to the
safe value:

| Flag | Safe default | Guards |
| --- | --- | --- |
| `DRY_RUN` | `true` | All side effects simulated |
| `SAFE_MODE` | `true` | Blocks production hostnames |
| `SMS_ALLOW_SEND` | `false` | Real SMS delivery |
| `PANCAKE_ALLOW_WRITES` | `false` | Order mutations |
| `JNT_ALLOW_BOOKING` | `false` | Courier bookings |

Code must **fail closed**: if a flag is missing or unparseable, treat it as the
safe value and refuse the side effect.

### If a secret is exposed

Rotate the credential first. Clean history second. Tell the owner immediately.
Never quietly `git rm` a leaked file and move on — once pushed, assume it is
compromised.

---

## 3. Scope discipline

Do not build application features until explicitly instructed.

When asked to do setup work, do setup work. Do not "get a head start" by
scaffolding a framework, adding dependencies, or writing integration clients
that were not requested. Ask before choosing a stack — that decision is the
owner's.

---

## 4. Intended architecture (not yet built)

Design intent, recorded so future work stays consistent. Nothing here exists yet.

```
Pancake ──▶ Ingest ──▶ Normalize ──▶ Risk score ──▶ Decide
                                                      │
                    ship ◀──── low | medium ────▶ SMS confirm ──▶ hold/ship
                                   |
                                 high ──▶ manual review queue
                                                      │
                                       J&T dispatch ──▶ tracking ──▶ outcome
                                                      │
                                     Google Sheets reporting ──▶ scoring feedback
```

Principles to hold to:

- **Adapters behind interfaces.** Each external system (Pancake, J&T, SMS,
  Google) sits behind a narrow interface with two implementations: a mock used
  by default in development and tests, and a real client used only when both
  the environment and its gate flag permit.
- **One canonical order model.** External payloads are normalized at the edge.
  Vendor field names must not leak into scoring or decision logic.
- **Scoring is pure and testable.** Risk scoring takes a normalized order and
  returns a score plus the reasons that produced it. No I/O, no clock reads, no
  randomness passed implicitly.
- **Every decision is auditable.** Record the inputs, the score, the reasons,
  the decision, and the outcome. Operators must be able to answer "why was this
  order held?" without reading code.
- **Idempotency everywhere.** Order webhooks retry. Confirmations get resent.
  Every write path needs an idempotency key.

---

## 5. Conventions

**Secrets and configuration**
- All configuration comes from environment variables. No hardcoded endpoints,
  IDs, keys, or phone numbers.
- Every new variable must be added to `.env.example` — **name only, never a
  value**, with a comment explaining it.
- Read config once at startup, validate it, and fail fast with a clear message
  listing what is missing.

**Logging**
- Never log credentials, tokens, full phone numbers, or full addresses. Mask:
  `+63••••••1234`.
- Logs are git-ignored. Do not commit log output as fixtures.

**Git**
- Work happens on feature branches, never directly on the default branch.
- Commit messages: short imperative subject, then a body explaining *why*.
- Do not include AI model identifiers in commits, PR titles, or code comments.
- Do not open a pull request unless asked.

**Documentation**
- When the repository's state changes materially (stack chosen, first service
  added, CI configured), update section 1 of this file and the README's
  *Repository layout* and *Next steps*.

---

## 6. Working with the owner

- Report what you actually did, including what you skipped and why.
- If a request would breach a rule in section 2, say so plainly, propose the
  safe equivalent, and wait.
- When something is ambiguous and the readings lead to materially different
  work — especially stack choices, data modeling, or anything touching a live
  system — ask before building.
