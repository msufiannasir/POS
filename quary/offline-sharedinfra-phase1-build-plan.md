# Build Plan — Offline Shared Infrastructure + Phase 1 (insert-only transactions)

**Milestone goal:** a reusable offline framework, plus these actions working offline:
Sale Returns, Purchase Returns, Quotations, Adjustments, Transfers, Expenses, Deposits,
Sale/Purchase Payments.
**Built/verified on test-pos first.** Each item needs a real-browser test on the shop PC
(the Claude cloud browser can't reach localhost).

Reuses the proven offline-sales pattern: mint a `client_uuid` on the device → queue the same
payload the online screen POSTs → on reconnect a server endpoint replays it through the
EXISTING `store()` controller method, deduped by `client_uuid`. (Same idea as
`PosController@sync_offline_sales` reusing `create_pos_sale`.)

---

## A. Architecture

```
 OFFLINE (browser)                         RECONNECT / DB UP (server)
 ┌───────────────────────────┐            ┌────────────────────────────────────┐
 screen.save(payload)         │            │  POST /api/offline/sync_ops {ops[]} │
   └─ offlineOps.queue(       │  drain     │    OfflineSyncController@sync_ops   │
        entity, 'create',     │ ─────────► │      for each op:                  │
        payload)              │  (opSync   │        dedupe via offline_op_log    │
        → IndexedDB op_outbox │   Engine)  │        dispatch entity → @store()   │
                              │            │        log {client_uuid→real_id}    │
 (also best-effort → server   │            │      return per-op results         │
  spool file, durability)     │            └────────────────────────────────────┘
 └───────────────────────────┘
```

Insert-only (Phase 1) means every op only ADDS a row referencing EXISTING records, so there is
no edit-conflict and (almost) no ID remapping — the safest slice to build the framework on.

---

## B. Shared infrastructure

### B1. Server — idempotency + op log  (1 migration)
`database/migrations/xxxx_create_offline_op_log_table.php`
```
offline_op_log
  id
  company_id            index
  client_uuid           }  UNIQUE(company_id, client_uuid)  ← central dedupe
  entity                 e.g. 'sale_return','quotation','expense'
  op                     'create' (Phase 1) | 'update' | 'delete' (later)
  target_id  nullable    real DB id of the created row (also the temp→real id map)
  status                 'applied' | 'error'
  message   nullable
  applied_at
  timestamps
```
One central table instead of adding `client_uuid` to 8 tables. It doubles as the **ID-remap
registry** (client temp id ↔ `target_id`) that Phase 2 will need.

### B2. Server — generic dispatcher
`app/Http/Controllers/OfflineSyncController.php` → `sync_ops(Request)`
- Route (authed): `POST /api/offline/sync_ops` (add near the other offline routes in api.php).
- For each op `{client_uuid, entity, op, payload}`:
  1. `authorizeForUser` + bind user (set request user resolver + `Auth::setUser`, as the replay
     command already does).
  2. If `offline_op_log` already has this `(company_id, client_uuid)` → return `duplicate`
     (+ its `target_id`). Never double-apply.
  3. Look up the entity in the **adapter registry** (B3), call its handler inside a
     `DB::transaction`, capture the new id, write `offline_op_log`.
  4. Return `{client_uuid, status: created|duplicate|error, target_id, message}`.
- Mirrors `sync_offline_sales` structure (per-item try/catch, UNIQUE-race handled as duplicate).

### B3. Server — entity adapter registry
`app/Support/OfflineEntities.php` — maps `entity → callable` that rebuilds a Request from the
payload and calls the existing controller `store()`, returning the created model id:
```
'sale_return'     => fn($req) => app(SalesReturnController::class)->store($req),      // id from response/model
'purchase_return' => fn($req) => app(PurchasesReturnController::class)->store($req),
'quotation'       => fn($req) => app(QuotationsController::class)->store($req),
'adjustment'      => fn($req) => app(AdjustmentController::class)->store($req),
'transfer'        => fn($req) => app(TransferController::class)->store($req),
'expense'         => fn($req) => app(ExpensesController::class)->store($req),
'deposit'         => fn($req) => app(DepositsController::class)->store($req),
'sale_payment'    => fn($req) => app(PaymentSalesController::class)->store($req),
'purchase_payment'=> fn($req) => app(PaymentPurchasesController::class)->store($req),
```
Each `store()` already does validation, tenant stamping, stock/balance side effects — we reuse
it unchanged (proven approach). A thin adapter extracts the new id (most `store()`s return JSON
with the model, or we capture the max id created in the txn).
> Small per-entity glue only where a `store()` returns a redirect instead of the model.

### B4. Client — generic outbox (IndexedDB)
`resources/src/offline/offlineDb.js`: bump `DB_VERSION` 3 → 4, add stores:
```
op_outbox : { keyPath: 'client_uuid' }   // pending ops of ANY entity
op_synced : { keyPath: 'client_uuid' }   // applied ops (kept for audit/retry visibility)
```
Record shape:
```
{ client_uuid, entity, op:'create', payload, created_at, status:'pending'|'error',
  attempts:0, last_error:null, depends_on:[] }   // depends_on unused in Phase 1
```

### B5. Client — queue helper + generic sync engine
- `resources/src/offline/offlineOps.js` — `queue(entity, op, payload)`: mint uuid, write
  `op_outbox`, best-effort `serverSpool.push(entity, record)`, kick the engine if online.
- `resources/src/offline/opSyncEngine.js` — modeled on `syncEngine.js`: batch `op_outbox` (25),
  `POST offline/sync_ops`, move `created|duplicate` → `op_synced`, keep `error` with backoff
  (5s→60s). Bind to the same connectivity online/offline transitions and Vuex counters.
- Register the engine alongside the existing sales/purchase engines in `connectivity`/store boot.

### B6. Client — read cache (warmup + bootstrap)
Extend `resources/src/offline/warmup.js` to cache each Phase 1 screen's CREATE-form reference
data, and add the sources to `PosController@offline_bootstrap` (or a new `offline/bootstrap_ext`):
| Screen | Ref data to cache offline |
|---|---|
| Sale Return | recent sales (to return against) + products/warehouses |
| Purchase Return | recent purchases + products/warehouses |
| Quotation | clients, products, warehouses |
| Adjustment / Transfer | warehouses, products |
| Expense | expense categories, accounts |
| Deposit | deposit categories, accounts |
| Payments | open invoices (sale/purchase) + accounts |

### B7. Client — Pending Sync UI
Extend `resources/src/offline/pending_sync.vue` to also list `op_outbox`/`op_synced` grouped by
entity, with status, error text, manual "retry", and (later) conflict badges.

### B8. ID-remap scaffolding (built now, EXERCISED in Phase 2)
`offline_op_log.target_id` records the real id per `client_uuid`. `opSyncEngine` learns a
`tempId → realId` map from sync results and can rewrite `payload` references in still-pending
ops before sending. Phase 1 references only existing ids, so this path is built but idle.

---

## C. Phase 1 — wire each feature

For EACH feature (start with **Sale Returns** as the vertical slice, then repeat):
1. **Screen save branch**: in the create screen's submit method, when `!isOnline`,
   call `offlineOps.queue('<entity>','create', payload)` instead of the axios POST
   (exactly the `quick_sale.vue` online/offline branch).
2. **Cache its ref data** in `warmup.js` (B6) so the screen renders offline.
3. **Register the adapter** in `OfflineEntities.php` (B3).
4. **Test** server replay (curl/artisan) + browser flow (manual).

Feature → existing `store()` to reuse:
| Entity | Controller@store |
|---|---|
| sale_return | `SalesReturnController@store:168` |
| purchase_return | `PurchasesReturnController@store:167` |
| quotation | `QuotationsController@store:154` |
| adjustment | `AdjustmentController@store:103` |
| transfer | `TransferController@store:113` |
| expense | `ExpensesController@store:122` |
| deposit | `DepositsController@store:102` |
| sale_payment | `PaymentSalesController@store:131` |
| purchase_payment | `PaymentPurchasesController@store:128` |

---

## D. Testing

**Server (I can run these on test-pos):** for each entity, craft a valid payload, POST a batch to
`/api/offline/sync_ops` (or seed + replay), then assert: row created, `offline_op_log` written,
re-sending the same `client_uuid` returns `duplicate` with no second row (idempotency), a broken
payload is `error` and NOT applied. (Same method used to verify the sales spool + replay.)

**Browser (shop PC, manual per feature):** load online once (warm cache) → stop MySQL →
create the record → confirm "saved offline / pending" → restart MySQL / log in →
confirm it appears in the live list and in `offline_op_log`.

---

## E. Sequencing & effort

1. **B1–B3 server framework** (op log + dispatcher + registry) — M
2. **B4–B5 client framework** (offlineDb v4 + offlineOps + opSyncEngine) — M
3. **Sale Returns vertical slice** end-to-end (B6/B7 + C for one entity) — S/M  ← proves the whole path
4. **Roll remaining 8 features** (each = adapter + screen branch + cache) — M
5. **Server-spool durability hook** for ops (reuse `serverSpool`) — S
6. **Pending Sync UI** for ops — S

**Total: ~L–XL (roughly 2–4 weeks).** Frontend changes require an `npm run prod` rebuild + SW
cache bump each deploy.

## F. Key decisions (confirm before build)
1. **Central `offline_op_log`** for dedupe/id-map (recommended) vs. per-table `client_uuid`
   columns like sales/purchases. Plan assumes the central log.
2. **One generic `sync_ops` endpoint** (recommended) vs. per-entity endpoints. Plan assumes generic.
3. **Cash-only offline for payments** (mirrors the sales rule) — no card/credit offline.
4. Start the vertical slice with **Sale Returns** (or pick another first feature).
