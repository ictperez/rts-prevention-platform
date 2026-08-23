# Cloud Bootstrap — Deployment and Runtime Audit

**RTS Prevention Platform** — Cloud Run compatibility of `cloud/`

| | |
| --- | --- |
| **Document version** | 1.0 |
| **Last updated** | 2026-08-23 |
| **Audited against** | Cloud Run's container contract (assigned `PORT`, listen on all interfaces, no interactive start, SIGTERM on reclaim, ephemeral filesystem) |
| **Verdict** | **Cloud Run compatible after one fix** (bind address). Verified by running the built artifact under Cloud Run-like environment variables |
| **Deployed** | **No.** Nothing has been provisioned |

---

## 1. Audit results

| # | Requirement | Before | Now |
| --- | --- | --- | --- |
| 1 | Honour the assigned `PORT` | ✅ already | ✅ `PORT` read at startup, 8080 only as a local default |
| 1 | Bind `0.0.0.0`, not loopback | ❌ **hard-coded `127.0.0.1`** | ✅ resolved per environment (§2) |
| 2 | Start with no interactive input | ✅ already | ✅ no arguments means serve; `ENTRYPOINT` takes none |
| 3 | `/healthz` works, leaks nothing | ✅ already | ✅ returns `{"status":"ok"}` and nothing else, asserted by test |
| 4 | Builds a runnable artifact | ✅ already | ✅ `installDist` verified, and the script was executed |
| 5 | Storage honestly described | — | ✅ §4 — **it is ephemeral, and that has consequences** |
| 6 | No TLS inside the app | ✅ already | ✅ plain HTTP only; TLS terminates in front |
| 7 | No new unauthenticated access | ✅ | ✅ unchanged |
| — | SIGTERM drain | ❌ none | ✅ shutdown hook, 3-second drain |

### The one real defect

`HttpApi.start()` bound `InetSocketAddress("127.0.0.1", port)`. A managed
container platform routes to the container's external interface, so this would
have started successfully, passed no health check, and been reported as a
failed revision with no error in the application log — the most annoying class
of deployment failure, because the process looks fine.

## 2. How the bind address is chosen

`HttpApi.resolveBindAddress()`, a pure function with its own tests:

| Condition | Result | Why |
| --- | --- | --- |
| `BIND_ADDRESS` set | that value | An explicit instruction always wins |
| `K_SERVICE` set (Cloud Run always sets it) | `0.0.0.0` | The platform cannot reach a loopback-bound process |
| otherwise | `127.0.0.1` | Running this on a laptop must not put a device-enrolment API on the LAN |

Neither default is safe in both places, so neither is hard-coded.

### Verified, not assumed

The built artifact was run with `PORT=8137 K_SERVICE=rts-cloud-bootstrap` and
no arguments:

```
[cloud] listening on http://0.0.0.0:8137
[cloud] bound to all interfaces (container mode)

$ curl http://127.0.0.1:8137/healthz          -> {"status":"ok"}
$ curl http://<host-ip>:8137/healthz          -> {"status":"ok"}   (off-loopback)
$ curl -X POST .../v1/gateway/heartbeat -d '{}'
  -> {"error":{"code":"INVALID_REQUEST","message":"Idempotency-Key required",...}}
$ kill -TERM                                  -> "[cloud] shutting down", exit 143
```

## 3. TLS

**No TLS in the application, deliberately.** Cloud Run terminates HTTPS and
presents a publicly trusted certificate on `*.run.app`; the container speaks
plain HTTP behind it. A container terminating its own TLS behind that would be
terminating twice, and the certificate the device validates would still be
Cloud Run's.

What the device requires is satisfied by the platform:

- the public URL is **HTTPS** — Cloud Run does not serve `*.run.app` over plain
  HTTP;
- the certificate is **publicly trusted**, which is mandatory: the gateway
  trusts the system CA store only and has no debug override.

Certificate **pinning** stays off until real pins exist (`config.xml`). Note
before enabling it: pinning a `*.run.app` certificate pins Google's issuing
key, which rotates on Google's schedule, not yours. Pin against a custom domain
whose certificate you control, or accept a rotation risk that can brick the
fleet — the hazard `network_security_config.xml` already warns about.

## 4. Storage — what is actually persisted, and what that costs

| Data | Where it lives | Survives a restart? |
| --- | --- | --- |
| Device records | Memory, journalled to `GATEWAY_JOURNAL_FILE` | Only if that path is durable |
| Enrolment codes (hashes) | Memory, journalled | Only if that path is durable |
| Challenge nonces | **Memory only** | **No** — correct, they last 120 s |
| Access tokens | **Memory only** | **No** — correct, they last 900 s |
| Idempotency records | **Memory only** | **No** — a replay after a restart re-executes |

**On Cloud Run the container filesystem is an in-memory tmpfs.** It is not
durable and it is not shared between instances. So on Cloud Run, today:

1. **Enrolled devices are lost on every cold start and every deploy.** The
   handset would keep its `device_id` and key while the cloud forgot both, and
   the device refuses to re-enrol itself (`SyncCoordinator.enrol` rejects
   re-enrolment to avoid orphaning its queue). Recovering means an operator
   clearing the app's data.
2. **The operator CLI cannot reach the serving instance.** `issue-code` writes
   to the filesystem of whatever container it runs in. A code minted in a
   `gcloud run jobs` execution, or locally, is invisible to the instance that
   serves `/v1/devices/enrol`. **There is no way to enrol the phone against
   Cloud Run as this bootstrap stands.**

That second point is not a tuning problem, and no flag fixes it —
`--min-instances 1` narrows the window for (1) and does nothing for (2).

### Two honest options

| Option | What it takes | Trade-off |
| --- | --- | --- |
| **A. A small always-on host** (a VM, or a container with a mounted volume) | Deploy the same artifact; point `GATEWAY_JOURNAL_FILE` at a real disk; run `issue-code` by SSH on the same box | Enrolment works today, unchanged code. You manage a host and its TLS (a reverse proxy with a real certificate) |
| **B. A shared durable store** | Implement `GatewayStore` against Firestore, Cloud SQL or GCS | Cloud Run becomes viable and multi-instance safe. Needs the atomic check-and-set that ADR-001 §4 required — Firestore transactions provide it, Sheets still does not |

**Recommendation: A for the first enrolment, B before anything carries
traffic.** A gets the phone enrolled this week with code that is already
tested; B is the real answer and should not be rushed while the device is
still being validated.

A third option — an admin HTTP endpoint that mints codes — is **not**
recommended: it is a credential-issuing endpoint on a service whose IAM must
stay open for the device, and it is the console this phase deliberately does
not build.

## 5. Deployment command *(when you choose to deploy)*

Build context is the **repository root**, because the cloud build is a Gradle
composite consuming `../android-gateway/gateway-core`. A context rooted at
`cloud/` cannot see it.

```bash
# from the repository root
gcloud run deploy rts-cloud-bootstrap \
  --source . \
  --region asia-southeast1 \
  --port 8080 \
  --min-instances 1 \
  --max-instances 1 \
  --allow-unauthenticated \
  --set-env-vars GATEWAY_JOURNAL_FILE=/tmp/gateway-journal.jsonl
```

| Flag | Why |
| --- | --- |
| `--source .` | Uses the root `Dockerfile`; the composite build needs both modules |
| `--region asia-southeast1` | Singapore — nearest region to the Philippines |
| `--min-instances 1` | Reduces cold starts, which erase enrolments (§4). It does **not** make storage durable |
| `--max-instances 1` | **Required.** The store is per-instance; two instances would disagree about which codes are spent |
| `--allow-unauthenticated` | The Android device holds no Google identity, so Cloud Run IAM cannot gate it. Authentication is at the application layer: enrolment by single-use code, everything else by P-256 proof of possession and a 900-second token |
| `GATEWAY_JOURNAL_FILE` | A writable tmpfs path. Cloud Run's filesystem is read-only apart from `/tmp` |

**`--allow-unauthenticated` is not a security relaxation, but it is a
decision.** It exposes `/v1/devices/enrol` to the internet, guarded by a
single-use short-lived code that is stored only as a hash and answers unknown,
used and expired identically. Everything else requires a signature from a key
that cannot leave the handset. `/healthz` returns one field and no state.

## 6. Not done

- Nothing is deployed or provisioned.
- **The container image has not been built here** — no Docker daemon in the
  development environment, and the base images are unreachable. The `Dockerfile`
  is unverified in exactly the way the Android module once was; expect to fix
  something on the first `gcloud run deploy`.
- The Android gateway is unchanged: `cloud_base_url` still points at
  `REPLACE_WITH_CLOUD_HOSTNAME`.
- `SMS_ALLOW_SEND` remains closed.
