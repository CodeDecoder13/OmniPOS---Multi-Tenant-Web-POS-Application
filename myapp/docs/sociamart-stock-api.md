# SociaMart stock API

Base: `/api/v1/stores/{slug}/stock`. Server-to-server only.

- Auth: `Authorization: Bearer <SOCIAMART_SERVICE_TOKEN>` (one shared token, compared with `hash_equals`). Wrong or missing token: 401. Empty token configured: 503. `SOCIAMART_LINK_ENABLED` off: 404. Throttled at 120 requests per minute per IP.
- Isolation: the slug picks the store. Only variants in that store's `sociamart_item_links` resolve, and only the link's `online_branch_id` is ever read or changed. Unknown slug, no link, sync disabled or no online branch: 404 (indistinguishable).
- Errors are JSON. Validation and stock failures: 422 `{message, errors: {items: [...]}}`.
- Quantities are positive integers, 1 to 100000. Up to 100 lines; a repeated `variant_id` is summed.
- Only goods products that track stock are accepted (services and made-to-order items give 422).

## GET /stock[?variant_ids=a,b]
`200 {"items": [{"variant_id": "v1", "quantity": 7}]}` for the online branch (0 if no stock row). `variant_ids` filters (comma list or array, max 500).

## POST /stock/deductions
Body `{"order_number": "ORD-1", "items": [{"variant_id": "v1", "quantity": 3}]}`.

- `order_number` (max 100 chars) is the idempotency key, unique per store. It is case-sensitive; surrounding spaces are trimmed.
- First call: 201 `{order_number, items, replayed: false}`. All lines deduct in one transaction, rows locked in product id order.
- Same order number and same body (line order ignored): 200 with the first result, `replayed: true`, nothing deducted.
- Same order number, different body: 409.
- Not enough stock, unknown variant or untracked product: 422, nothing deducted. Failures are not recorded, so the same order number can be retried later (for example after restock).

## POST /stock/restocks
Body `{"order_number": "ORD-1", "restock_id"?: "r1", "items"?: [...]}` for cancelled or returned orders.

- No `items`: restores everything still outstanding (deducted minus already restocked). Without `restock_id` the key is `cancel`, so a second cancel is a replay (200, `replayed: true`, nothing restored).
- With `items`: partial return, each line limited to deducted minus already restocked, otherwise 422. `restock_id` is required (and may not be `cancel`); send a unique one per return; retrying the same `restock_id` and body is a replay, a different body is 409.
- Order never deducted (or its deduction failed): 404. Nothing left to restock: 422.
- Stock goes back to the branch the deduction took it from.

Every change writes an inventory adjustment (`sociamart_order`, `sociamart_cancel`, reference `sociamart_order` / `stock_deductions.id`) and low-stock alerts fire as for POS sales.

## Not yet decided
Mapping is one SociaMart variant to one OmniPOS product (`sociamart_item_links`). OmniPOS variation groups, add-ons and bundles are not mapped; there is no UI or endpoint yet to create item links.
