# Elite POS — Offline Mode & Auto-Sync — Full Build Plan

**Status:** Scope CONFIRMED 2026-09-08 (see §8) — awaiting go-ahead to start Phase 1. **Nothing built yet.**
**Confirmed scope:** Browser-offline/PWA (no LAN server) · cash-only offline · overselling allowed + flagged at sync · **90-day** max offline window.
**Rule:** Build and verify on **test-pos** first, then promote to elite_pos — only on explicit approval.
**Grounded in:** `app/Http/Controllers/SalesController.php` (`store()` @ line 201, `getNumberOrder()` @ line 1185), `resources/src/views/app/pages/sales/quick_sale.vue`.

---

## 1. Goal (plain language)

Cashiers must keep making **cash sales when the internet is down**. Sales save on the device, show a clear "OFFLINE" sign, and **upload automatically** when the internet returns — **with no duplicates and no cashier effort**. The cloud stays the main source of truth.

---

## 2. What works vs what doesn't (set expectations)

| Works offline | Does NOT work offline |
|---|---|
| Open POS app (via PWA) | Real invoice number (assigned on upload) |
| Make a cash sale | Card / online payment (cash only) |
| Print provisional receipt | Live/accurate stock (uses last snapshot) |
| Auto-upload on reconnect | Prevent overselling (flagged after upload) |
| No-duplicate protection | See other devices'/branches' data |
| Use cached products/prices/customers | New products/price changes made elsewhere |

These limits are normal for every offline POS.

---

## 3. Architecture

```
ONLINE:    quick_sale.vue → axios → POST /api/sales (store)       → tenant DB
OFFLINE:   quick_sale.vue → IndexedDB (cached refs) → Outbox queue
RECONNECT: Outbox → POST /api/sales/sync (idempotent, batched)    → tenant DB → mark synced
```

Four building blocks:
1. **PWA / Service Worker** — app loads with no internet.
2. **IndexedDB cache** — products, prices, taxes, clients, warehouses, units.
3. **Outbox queue** — pending offline sales, each with a client UUID.
4. **Sync endpoint** — idempotent server route reusing existing `store()` logic.

---

## 4. Build phases

### Phase 1 — Server foundation (safety-critical) — ✅ BUILT & VERIFIED ON test-pos (2026-09-08)

> **Correction discovered during build:** offline sales come from Quick Sale, which posts to **`pos/create_pos` → `PosController@CreatePOS`**, NOT `SalesController::store()`. So Phase 1 was built against `PosController`. Fortunately its persistence is already split into reusable private methods (`create_pos_sale`, `store_sale_details` — which already stamps `company_id` and honours `keep_stock` —, `check_stock`, `record_sale_payment`), so instead of a risky rewrite, **`sync()` replays each queued sale's exact payload through those same methods**. The live `CreatePOS` path was left untouched (zero regression risk); full de-duplication into one named method is a documented follow-up.
>
> **What shipped to test-pos:**
> - **1.1** Migration `2026_09_08_100001_add_client_uuid_to_sales_table` — `sales.client_uuid` CHAR(36) NULL + UNIQUE `(company_id, client_uuid)`. Verified: column + index exist; a duplicate `(company_id, client_uuid)` insert is rejected (`ER_DUP_ENTRY`), online sales (NULL uuid) unaffected.
> - **1.2** `create_pos_sale()` now carries `client_uuid` (NULL online → no behaviour change).
> - **1.3** `POST /api/pos/offline_sync` → `PosController@sync_offline_sales`: idempotent batch replay (`created` / `duplicate` / `error` per sale), server-authoritative Ref/company/user, overselling flagged not blocked (`stock_conflict`).
> - **1.4** `GET /api/pos/offline_bootstrap` → `PosController@offline_bootstrap`: tenant snapshot (warehouses, clients, categories, brands, units, accounts, products, per-warehouse stock).
> - Routes registered; PHP lint clean. **Not yet promoted to elite_pos.** Pending: end-to-end HTTP test with a real token + payload (natural to do alongside Phase 2–4 once the device produces real offline payloads).


**1.1 Add idempotency key**
- Migration: add `client_uuid` (CHAR 36) to `sales`, **unique per company** (`company_id` + `client_uuid`).
- Purpose: the same offline sale can be uploaded twice (lost ack) but only saved once.

**1.2 Refactor `store()` into a shared method**
- Extract the `DB::transaction` body (`SalesController.php:213`) into `persistSale($payload, $user)`.
- Both online `store()` and the new `sync()` call it → one correct code path for tenant stamping, stock, payments.
- **No behavior change to the existing online flow.**

**1.3 New endpoint: `POST /api/sales/sync`**
- Accepts a **batch** of queued sales.
- For each sale:
  - If `client_uuid` already exists for this company → return existing record, **do not create a duplicate**.
  - Else call `persistSale()`:
    - `Ref` assigned by server `getNumberOrder()` (`:219`) — never by the device.
    - `company_id` / `->tenant()` and `user_id` come from the **authenticated token**, never from device data (guards the known bulk-insert tenant-stamp bug).
    - Stock decrement runs inside the transaction (`:273`).
- Returns per sale: `{ client_uuid, server_id, Ref, status: created|duplicate|error }`.

**1.4 Offline bootstrap endpoint: `GET /api/pos/offline-bootstrap`**
- Returns tenant snapshot: products + current stock, prices, tax rates, clients, warehouses, units.
- Everything `quick_sale.vue` needs to build a sale offline.

### Phase 2 — Frontend data layer — ✅ BUILT ON test-pos (2026-09-08)

> Native IndexedDB wrapper `resources/src/offline/offlineDb.js` (stores `refdata`/`outbox`/`synced`, no new dependency); connectivity heartbeat `connectivity.js` (navigator.onLine + 20s ping to `GET /api/ping`, added as `PosController@ping`); snapshot cache + 90-day-window helpers `refCache.js`; reactive Vuex module `store/modules/offline.js`; init in `main.js`. Build compiles clean.


**2.1 IndexedDB** (library: `Dexie` or `idb`)
- Stores: `refdata`, `outbox`, `synced`.

**2.2 Connectivity detection**
- `navigator.onLine` **plus** a heartbeat ping to the API (because `onLine` is true even on Wi-Fi with no real internet).

**2.3 Reference caching**
- On login/online, call `offline-bootstrap`, store in `refdata`, refresh periodically. Show snapshot timestamp.

### Phase 3 — Frontend sale flow — ✅ BUILT ON test-pos (2026-09-08)

> `quick_sale.vue`: `Submit_Payment` branches online (unchanged POST) vs offline (`saveOfflineSale` → outbox with a device `client_uuid` + provisional ref `OFFLINE-XXXXXXXX`); shared `buildSalePayload()`; 90-day window enforced (blocks new offline sales past the limit); cash-only offline (`paymentMethods` computed) + offline banner in the pay modal. Build compiles clean.


**3.1 Submission logic in `quick_sale.vue`**
- Online → `POST /api/sales` (unchanged).
- Offline → generate `client_uuid`, write to `outbox`, show **provisional receipt** ("Provisional — final invoice pending sync").

**3.2 Cash-only offline**
- Hide card payment option while offline (Stripe block needs internet).

### Phase 4 — Auto-sync engine — ✅ BUILT ON test-pos (2026-09-08)

> `resources/src/offline/syncEngine.js`: drains outbox → `POST /pos/offline_sync` in batches of 25; per-sale reconciliation (`created`/`duplicate` → move to `synced` with real Ref+server_id & delete from outbox; `error` → keep for retry); retry with exponential backoff (5s→60s); concurrency guard; `syncNow()` for the Phase 6 button. Triggered from `main.js` on reconnect + on boot when online; also refreshes the snapshot (resets 90-day window). Build compiles clean. **Not yet HTTP-tested end-to-end with a real token/payload.**


- On `online` event / successful heartbeat, drain `outbox` → `/api/sales/sync` in batches.
- Update each sale with real `Ref` + `server_id`, move to `synced`.
- Retry with backoff; UUID guarantees retries never duplicate.
- Fully automatic; no cashier action.

### Phase 5 — PWA / offline app load — ✅ BUILT ON test-pos (2026-09-08)

> `public/sw.js` (runtime-caching service worker: navigations network-first w/ cached-shell fallback, static assets incl. hashed chunks cache-first, `/api/*` never cached), `public/manifest.json` (installable, standalone), manifest/theme-color/apple-touch-icon in `master.blade.php`, SW registered in `main.js`. Opens offline after one online visit (localhost + HTTPS are secure contexts). Runtime caching (not Workbox precache) → a route not visited online won't have its chunk cached; fine for the POS use case. Build compiles clean.


- Service worker precaches the built app shell (JS/CSS/fonts).
- Network-first for API, cache-fallback for assets.
- App opens with net fully off.

### Phase 6 — UI sections for staff — ✅ MOSTLY BUILT ON test-pos (2026-09-08); 6.4 pending

> Built: **6.1** top-bar connectivity badge (`TopNav.vue`, Online/Offline/Syncing + pending count → links to the page); **6.2** Pending Sync page `resources/src/views/app/pages/offline/pending_sync.vue` at route `/app/offline/pending` (waiting-to-upload + recently-synced tables, provisional→real Ref); **6.3** "Sync Now" button; **6.5** after-sync stock-conflict flags on synced rows + admin summary line. Build compiles clean.
>
> **NOT built — 6.4 admin per-company "Enable Offline Mode" toggle:** needs a small backend addition (a per-company setting + gating the offline flow on it). Offline mode is currently always-on for POS users. Deferred as the one remaining sub-item.


**6.1 Online/Offline badge (top bar, always visible)**
- 🟢 Online · 🟠 OFFLINE — saving on device · 🔵 Syncing… · ✅ All Synced

**6.2 "Pending Sync" page**
- Table: Provisional # · Time · Amount · Status (Waiting / Uploaded → real Ref).

**6.3 "Sync Now" button**
- Manual force-sync (auto-sync still runs on its own).

**6.4 Admin toggle (Settings)**
- "Enable Offline Mode" per company/shop; fits existing permission model.

**6.5 After-sync report (admin)**
- Flags issues, e.g. "Stock went negative on 2 products (sold offline by two tills)."

---

## 5. Trade-offs (business decisions to confirm)

| Issue | Reality | Handling |
|---|---|---|
| Overselling | Can't check live stock offline | Allow, flag negatives after sync |
| Stale data | Snapshot may be old | Show snapshot age |
| Card payments | Need internet | Cash-only offline |
| Token expiry mid-outage | Token may lapse | Grace period; validate at sync |
| Provisional Ref | Real number only after sync | Reprintable after sync |
| Offline window | Device could stay offline indefinitely | **Hard 90-day limit** since last sync; block new offline sales after that until reconnect/revalidate (§8a) |

---

## 6. Testing checklist

- Kill net mid-sale → saved locally, provisional receipt.
- Reconnect → syncs, gets real `Ref`, no duplicate.
- **Ack-loss test:** server saves then drops response → device retries → still one sale.
- Two devices sell last unit offline → both sync → negative stock **flagged**.
- Line items appear on synced invoice (guards `company_id` bug).
- App opens with net fully off (service worker).
- Token expired during outage → queued sales still sync.
- **90-day window:** simulate `lastSyncAt` > 90 days → new offline sales are blocked with a clear message; queued sales remain intact and still upload on reconnect; a successful sync resets the window.

---

## 7. Rollout order

1. Phase 1 (server) on test-pos.
2. Phases 2–4 (frontend + sync) on test-pos.
3. Phase 5 (PWA).
4. Phase 6 (UI sections).
5. Full offline drill on test-pos (unplug internet, sell, reconnect).
6. Promote to elite_pos.

---

## 8. Decisions — CONFIRMED (2026-09-08)

All four scoping questions are answered. These are now fixed requirements for the build.

1. **Scope — Browser-offline / PWA.** The POS must keep working **in the browser** when the internet drops, with **no local XAMPP/LAN server** required. (The LAN-server alternative is dropped.)
2. **Offline payments — Cash only.** Card / Stripe payments require internet and are hidden/disabled while offline.
3. **Overselling — Allowed, then flagged.** Offline sales are permitted even if cached stock is insufficient. At sync, the server compares against **actual** stock and flags any overselling/conflict for the admin (§6.5). Sales are never blocked offline for stock reasons.
4. **Maximum offline window — 90 days.** A device may keep making offline sales for up to **90 days** since its last successful sync/revalidation. After 90 days it must **reconnect and successfully sync/revalidate before any further offline sales are allowed** (enforcement in §4a).

---

## 8a. Requirement added by decision #4 — the 90-day offline window

Because the offline window is now a hard limit, the build must add:

- **Track "last successful sync/revalidation" timestamp** per device (in IndexedDB `refdata`), updated on every successful bootstrap refresh **and** every successful outbox drain.
- **On each offline sale attempt**, compute `now − lastSyncAt`:
  - **≤ 90 days** → allow the offline sale (normal offline flow, §3.1).
  - **> 90 days** → **block new offline sales**; show a clear message ("Offline limit reached — reconnect to continue selling") and keep the outbox intact. Existing queued sales are untouched and still upload when back online.
- **Config:** store the window as a single constant (`OFFLINE_WINDOW_HOURS = 24 * 90` — 90 days in hours) so it is easy to change later.
- **Clock-tamper note:** the check uses the device clock, which a user could roll back. This window is a **safety guard, not a security control**; the authoritative revalidation still happens server-side at sync (token check + stock/`client_uuid` reconciliation). Acceptable for this use case.
- **UX:** the offline badge (§6.1) shows the remaining window (e.g. "OFFLINE — 21 h left"); the "Pending Sync" page (§6.2) surfaces the last-sync time.
