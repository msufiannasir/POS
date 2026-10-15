# Elite POS — Offline Stock Management (Buy Stock Offline → Sync) — Build Plan

**Status:** Draft for approval. **Nothing built yet.**
**Rule:** build & verify on **test-pos** first; promote to `elite_pos` only on explicit approval.
**Grounded in:** `PurchasesController@store()` (line 176 — `product_warehouse.qte += …` at ~232), `AdjustmentController`, the `purchases` table (`company_id` present, **no `client_uuid`**), route `POST /api/purchases` (`Route::resource('purchases', …)`).
**Depends on / reuses:** the offline-mode layer already built (`resources/src/offline/*`, IndexedDB, connectivity, sync engine, 90-day window) — see `ham.md` Part 14, and number pre-allocation Part 15.

---

## 1. Goal (plain language)

While the internet is down, staff can **buy/receive stock** (a purchase). The device shows stock going **up immediately**; when the connection returns, the purchase **uploads to the database**, `product_warehouse` is incremented, and everything reflects — **with no duplicates**. This complements offline sales (which take stock **down**), so the whole stock picture stays manageable offline.

---

## 2. Why it's low-risk: it mirrors offline sales exactly

`PurchasesController@store()` already does, inside a `DB::transaction`:
- `$order->Ref = $this->getNumberOrder();` (a `PR_…` reference),
- inserts purchase details,
- **`$product_warehouse->qte += quantity …`** (adds stock — the mirror of a sale's `-=`).

So we reuse the SAME offline machinery built for sales; the only new server logic is an idempotent **replay** of a queued purchase, plus one line to carry the idempotency key. Purchases only **add** stock, so — unlike sales — there is **no overselling/conflict** to reconcile.

---

## 3. Architecture (reuses the offline layer)

```
OFFLINE (buy):   purchase screen → IndexedDB "purchase_outbox" (payload + client_uuid)
                 + optimistic local stock bump (cached snapshot qty goes up)
RECONNECT:       syncEngine → POST /api/pos/offline_sync_purchases (idempotent, batched)
                 → PurchasesController persistence → product_warehouse.qte += … → tenant DB
AFTER SYNC:      refresh-on-reconnect reloads real stock; Pending Sync shows Purchases synced
```

Same connectivity heartbeat, same 90-day window, same "sync completed → refresh" signal.

---

## 4. Backend changes

| Change | Detail |
|--------|--------|
| **Migration** `add_client_uuid_to_purchases_table` | `purchases.client_uuid` CHAR(36) NULL + **UNIQUE `(company_id, client_uuid)`**. Online purchases stay NULL (unaffected); an offline purchase carries a device UUID → a re-upload after a lost ack is rejected, never duplicated. Guarded/additive. |
| **`PurchasesController@store`** (or an extracted `persistPurchase`) | Set `$order->client_uuid = $request->client_uuid` (NULL online → no behaviour change). If `store()` is monolithic, either add this one line and replay `store()` with a synthetic Request, or extract the transaction body into `persistPurchase($data,$user)` reused by both online and sync (same approach used for sales in Part 14). |
| **New endpoint** `POST /api/pos/offline_sync_purchases` → `PurchasesController@sync_offline_purchases` | Accepts a **batch**; per purchase returns `created`/`duplicate`/`error`. Server-authoritative: `Ref` via `getNumberOrder()`, `company_id` (tenant scope, warehouse fallback for super-admin), `user_id` from the token. Idempotent via the UNIQUE `client_uuid`. |
| **`offline_bootstrap`** extension | Also cache **providers/suppliers** (products, warehouses, units already cached) so a purchase can be built offline. |
| **Route** | `Route::post('pos/offline_sync_purchases', 'PurchasesController@sync_offline_purchases');` |

> Optional (decision #2): reuse the **number pre-allocation** pattern (Part 15) to give offline purchases real `PR_` numbers at creation, via a `reserve_purchase_numbers` endpoint + a device pool. Otherwise offline purchases show a provisional `PUR-XXXX` and get their real `PR_` number on sync.

## 5. Frontend changes

| File | Change |
|------|--------|
| `resources/src/offline/offlineDb.js` | Add a **`purchase_outbox`** store (bump DB version). |
| `resources/src/offline/purchaseSync.js` *(new)* or extend `syncEngine.js` | Drain `purchase_outbox` → `/pos/offline_sync_purchases` on reconnect (alongside the sales drain); reconcile `created`/`duplicate`/`error`; retry with backoff. |
| **Offline purchase screen** (decision #3) | Either a new simple **offline "Create Purchase"** page, or make the existing Create-Purchase page offline-aware: when offline, write to `purchase_outbox` (provisional/real ref) + **optimistically bump the cached stock** so Quick Sale sees it. |
| `resources/src/store/modules/offline.js` | Add pending-purchase count + "purchases synced" signal (mirrors the sales signal). |
| `resources/src/views/app/pages/offline/pending_sync.vue` | Add a **"Purchases"** section (Waiting / Recently synced), like the sales tables. |

## 6. Edge cases

| Case | Handling |
|------|----------|
| Same purchase uploaded twice (lost ack) | UNIQUE `(company_id, client_uuid)` → returned as `duplicate`, never added twice. |
| Multiple devices buying offline | Each purchase adds stock independently on sync — always safe (no conflict, since additions commute). |
| Offline sale then offline purchase of the same product | Local optimistic stock reflects both; server applies both on sync; final `qte` is correct. |
| Stock went negative from offline sales | An offline purchase adding stock corrects it once synced. |
| Provisional vs real `PR_` number | Same choice as invoices (decision #2). |
| 90-day window | Same device window already enforced; applies to purchases too. |

## 7. Build phases (all on test-pos first)

1. **Backend:** migration (`purchases.client_uuid`), one-line/`persistPurchase` change, `sync_offline_purchases` endpoint, `offline_bootstrap` suppliers, route. Verify with a rolled-back DB test (create → stock += , idempotency, company isolation).
2. **Frontend:** `purchase_outbox` store, purchase sync drain, offline purchase capture + optimistic stock, Pending-Sync Purchases section.
3. *(Optional)* purchase-number pre-allocation, if decision #2 = real numbers offline.
4. **Full test** on test-pos (unplug → buy → reconnect → stock up in DB, no dup), then promote on approval.

## 8. Testing checklist

- Offline purchase → saved locally, local stock goes up.
- Reconnect → uploads, `product_warehouse.qte` increased by the right amount, purchase row in `purchases` with its `Ref`.
- Re-upload (same `client_uuid`) → `duplicate`, stock **not** double-counted.
- Two devices buy offline → both sync, stock is the sum, no dup.
- Company isolation maintained (reservations/records tenant-scoped).
- Offline sale + offline purchase of same product → final DB stock correct.

## 9. Risk assessment

Low–medium. Same proven pattern as offline sales; the only live-path touch is one line in the purchase store (NULL online). Additions are conflict-free, so this is actually **safer** than the offline-sales side.

## 10. Open questions before build

1. **Scope:** just **purchases**, or also **stock adjustments** (manual +/− corrections) and **purchase returns**?
2. **Offline purchase numbers:** real **pre-allocated `PR_`** numbers (reuse Part 15 pool) or **provisional → real on sync**?
3. **Offline purchase screen:** a **new simple offline purchase page**, or make the **existing Create-Purchase page** offline-capable?
4. **Who can buy offline:** any POS user, or gated by the existing purchase permission?
