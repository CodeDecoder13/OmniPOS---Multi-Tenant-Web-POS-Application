# SociaMart API client: contract OmniPOS assumes

OmniPOS calls a private SociaMart API and exposes no API of its own. This page is what the OmniPOS client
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

Secrets live only in Railway variables, never in git or logs. A store is called only when it has a `sociamart_links` row
with `sync_enabled` (orders and stock also need `online_branch_id`). `{slug}` is the OmniPOS store slug.

## Transport

* HTTPS only, certificates verified, no redirects followed. 5 second timeout.
* 3 retries (4 attempts) with 0.2 s, 1 s, 3 s backoff on connection errors and 5xx. Never on 4xx.
* Every attempt is signed afresh (new timestamp and nonce).
* One 401 triggers exactly one new token and one repeat of the call.
* All paths below sit under `/api/pos/v1`. Every JSON body is UTF-8.

## Login

`POST /oauth/token`, form body: `grant_type=client_credentials`, `client_id`, `client_secret`,
`scope=pos:seller:read pos:orders:read pos:stock:write pos:coupons:redeem`.
Answer: `{"access_token": "...", "token_type": "Bearer", "expires_in": 3600}`.
Cached (encrypted) until 5 minutes before expiry (half of `expires_in` when that is 10 minutes or less), under a cache lock so
only one process fetches. This request is signed like the others (body hash of the form body, no query).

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

Every read answer must carry top-level `"store_slug": "{slug}"`. OmniPOS drops the whole answer, logs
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

* `status`: `placed` (deduct `lines`), `cancelled` (restock everything still outstanding), `returned` (restock `lines`, or everything outstanding when `lines` is absent; needs `return_id`, which must not be `cancel`).
* `quantity`: integer 1 to 100000. `variant_id` is looked up in `sociamart_item_links`; only goods that track stock, only the link's online branch.
* `next_cursor` is required whenever `orders` is not empty. OmniPOS saves it only after every order of the page is applied and reported, so a crash re-delivers the page; repeats are harmless.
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
with it (for example cancel it). Answer: any 2xx. A 5xx or timeout makes OmniPOS keep the cursor and report again next minute;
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

Not built yet (later job); the client method is a stub.

## Logging

Per call: store slug, endpoint name, status, duration in ms. Never tokens, secrets, request or response bodies, customer data
or headers. The HTTP client's exceptions are replaced by `SociaMartApiException` with a fixed message and no chained previous
exception, so a trace cannot carry the Authorization header.

## Jobs

| Command | Schedule | What |
| ------- | -------- | ---- |
| `sociamart:sync-sellers` | every 15 min | plan, status and staff for each store with `sync_enabled`; also run for the user's stores on each sign-in (when the API is on) |
| `sociamart:pull-orders` | every minute, no overlap | orders after the cursor in `sociamart_order_cursors`, one lock per store |
| `sociamart:push-stock-full` | daily 03:00 | queues a full push per store |
| `PushSociaMartStock` job | queued, 30 s delay, unique per store until it starts | delta push after any stock change on a linked product |

On any API failure the last known plan and roles stay; the sync never grants more than it last knew.
