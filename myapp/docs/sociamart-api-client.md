# SociaMart API client: contract SociaMart POS assumes

SociaMart POS calls a private SociaMart API and exposes no API of its own. This page is what the SociaMart POS client
(`app/Services/SociaMart/SociaMartApiClient.php`) sends and expects. Paths and field names are proposals to be fixed
jointly with the SociaMart API ticket; change them in one place (the client, `PullSociaMartOrders`, `SyncSociaMartSeller`).

## Settings (environment variables)

| Variable | Meaning |
| -------- | ------- |
| `SOCIAMART_API_ENABLED` | Master switch, default `false`. Off: no request is ever made. |
| `SOCIAMART_API_URL` | Origin only, `https://...` (no path). `http://` is refused. |
| `SOCIAMART_CLIENT_ID`, `SOCIAMART_CLIENT_SECRET` | OAuth2 client for `client_credentials` (same variables as sign-in). |
| `SOCIAMART_SIGNING_SECRET` | HMAC key for request signing. Separate from the client secret. |
| `SOCIAMART_SYNC_INTERVAL` | Minutes between plan/staff syncs, default 15. |
| `SOCIAMART_ORDER_POLL_MINUTES` | Minutes between order pulls, default 1. |
| `SOCIAMART_STOCK_PUSH_DEBOUNCE` | Seconds a stock push waits to batch changes, default 30. |
| `SOCIAMART_ALERT_STALE_MINUTES` | Minutes without a successful order fetch before an alert, default 10. |
| `SOCIAMART_ALERT_FAILURES` | Failed order pulls in a row before an alert, default 5. |

Secrets live only in Railway variables, never in git or logs. A store is called only when it has a `sociamart_links` row
with `sync_enabled` (orders and stock also need `online_branch_id`). `{slug}` is the SociaMart POS store slug.

### Switching a store on

`php artisan sociamart:link-store {slug} --online-branch={id|name} [--disable]` sets `sync_enabled` and `online_branch_id` on the
store's link row. The branch must belong to that store (a branch of another store is refused). `--disable` turns the sync off and
keeps the branch; without `--online-branch` the current branch is kept. The store owner can do the same on the store's Settings page
(card "SociaMart sync", owner only, same validation), which also shows the status and the last success times.

## Transport

* HTTPS only, certificates verified, no redirects followed. 5 second timeout.
* 3 retries (4 attempts) with 0.2 s, 1 s, 3 s backoff on connection errors and 5xx. Never on 4xx.
* Every attempt is signed afresh (new timestamp and nonce).
* One 401 triggers exactly one new token and one repeat of the call.
* All paths below sit under `/api/pos/v1`. Every JSON body is UTF-8.

## Login

`POST /oauth/token`, form body: `grant_type=client_credentials`, `client_id`, `client_secret`,
`scope=pos:seller:read pos:orders:read pos:stock:write pos:coupons:redeem` plus the optional `pos:buyers:read`; if SociaMart refuses that one as `invalid_scope`, the login is repeated without it and not retried for an hour.
Answer: `{"access_token": "...", "token_type": "Bearer", "expires_in": 3600}`.
Cached (encrypted) until 5 minutes before expiry (half of `expires_in` when that is 10 minutes or less), under a cache lock so
only one process fetches. The cache key includes a hash of the client id and the API URL, so a changed client or address never
reuses an old token. The lock lasts longer than the slowest possible fetch (all attempts timing out plus the backoffs). This request is signed like the others (body hash of the form body, no query).

## Signing

Headers on every request, including the token request:

* `X-SociaMart-Timestamp`: unix seconds.
* `X-SociaMart-Nonce`: 32 random hex characters, unique per request.
* `X-SociaMart-Signature`: lowercase hex `HMAC-SHA256(canonical, SOCIAMART_SIGNING_SECRET)`.

Canonical string: the seven lines below joined by a single `\n`, no trailing newline.

```
SOCIAMART-HMAC-SHA256
{METHOD}                  uppercase, e.g. GET
{PATH}                    the path as sent, e.g. /api/pos/v1/sellers/acme/orders
{QUERY}                   query parameters sorted by name, each rawurlencode(name)=rawurlencode(value), joined by &; empty string if none
{TIMESTAMP}
{NONCE}
{BODY_SHA256}             lowercase hex SHA-256 of the exact body bytes; of the empty string when there is no body
```

SociaMart should refuse a timestamp more than a few minutes off, and a nonce it has already seen.
Authorization is `Bearer {token}`. Writes also carry `Idempotency-Key`.

## Seller isolation

A slug or seller id that is not exactly ours at any depth (an array, a number, null) counts as another seller.

Every read answer must carry top-level `"store_slug": "{slug}"`. SociaMart POS drops the whole answer, logs
`store` and `endpoint` only, and treats it as an error if `store_slug` or `seller_slug` anywhere in it differs from the
slug asked about, or `seller_id` anywhere differs from the linked seller id. Answers to writes may omit `store_slug`, but it is
checked if present.

## Calls

### Plan and status: `GET /sellers/{slug}/plan` (scope `pos:seller:read`)

```json
{"store_slug": "acme", "seller_id": "123", "plan": "small", "plan_status": "active"}
```

`plan`: `micro|small|medium|enterprise`. `plan_status`: `active|past_due|expired|cancelled`. Unknown values change nothing.

### Staff: `GET /sellers/{slug}/staff` (scope `pos:seller:read`)

```json
{"store_slug": "acme", "seller_id": "123",
 "staff": [{"user_id": "55", "pos_role": "manager"}, {"user_id": "56", "pos_role": "cashier"}, {"user_id": "7", "pos_role": "main"}]}
```

`user_id` is the SociaMart user id (`users.sociamart_user_id`). `pos_role`: `main|manager|cashier` mapped to
Owner, Admin, Cashier. A member known to SociaMart but absent from `staff` (or with another role) is deactivated; the store
owner is never touched; people never join a store through this list. A missing or non-array `staff` changes nothing.

### Catalog: `GET /sellers/{slug}/catalog?page=1` (scope `pos:seller:read`)

```json
{"store_slug": "acme", "seller_id": "123", "next_page": null,
 "products": [{"product_id": "1", "name": "Castle", "sku": "CAS", "active": true,
   "variants": [{"variant_id": "p1", "sku": "CAS", "attributes": [], "price": 250.5, "stock": 7}]}]}
```

Each variant becomes one store product linked in `sociamart_item_links`. `stock` (integer) and `active` are optional;
stock is taken once, when the product is first imported, and the store counts it from then on. Products are never deleted.

Optional product field `category`: `{"category_id": 5, "name": "Toys", "slug": "toys", "parent_id": null}` or `null` (a plain name also works). The store's category with that name (any case) is used, or created. It is set only on products this import created and only while the product has no category, so a category the store chose is never changed. `image_url` and `GET /sellers/{slug}/categories` exist on SociaMart but are not used yet.

### Orders: `GET /sellers/{slug}/orders?after={cursor}&limit=50` (scope `pos:orders:read`)

`after` is omitted on the first call. Events are returned oldest first.

```json
{"store_slug": "acme", "next_cursor": "c-9021", "has_more": false,
 "orders": [
   {"order_number": "SM-1001", "status": "placed", "store_slug": "acme", "lines": [{"variant_id": "v-1", "quantity": 2}]},
   {"order_number": "SM-1001", "status": "cancelled", "store_slug": "acme"},
   {"order_number": "SM-1002", "status": "returned", "return_id": "r-1", "store_slug": "acme", "lines": [{"variant_id": "v-1", "quantity": 1}]}
 ]}
```

Money, buyer and time fields on a `placed` event (all optional; scope `pos:buyers:read` is needed for `buyer`, without it orders still arrive with no buyer):

```json
{"order_number": "SM-1001", "status": "placed", "order_status": "paid", "placed_at": "2026-12-20T10:00:00Z", "payment_method": "gcash", "payment_status": "paid",
 "subtotal": 300.00, "shipping_fee": 0, "discount": 20.00, "total": 280.00,
 "lines": [{"variant_id": "v-1", "quantity": 2, "unit_price": 150.00, "line_total": 300.00}],
 "buyer": {"buyer_id": 9, "name": "Ana Cruz", "email": "ana@example.com", "phone": "0917"}}
```

The order is written once per `order_number` after its stock is deducted, as a completed take-out order noted "SociaMart online order (payment method)". Line name is not sent: the linked product's name is used. Without `unit_price` the linked product's price is used. A buyer is matched by email, then phone, and added to Customers only when new. `cancelled` voids the order. `returned` adds the returned lines' value to refunded, once per `return_id`; a return without `lines` refunds everything.

* `status`: `placed` (deduct `lines`), `cancelled` (restock everything still outstanding), `returned` (restock `lines`, or everything outstanding when `lines` is absent; needs `return_id`, which must not be `cancel`).
* `quantity`: integer 1 to 100000. `variant_id` is looked up in `sociamart_item_links`; only goods that track stock, only the link's online branch.
* `next_cursor` is required whenever `orders` is not empty. SociaMart POS saves it only after every order of the page is applied and reported, so a crash re-delivers the page; repeats are harmless.
* The same order number twice, or a repeated cancel or `return_id`, returns the first result and never deducts or restocks twice.

### Stock result: `POST /sellers/{slug}/orders/{orderNo}/stock-result` (scope `pos:stock:write`)

Sent after every order event. `Idempotency-Key`: `{orderNo}` for `placed`, `{orderNo}:cancel`, `{orderNo}:return:{return_id}`.

```json
{"order_number": "SM-1001", "event": "placed", "status": "deducted", "items": [{"variant_id": "v-1", "quantity": 2}]}
{"order_number": "SM-1003", "event": "placed", "status": "failed", "reason": "insufficient_stock", "items": []}
```

`status`: `deducted | failed | restocked | skipped`. `reason` (only with `failed` or `skipped`): `insufficient_stock`,
`unknown_variant` (also untracked goods), `invalid_order`, `order_number_reused`, `no_deduction`, `nothing_to_restock`,
`exceeds_deducted`, `restock_key_conflict`. A failed order is never retried or half applied; SociaMart decides what to do
with it (for example cancel it). Answer: any 2xx. A 5xx or timeout makes SociaMart POS keep the cursor and report again next minute;
a 4xx is logged and skipped.

### Stock push: `PUT /sellers/{slug}/stock` (scope `pos:stock:write`)

Counts of the online branch for linked, stock-tracked products. `Idempotency-Key`: `push-` plus SHA-256 of the body.

```json
{"mode": "delta", "sent_at": "2026-12-18T10:00:00+00:00", "chunk": 1, "chunks": 1,
 "items": [{"variant_id": "v-1", "quantity": 7}]}
```

`mode: delta` carries only changed variants, sent about 30 seconds after the last change. `mode: full` is the daily
reconciliation (03:00 shop time), split into chunks of 500; `chunk`/`chunks` say which part. Answer: any 2xx.

### Coupons: `POST /sellers/{slug}/coupons/redeem` (scope `pos:coupons:redeem`)

Shared codes only; PWD, Senior and Student stay local and never call this. Sent when the cashier enters a code the store does
not know itself. Needs both flags, `sync_enabled` and the `pos.discount` permission. `Idempotency-Key` and `redemption_id` are a UUID
the server derives from a per-cart attempt id kept in the cashier's session, so a double click, retry or second tab sends the same
key and never redeems twice. One shared code per sale. Context only, no customer data: subtotal and currency. The code is never
logged and never stored (only a hash).

Request:

```json
{"code": "SAVE50", "redemption_id": "6f1c...-uuid", "order": {"subtotal": 200.0, "currency": "PHP"}}
```

Answer 200 (must carry `store_slug`, `redemption_id` as sent and `status: redeemed`):

```json
{"store_slug": "acme", "redemption_id": "6f1c...-uuid", "status": "redeemed",
 "discount": {"type": "amount", "value": 50.0, "max_amount": null}, "label": "Summer 50"}
```

`discount.type`: `amount` (pesos off) or `percent` (1 to 100, taken from the order after any manual discount); `max_amount` is an
optional cap (null = none). Anything else counts as a failed call and grants nothing. A refused code answers 4xx with
`{"error": "<code>"}`, where code is `invalid_code`, `not_found`, `expired`, `exhausted`, `already_redeemed`, `min_order_not_met` or
`not_applicable` (other 4xx get a generic message). 5xx, timeouts, 401 and 429 show "unavailable, sell without the code".

The answer is stored in `sociamart_coupon_redemptions`. Checkout receives only the server-issued `coupon_redemption_id`, never an
amount, makes no API call, recalculates the discount from the stored answer (percent and cap against the real order, never more
than the order) and marks it used by that order, so one redemption pays for one sale. The discount is saved as the order's promotion
line (`promotion_discount`, promotion code `SOCIAMART`, an inactive promotion row created per store), so reports, receipts and
refunds treat it like a preset. A refund returns what the customer paid (`total`). SociaMart POS does not tell SociaMart to un-redeem
(the contract has no such call), so a cart abandoned after redeeming keeps the coupon used.

## Logging

Per call: store slug, endpoint name, status, duration in ms. Never tokens, secrets, request or response bodies, customer data
or headers. The HTTP client's exceptions are replaced by `SociaMartApiException` with a fixed message and no chained previous
exception, so a trace cannot carry the Authorization header.

## Sign-in

Signing in with SociaMart syncs the user's linked stores with a short budget: 3 second timeout, one retry, about 8 seconds in all
for every store together. When the API is on but fails, the sign-in payload may still take access away (a removed or lowered POS
role, a lower plan tier, a worse plan status) but never adds any (no upgrade, no reactivation, no recovery). When the API answered,
the payload is ignored; with the API off the payload applies as before.

## Health and alerts

`sociamart:check-health` runs every 5 minutes. For each store with `sync_enabled` it looks for: no successful order fetch for 10
minutes (stores with an online branch), `failure_count` of 5 or more, or no plan/staff sync for three sync intervals. A new link gets
a grace period from when it was switched on. The store owner and every active super admin get one mail per incident (cache key
`sociamart:health:incident:{tenant}`) and one recovery mail. Mails name the store and the problem, never a secret. If the mailer
fails the incident is not recorded and the next run tries again. Times live in `sociamart_order_cursors`: `last_success_at` (orders),
`last_plan_sync_at`, `last_stock_push_at`; the store's Settings page shows them.

## Operator tools

* `sociamart:link-store` (above).
* `sociamart:retry-order {slug} {order_number}` deletes a `failed` `stock_deductions` row (never a completed one), so the order is
  applied the next time SociaMart delivers it (the cursor has moved on, so SociaMart must send it again; replays are safe).

## Jobs

| Command | Schedule | What |
| ------- | -------- | ---- |
| `sociamart:sync-products` | every `sync_interval_minutes`, no overlap | product import for each store with `sync_enabled`; also queued on sign-in and when settings are saved |
| `sociamart:sync-sellers` | every 15 min | plan, status and staff for each store with `sync_enabled`; also run for the user's stores on each sign-in (when the API is on) |
| `sociamart:pull-orders` | every minute, no overlap | orders after the cursor in `sociamart_order_cursors`, one lock per store |
| `sociamart:push-stock-full` | daily 03:00 | queues a full push per store |
| `sociamart:check-health` | every 5 min, no overlap | alerts, see above |
| `PushSociaMartStock` job | queued, 30 s delay, unique per store until it starts | delta push after any stock change on a linked product; pending products live in `sociamart_dirty_products` (one row per product, added atomically, only the rows read are deleted) |

On any API failure the last known plan and roles stay; the sync never grants more than it last knew.

## Order history backfill

When a store is linked, or was linked before the order mirror existed, OmniPOS replays the orders feed from the beginning once, then again about hourly until the feed carries `total` (and buyers). Replaying is safe:

- History is requested with an explicit `after=0` (a poll without `after` is a first poll and returns no orders).
- Stock is never taken twice. Pages up to the cursor the store had already reached are recorded in Orders and Customers only: no stock change, nothing reported back. Orders after that cursor are live and deduct once. A store with no cursor yet does its normal first poll and replays an hour later.
- Orders and Customers are filled per order number without duplicates. An existing order is enriched, not recreated.
- Without `total`, lines are priced at the linked product's current price. With it, the order is corrected on the next replay.
- Status: `order_status` cancelled gives Voided. `payment_status` pending, unpaid or awaiting payment (or an `order_status` containing "pending") gives Pending. Everything else is Completed. A `cancelled` event also voids a Pending order.
- Buyers appear only once SociaMart sends `buyer` (scope `pos:buyers:read`).

### History by date (no second stock deduction)

SociaMart's stock count is copied into a product once (`sociamart_item_links.stock_imported_at`). An order whose `placed_at` is on or before that moment, for every product on the order, is already inside the count: it is recorded in Orders and Customers only. Stock is not touched and nothing is reported to SociaMart. This holds even when the order sits after the store's saved cursor, so a store whose cursor is 0 is covered.

Falls back to the cursor rule (history is everything up to the cursor the store had when the replay began) when `placed_at` is missing, a product has no recorded import time, or the order was already deducted (it then replays from its record, so it is never deducted twice). If an order has some products imported before it and some after, it is treated as live.

### Returns in reports

A `returned` event writes the same records a till refund does: a refund, its lines (each at the discounted price the buyer paid, so top products and commissions net the same money as the payments chart) and negative payments (the discounted amount actually paid back, split across the order's original payment methods in proportion to what was paid with each; the last method takes the rounding cents). So the revenue trend, top products, the payments chart and commissions all net a SociaMart return. These records never move stock; the stock service handles stock on its own.

A returned line whose variant has no linked product on the order cannot be priced, so it refunds **0** and a warning is logged (`SociaMart return line refunds 0`). If nothing on the return can be priced, the return is ignored and its `return_id` is forgotten, so a corrected event can still be applied; refund it by hand from the order meanwhile. Orders mirrored before this change have no refund records and are not rewritten.
