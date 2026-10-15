# Downloadable Offline Desktop POS with Cloud Sync — Build Plan

**Product:** Elite POS (Laravel 10 / PHP 8.1 / Vue SPA / MySQL)
**Companion doc:** `waqar.md` (desktop packaging approach — PHPDesktop + bundled MariaDB)
**Status:** Plan · Not started · Created 2026-10-06

---

## 1. Goal

Add a **"Download" button** to each site in the Super-Admin **Sites** list. Clicking it gives that
company a **standalone desktop POS installer** that:

1. Installs on the shop's PC from **one `.exe`** — no XAMPP / PHP / MySQL / internet required to install.
2. **Runs fully offline** against a **local database** on that PC (works with *zero* internet, indefinitely).
3. When internet is available, **syncs its data both ways** with the central cloud database:
   - **pushes up** the shop's transactions (sales, purchases, returns, payments, stock),
   - **pulls down** master-data changes (products, prices, customers, settings).

End result: each shop operates locally and offline; all data consolidates into the central cloud DB
whenever a connection exists.

### Scope boundary (important)
This is a **true local-first desktop app with its own database** — distinct from the existing
**browser offline mode** (which needs internet to load and treats offline as temporary). This plan
delivers a device that can run for days with no internet and reconcile later.

---

## 2. User-facing flow

1. **Admin (you):** Sites list → click **⬇ Download** on a company's row → receives a per-company installer.
2. **Shop owner:** runs `CompanyName-POS-Setup.exe` → installs → desktop icon appears.
3. **First launch (needs internet once):** the app authenticates, pulls that company's full data snapshot
   into the local DB, then is ready.
4. **Daily use (no internet needed):** cashier sells/buys/returns — all saved to the local DB instantly.
5. **When online (automatic, background):** local transactions upload to the cloud; master-data updates
   download. Status indicator shows "Synced / Pending N / Offline".

---

## 3. Architecture

```
  SHOP PC (offline-capable)                         CLOUD (central)
 ┌─────────────────────────────┐                 ┌──────────────────────────┐
 │ ElitePOS.exe (PHPDesktop)   │                 │ techsolspos (Laravel)    │
 │  ├─ bundled PHP 8.1         │   sync when      │  ├─ MySQL (all tenants)  │
 │  ├─ Laravel app (www/)      │◄── online ──────►│  ├─ /offline/sync_ops    │
 │  ├─ bundled MariaDB (local) │   (HTTPS +       │  ├─ /offline/full_snapshot│
 │  └─ Sync Agent              │    token)        │  └─ /sync/pull (new)     │
 └─────────────────────────────┘                 └──────────────────────────┘
        local-first                                   source of truth
```

- **Desktop shell:** PHPDesktop (embedded Chromium) + bundled PHP + bundled MariaDB (see `waqar.md`).
- **Local DB:** the company's own MariaDB on the shop PC → real offline operation.
- **Sync Agent:** a background process (PHP CLI loop / scheduled task inside the app) that reconciles
  the local DB with the cloud when a connection is detected.
- **Cloud:** the existing production app is the central source of truth and the sync endpoint host.

---

## 4. What already exists (reuse — major head start)

| Capability | File / route | Reuse for |
|---|---|---|
| Idempotent op replay | `OfflineSyncController@sync_ops` · route `offline/sync_ops` | **Push** transactions to cloud |
| 17-entity replay registry | `app/Support/OfflineEntities.php` | Which entities sync + how |
| Per-txn idempotency keys | `client_uuid` on `sales`, `purchases` (+ migrations) | No duplicates on re-send |
| Op queue table | `offline_op_log` (migration `2026_09_14_100001`) | Outbound queue model |
| Full tenant snapshot | `OfflineSnapshotController` · `pos/offline_bootstrap` / `offline/full_snapshot` | **First-run seeding** + master-data pull |
| DB-down resilience | `ServeOfflineWhenDbDown`, `OfflineSpool`, `OfflineReplay` command | Robustness patterns |
| Per-company offline flag | `offline_enabled` on `companies` | Gate who can download |

> The **outbound push** path is largely built. The **inbound pull** (cloud → local master data) and the
> **desktop packaging + per-company installer** are the main new work.

---

## 5. Build phases

### Phase 1 — Desktop base (generic `.exe`)   *(ref: `waqar.md`)*
Deliver a working standalone POS that runs locally.
- Assemble PHPDesktop (Chrome edition) + portable PHP 8.1 + portable MariaDB.
- Copy app into `www/`, `composer install --no-dev`, `npm run build`.
- `start-db.bat` boots MariaDB on a private port (e.g. 3307) using `%APPDATA%\ElitePOS` data dir.
- `settings.json`: window title/icon/size, hide browser chrome.
- `.env`: `DB_HOST=127.0.0.1`, `DB_PORT=3307`, local `APP_KEY`.
- **Exit criteria:** double-click → POS opens in a native window against the local DB, no internet.

### Phase 2 — "Download" button + per-company packaging
- **UI:** add a ⬇ **Download** action in `superadmin/companies.vue` (Actions column).
- **Backend:** `SuperAdmin/CompanyController@downloadDesktop($id)`:
  - Issues a **per-company sync token** (store hashed; see §7).
  - Produces a **config bundle** (`company_id`, cloud base URL, sync token, company name/branding)
    that personalises a pre-built installer — OR stamps a config file the generic installer reads on
    first run (avoids rebuilding the 200 MB installer per company).
  - **Recommended:** ship ONE generic installer; the Download button hands over a small signed
    **activation file** (`elitepos-activation.json`) the app imports on first launch. Lighter + simpler.
- **Exit criteria:** Download gives an installer + activation that ties the device to one company.

### Phase 3 — First-run activation & local seeding
- On first launch, the app reads the activation file → calls cloud `offline/full_snapshot` (authenticated
  by the sync token) → loads the company's products, categories, customers, suppliers, warehouses,
  users, settings, price lists into local MariaDB.
- Create local admin/cashier logins (seeded from the snapshot's users).
- **Exit criteria:** after one online activation, the shop runs fully offline with their real data.

### Phase 4 — Sync engine (the core)
Two directions, run by the **Sync Agent** on a timer + on reconnect:

**4a. Outbound (local → cloud)** — reuse `offline_op_log` + `sync_ops`
- Every local transaction (sale/purchase/return/payment/stock-adjust/transfer…) is written to the
  local DB **and** enqueued in `offline_op_log` with a `client_uuid`.
- When online, batch-POST queued ops to cloud `offline/sync_ops`; mark acked/rejected per op.
- Idempotent (client_uuid) → safe retries, no duplicates. Append-only → no conflicts.

**4b. Inbound (cloud → local)** — new `GET /sync/pull?since=<ts>`
- Cloud returns master-data rows changed since the last pull (products, prices, categories, customers,
  suppliers, warehouses, users, settings) + tombstones for deletes.
- Apply to local DB (upsert by id; last-write-wins on master data).
- Track `last_pulled_at` per device.

**4c. Connectivity + status**
- Reuse the fast reachability probe pattern (fsockopen/ping) to detect online/offline.
- UI badge: **Synced** / **Pending N** / **Offline** (reuse the existing net-badge component).
- **Exit criteria:** sell offline for a day → reconnect → all sales appear in cloud; a price edited in
  cloud appears on the device after next pull.

### Phase 5 — Security, updates, packaging
- **Auth:** per-company sync token (Bearer), scoped server-side to that `company_id` only (reuse the
  tenant guards). Revocable from the Sites panel.
- **Updates:** version check on launch → prompt to download new installer (or small in-app updater).
- **Installer:** Inno Setup wraps the folder → `CompanyName-POS-Setup.exe` (~150–250 MB).
- **Data location:** `%APPDATA%\ElitePOS\<company>` (avoids Program Files write-blocks).

---

## 6. What syncs, and which way

| Data | Direction | Strategy |
|---|---|---|
| Sales, Purchases, Returns, Payments | **Up** (device → cloud) | Append-only, idempotent via `client_uuid` |
| Stock movements / adjustments / transfers | **Up** | Op log replay (`OfflineEntities`) |
| Products, prices, categories, brands, units | **Down** (cloud → device) | Upsert, last-write-wins, incremental `since` |
| Customers, suppliers | **Both** | Up for new (device), down for cloud edits |
| Users, roles, settings, branding | **Down** | Upsert |
| Invoice numbers | **Up**, pre-allocated | Reuse offline invoice-number pre-allocation (block per device) |

---

## 7. Security model
- Each download mints a **sync token** bound to one `company_id`; stored **hashed** in the cloud DB
  (new `device_tokens` table: `id, company_id, token_hash, device_label, last_seen_at, revoked_at`).
- All sync endpoints require the token and are **server-side scoped** to that company (a device can
  never read/write another tenant's data).
- Tokens are **revocable** from the Sites panel (kill a lost/stolen device).
- Sync over HTTPS only.

---

## 8. Key risks & decisions

| Topic | Decision / note |
|---|---|
| **DB engine on device** | Bundle **MariaDB** (not SQLite) → zero code rewrite (raw SQL, yajra, composite indexes work). |
| **Installer per company** | Ship ONE generic installer + a small **activation file** per company (avoids per-company 200 MB builds). |
| **Inbound conflict** | Master data = last-write-wins; transactions = append-only (no conflict). |
| **Clock skew** | Use server timestamps for `since` cursors; device sends `client_uuid`, not authoritative times. |
| **Partial sync / crashes** | Per-op ack + idempotency makes re-sync safe; `offline_op_log` is the durable queue. |
| **Initial data size** | Large catalogs → snapshot may be big; support chunked/paged snapshot pull. |
| **Multi-device per shop** | Each device syncs independently to cloud; cloud is the merge point. Device A won't see Device B's sale until both sync. |

---

## 9. Effort & sequencing (rough)

| Phase | Work | Size |
|---|---|---|
| 1. Desktop base | PHPDesktop + MariaDB + packaging | Medium |
| 2. Download button + activation | UI + endpoint + token | Small–Medium |
| 3. First-run seeding | Mostly exists (`full_snapshot`) | Small |
| 4a. Outbound sync | Mostly exists (`sync_ops`, op log) | Small–Medium |
| 4b. Inbound pull | **New** `/sync/pull` + apply logic | **Medium–Large** |
| 4c. Connectivity/status | Reuse existing offline UI | Small |
| 5. Security/updates/installer | Token table, Inno Setup, updater | Medium |

**Critical path = Phase 1 (desktop base) → Phase 4b (inbound pull).** Everything else leans on
existing offline infrastructure.

**Recommended first milestone:** Phases 1–3 → a per-company desktop POS that installs, seeds once,
and runs offline. Then Phase 4 to make data flow back to the cloud.

---

## 10. Testing strategy
- **Offline endurance:** install → disconnect → run a full day of sales/purchases → verify local integrity.
- **Reconnect sync:** reconnect → verify every local txn lands in cloud exactly once (idempotency).
- **Inbound:** edit a product price in cloud → verify device updates after pull.
- **Two devices:** both sell offline → both sync → cloud has both, no duplicates.
- **Token revocation:** revoke a device → verify it can no longer sync.
- **Crash/retry:** kill mid-sync → restart → no duplicates, queue drains.

---

## 11. Build checklist (first milestone)
- [ ] Phase 1: assemble PHPDesktop + portable PHP + portable MariaDB; app runs locally in a window
- [ ] Phase 1: `start-db.bat`, `settings.json`, local `.env` (port 3307, `%APPDATA%` data dir)
- [ ] Phase 2: ⬇ Download action in `superadmin/companies.vue`
- [ ] Phase 2: `CompanyController@downloadDesktop` + sync token mint + activation file
- [ ] Phase 2: `device_tokens` table + revoke UI
- [ ] Phase 3: first-run activation → `full_snapshot` → seed local MariaDB
- [ ] Phase 4a: enqueue local txns → push via `offline/sync_ops`
- [ ] Phase 4b: `GET /sync/pull?since=` + apply master-data upserts
- [ ] Phase 4c: connectivity badge + background sync timer
- [ ] Phase 5: Inno Setup installer + update check
- [ ] Testing matrix (§10)
