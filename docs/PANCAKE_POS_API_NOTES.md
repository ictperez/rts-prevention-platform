# Pancake POS Open API: research notes (for slice 10)

| | |
| --- | --- |
| **Date read** | 2026-12-12 |
| **Source** | Pancake POS Open API, `https://pos.pancake.vn/developers/api/en` (reached from `api-docs.pancake.vn` → `docs.pancake.biz/pos/api/` → that page) |
| **Status** | **Documented, not yet verified against the owner's shop.** Nothing here has been called. No API key exists in this project |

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
| Money | `cod`, `total_price`, `buyer_paid_amount`, `money_to_collect`. Integers; whole-unit currencies as shown, "other currencies ×100" | **Is PHP stored as pesos or centavos? UNKNOWN.** Verify on a real order before any amount is shown to a customer |
| Courier | `partner.partner_id`, `partner.partner_name`, `partner.extend_code` (tracking number), `partner.extend_update[]`, `tracking_link` | Does `extend_update[]` carry J&T delivery attempts and failure reasons? Bears directly on D4 and U5–U7 |
| Webhooks | Settings → Apps → Webhook/API → Webhook URL. HTTPS only; custom headers allowed; data types include `orders`, `customers`. POST JSON (`WebhookOrderResponse`). Must answer 2xx within 30 s; retried after 10 and 30 more minutes, then dropped | **No signature scheme documented.** Authenticate with a secret custom header, and keep polling as the backstop (§14.4) since retries stop after about 40 minutes |
| Rate limits | Reads < 30/s; writes < 100/s; HTTP 429, error 106, `Retry-After: 1` | — |
| Errors | `success:false`, `message`, `error_code`: 105 invalid key, 106 rate limit, 109 too many wrong keys (5-minute lock), 114 IP not allowed | — |
| Writes (never call while `PANCAKE_ALLOW_WRITES` is closed) | `POST/PUT /shops/{SHOP_ID}/orders[/{ID}]`, `POST …/order_source`, `POST …/orders_returned`, `POST …/orders/arrange_shipment` | Some POSTs are reads (`get_tracking_url`, …): the client must allow-list read paths, not block by HTTP method alone |

## Status vocabulary (`status`) and a first, unapproved mapping to §5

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

## What the owner needs to do, when slice 10 starts (not before)

1. In Pancake POS, create a **shop** API key (Settings → Apps → Webhook/API → API Key). Restrict
   it to the Hostinger server's IP if Pancake allows that.
2. Put the key into the server's `.env` over SSH. **Never** paste it into chat, a ticket or the
   repository.
3. Note the **shop id**. The URL of the POS dashboard usually shows it (CHECK).
