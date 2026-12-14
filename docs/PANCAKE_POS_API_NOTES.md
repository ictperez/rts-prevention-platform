# Pancake POS Open API: research notes (for slice 10)

| | |
| --- | --- |
| **Date read** | 2026-12-12 |
| **Source** | Pancake POS Open API, `https://pos.pancake.vn/developers/api/en` (reached from `api-docs.pancake.vn` → `docs.pancake.biz/pos/api/` → that page) |
| **Status** | **Documented, not yet verified against the owner's shop.** Nothing here has been called. No API key exists in this project |
| **Re-read** | 2026-12-14, for slice 10: list and single-order endpoints, fields, currency unit, errors |
| **Observed on the owner's shop** | 2026-12-14, read-only, via `pancake:probe`: a shop API key is accepted on `/shops/{SHOP_ID}/orders` and the single-order call, but `GET /shops` answered **403, error 105** with the same key (listing shops appears to need an account key; the shop id was taken from the POS URL instead). `order_currency` was `PHP` and `cod` matched the POS screen in whole pesos. The window returned the same orders whether sent as seconds or milliseconds, all updated inside it, and narrowing it from 7 days to 1 cut the result from 246 to 73 pages (page size 5): **the date filter is applied**, and the seconds the sync sends work |
| **Implemented** | Slice 10, read-only: `web/src/Infrastructure/Pancake/`, `web/src/Domain/Pancake/`, `web/src/Application/PancakeSync.php`. Owner steps: `docs/HOSTINGER_DEPLOYMENT.md` §9 |

The owner pointed to `https://docs.pancake.biz/pancake/st-f12/st-p1`. That page documents the
**Pancake chat/inbox** API ("messages, conversations and more"), not Pancake POS. The POS API
lives on the POS developers site above.

**How these notes were gathered.** The pages were fetched and summarised by a web-fetch tool.
Part of the order page came back truncated and summarised, so every field below must be
re-read on the source page before code depends on it (CLAUDE.md §14.3). Pages read:
`/developers/api/en`, `…/authentication`, `…/order`, `…/webhooks`, `…/errors`, `…/schemas`.
Not yet read: `…/webhook` (webhook configuration API), `/developers/mcp/en`, `/developers/apps/en`.

## What the docs say

| Topic | Documented | Open question |
| --- | --- | --- |
| Base URL | `https://pos.pages.fm/api/v1` | — |
| Auth | Query parameter `api_key`. A **shop** key is made in POS: Settings → Apps → Webhook/API → API Key → Add. An **account** key: Account → API Key → Create (shown once) | Query-string keys end up in server access logs: the client must never log full URLs. Which key type is narrower? Use the narrowest |
| IP restriction | Error 114 "IP not allowed" exists | Can a key be restricted to the Hostinger server's IP? If so, do it |
| List orders | `GET /shops/{SHOP_ID}/orders`; `page_size` (default 30), `page_number`; `updateStatus` (e.g. `updated_at`) with `startDateTime`/`endDateTime` as unix seconds; `filter_status[]`, `search`, `include_removed` | Maximum `page_size` |
| Get order | `GET /shops/{SHOP_ID}/orders/{ORDER_ID}` | — |
| Customer | `bill_full_name`, `bill_phone_number`, `customer.name`, `shipping_address.{full_name, phone_number, address, full_address, province_id, district_id, commune_id}` | How PH barangay/city/province map to these ids |
| Items | `items[]`: `product_id`, `variation_id`, `quantity`, `variation_info` | — |
| Money | `cod`, `total_price`, `buyer_paid_amount`, `money_to_collect`. Integers in the unit named by `order_currency`. 2026-12-14 re-read: `PHP` is whole pesos; the POS-internal code `PHP100` is centavos (×100) | **Documented, not observed.** The mapper reads `cod` with the unit from `order_currency` and refuses an order whose currency is missing or unknown. `pancake:probe` prints the raw fields so the owner can compare them with the POS screen before `pancake:start` |
| List response | `{data, page_number, page_size, success, total_entries, total_pages}`. The list items lack `order_currency`, the money totals and the address names | The sync reads each changed order in full with the single-order call; the list is only used to find what changed |
| Date window unit | `startDateTime`/`endDateTime` as unix timestamps | **Seconds or milliseconds: not stated.** The sync sends seconds; `pancake:probe` asks both ways and warns if only milliseconds return orders |
| Courier | `partner.partner_id`, `partner.partner_name`, `partner.extend_code` (tracking number), `partner.extend_update[]`, `tracking_link` | Does `extend_update[]` carry J&T delivery attempts and failure reasons? Bears directly on D4 and U5–U7 |
| Order source / store (read 2026-12-14) | `GET /shops/{SHOP_ID}/order_source` → OrderSource: `id` ("in the order source list, page entries return the page ID"), `name` ("page name for page entries"), `alias_name`, `parent_id`, `shop_id`, `link` ("Fixed source link (Webcake landing link)"). On the **order**, only `page_id` ("Facebook page ID") is described; `order_sources`, `account`, `account_name`, `link`, `p_utm_*`, `post_id`, `ad_id`, `ads_source` appear only in examples, undescribed. The Order schema (120 attributes) is collapsed on the page | **Which order field names the store / WebCake landing is not documented.** The owner says each order carries its WebCake landing (2026-12-14). `pancake:sources` prints the order-source list and the source fields of a few orders, read-only and without customer data, so the mapping is decided on what the shop returns |
| Webhooks | Settings → Apps → Webhook/API → Webhook URL. HTTPS only; custom headers allowed; data types include `orders`, `customers`. POST JSON (`WebhookOrderResponse`). Must answer 2xx within 30 s; retried after 10 and 30 more minutes, then dropped | **No signature scheme documented.** Authenticate with a secret custom header, and keep polling as the backstop (§14.4) since retries stop after about 40 minutes |
| Rate limits | Reads < 30/s; writes < 100/s; HTTP 429, error 106, `Retry-After: 1` | — |
| Errors | `success:false`, `message`, `error_code`: 105 invalid key, 106 rate limit, 109 too many wrong keys (5-minute lock), 114 IP not allowed | — |
| Writes (never call while `PANCAKE_ALLOW_WRITES` is closed) | `POST/PUT /shops/{SHOP_ID}/orders[/{ID}]`, `POST …/order_source`, `POST …/orders_returned`, `POST …/orders/arrange_shipment` | Some POSTs are reads (`get_tracking_url`, …): the client must allow-list read paths, not block by HTTP method alone |

## Status vocabulary (`status`) and the mapping slice 10 uses

**Still a proposal for the owner to approve.** Slice 10 implements it in
`web/src/Domain/Pancake/PancakeStatusMap.php` with the cautious choices noted below: where a
code's meaning is not settled it maps to `UNKNOWN`, which is recorded and leaves the order where
it was, rather than guessed.

| Code | Pancake | Slice 10 maps to |
| --- | --- | --- |
| 0, 17 | New, Waiting for confirmation | `ORDER_CREATED` |
| 1 | Confirmed | `ORDER_CONFIRMED` |
| 11, 12, 13, 20 | Restocking, Wait for printing, Printed, Purchased | `ORDER_PROCESSING` |
| 8, 9 | Packaging, Waiting for pick up | `ORDER_PACKED` |
| 2 | Shipped | `COURIER_HANDOVER` (J&T tracking, later, moves it on) |
| 3, 16 | Received, Collected money | `DELIVERED` |
| 4, 5 | Returning, Returned | `RTS` |
| 6 | Canceled | `ORDER_CANCELLED`: terminal (D7, decided by the owner 2026-12-14) |
| 7 | Deleted recently | `UNKNOWN`: owner decision |
| 15 | Partial return | `UNKNOWN`: owner decision |

The original proposal, kept for the record:

| Code | Pancake | Proposed §5 state |
| --- | --- | --- |
| 0 | New | `ORDER_CREATED` |
| 17 | Waiting for confirmation | `ORDER_CREATED` |
| 1 | Confirmed | `ORDER_CONFIRMED` |
| 11, 12, 13, 20 | Restocking, Wait for printing, Printed, Purchased | `ORDER_PROCESSING` |
| 8 | Packaging | `ORDER_PACKED` |
| 9 | Waiting for pick up | `ORDER_PACKED` |
| 2 | Shipped | `COURIER_HANDOVER` / `IN_TRANSIT` (needs courier detail to tell apart) |
| 3, 16 | Received, Collected money | `DELIVERED` |
| 4 | Returning | `RTS` in progress (D7-style modelling question) |
| 5 | Returned | `RTS` |
| 15 | Partial return | **UNKNOWN**: needs an owner decision |
| 6 | Canceled | Cancellation (D7, still open) |
| 7 | Deleted recently | **UNKNOWN**: probably exclude |

This is a proposal for review, not a decision. Any code not in the table maps to `UNKNOWN` and
raises a `SystemEvent` (§5.4).

## Who gets an awareness SMS from a Pancake order

- Only an order **created after `pancake:start`** and still at or before `ORDER_PACKED` when first
  seen takes the normal intake path, so the `ORDER_CREATED` automation fires. Everything else is
  imported as **history**: stored where Pancake says it is, never messaged.
- The phone is the delivery recipient's (`shipping_address.phone_number`), falling back to the
  billing phone. A number that does not normalise to `+63…` is kept raw and not messaged.
- Every message still passes the send gates. With `SMS_RECIPIENT_SCOPE` at its default only the
  staff allowlist is reachable; a customer's message stays `QUEUED` in the outbox and is never
  released later, even when the scope is widened.

## What the owner needs to do

The steps are in `docs/HOSTINGER_DEPLOYMENT.md` §9.
