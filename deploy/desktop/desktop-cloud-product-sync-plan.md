# Desktop → Cloud PRODUCT sync (build on test-pos first)

**Goal:** a product CREATED on a desktop install also appears on the cloud (and stays sellable
there), closing the one gap in two-way sync (today only sales flow UP; master data only flows
DOWN). Catalog is still normally managed on the cloud — this handles shop-floor product creation.

## The hard part: independent product ids
Desktop and cloud assign product ids from **separate** auto-increment sequences, and sales
reference products by **`product_id`** (not code). So a product made on the desktop has a
different id on the cloud. Products ARE unique per `(company_id, code)`, so **code** is the
stable cross-system key. Three coordinated, GUARDED changes:

1. **Capture** (`ProductsController@store`, desktop-only via `SyncOutbox::captureEnabled()`):
   after a successful create, record `('product', $request->except(['image']), company, id, code)`
   to the outbox. `sync:push` already replays non-sale ops → `offline/sync_ops` →
   `OfflineEntities['product']` → `ProductsController@store` on the cloud (idempotent via
   `offline_op_log.client_uuid`). No-op on the cloud.

2. **Pull dedup by code** (`SyncPull`): when a pulled cloud product's `(company_id, code)` already
   exists locally with a DIFFERENT id (= a desktop-origin product that round-tripped), UPDATE the
   existing local row by code and DO NOT insert the cloud id (which would duplicate / hit the
   UNIQUE(company_id, code) index). Cloud-authored products still upsert by id as before.

3. **Sale replay code-fallback** (`canonicalProductId()` used by `check_stock` + `store_sale_details`):
   a sale replayed from another device carries that device's `product_id`. If it doesn't point at
   THIS company's product with the line's `code`, re-resolve the id by code. No-op for same-system
   sales (id already correct) → safe for the live cloud.

## Safety / why this is safe for live elite_pos (shared codebase)
- Change 1 no-ops unless `SYNC_ROLE=desktop`.
- Change 2 lives in `sync:pull`, only ever invoked on a desktop install.
- Change 3 only re-resolves when the payload's id doesn't match the code (never for normal sales).

## Test plan (test-pos)
- Capture: create a product with `SYNC_ROLE=desktop` → one `sync_outbox` row (entity=product).
- Pull dedup: local product (id L, code X) + pull a cloud product (id C, code X) → NO duplicate,
  local row updated, still one product with code X.
- Sale code-fallback: a sale detail with `product_id`=wrong but `code`=X → resolves to the local
  product with code X (stock decremented on the right product).
- Regression: a normal same-system sale is unchanged.

## Status
Building on test-pos (DB) via guarded shared code. NOT promoting to elite_pos until verified.
