# Installable Browser POS (PWA) — Offline + Cloud Sync — Build Plan

**Product:** Elite POS (Laravel 10 / Vue SPA)
**Approach:** **Browser-based PWA** (Progressive Web App) — NOT a desktop `.exe`.
**Supersedes for this goal:** `desktop-pos-sync-plan.md` / `waqar.md` (desktop route = alternative, not chosen).
**Status:** Plan · Created 2026-10-06

---

## 1. Goal

Each company can **"install" their POS straight from the browser** (a "Download / Install App" button).
Once installed it: 

1. Opens in its **own app-like window** (no tabs / address bar) with the **company's name + logo**.
2. **Works offline** in the browser (service worker caches the app; IndexedDB holds the data).
3. Can be installed on **any PC** by visiting that company's subdomain once and clicking Install.
4. **Syncs to the central cloud database** when internet is available.

No `.exe`, no XAMPP, no install packages — it's the web app made installable and offline-capable.

> **Access control: the Download/Install action is SUPER-ADMIN ONLY.** Only the platform super-admin
> can download/install a site's POS (from the Sites panel). Regular company users never see an install
> or download button. Enforced in the UI (`is_super_admin`) and on the backend (`super_admin` guard).

### One honest limitation (vs desktop `.exe`)
A PWA needs **internet the first time** (to download + cache the app and pull the company's data).
After that first online setup, it runs **fully offline** and syncs later. A desktop `.exe` could install
on a PC that *never* had internet; the browser PWA needs **one online visit** to set up. For almost all
shops (which get online at least occasionally) this is fine — and it's dramatically less work.

---

## 2. Why the browser route fits — most of it already exists ✅

| Capability | Status | File |
|---|---|---|
| Service worker (offline app shell + assets, self-healing) | ✅ built | `public/sw.js` (registered in `resources/src/main.js:230`) |
| IndexedDB offline data layer | ✅ built | `resources/src/offline/offlineDb.js` |
| Offline op queue (capture sales/purchases offline) | ✅ built | `resources/src/offline/offlineOps.js`, `purchaseOffline.js` |
| Connectivity detection + status badge | ✅ built | `resources/src/offline/connectivity.js` |
| Offline dashboard / pending-sync page | ✅ built | `resources/src/views/app/pages/offline/*` |
| Cloud sync (idempotent replay) | ✅ built | `OfflineSyncController@sync_ops`, `OfflineEntities`, `offline_op_log`, `client_uuid` |
| Data snapshot for offline | ✅ built | `OfflineSnapshotController`, `offline/full_snapshot`, `pos/offline_bootstrap` |
| **Web App Manifest** | ⚠️ exists but **NOT linked** in HTML | `public/manifest.json` |
| **"Install App" button / prompt** | ❌ missing | — |
| **Per-company branding in the installed app** | ❌ missing (static manifest) | — |

> **Conclusion:** offline + sync are largely done. The new work is making the app **installable (PWA)**,
> adding the **Install button**, **per-company branding**, and **verifying offline completeness**.

---

## 3. Architecture

```
  COMPANY'S PC (browser / installed PWA)             CLOUD (central)
 ┌──────────────────────────────────────┐          ┌──────────────────────────┐
 │ trader.techsolsint.com (installed)   │          │ techsolspos (Laravel)    │
 │  ├─ Service Worker  → caches app      │  sync    │  ├─ MySQL (all tenants)  │
 │  ├─ IndexedDB       → holds data      │◄─ when ─►│  ├─ /offline/sync_ops    │
 │  ├─ Vue SPA         → the POS UI      │  online  │  ├─ /offline/full_snapshot│
 │  └─ offlineOps queue→ pending txns    │          │  └─ /sync/pull (optional)│
 └──────────────────────────────────────┘          └──────────────────────────┘
      runs offline in the browser                       source of truth
```

- The company opens **their subdomain** (`trader.techsolsint.com`) → the PWA is **scoped to that origin**,
  so it's naturally *their* app with *their* data (tenant = the logged-in user's company, §subdomain docs).
- Offline: the **service worker** serves the cached app; **IndexedDB** serves cached data; new sales go to
  the **offlineOps queue**.
- Online: the queue flushes to the cloud via `sync_ops`; fresh data is pulled via snapshot/pull.

---

## 4. User flow

1. **Super-admin only:** Sites list → **⬇ Download** on a company's row → modal with install link + QR +
   steps. (No one but the super-admin sees this.)
2. **Install (super-admin, once, online):** on the customer's device the super-admin opens the company's
   subdomain and triggers **Install** → the POS installs as an app (own window + icon, company name/logo).
3. **First run (online):** logs in → the app pulls the company snapshot into IndexedDB.
4. **Daily use (offline OK):** sells/buys — saved locally, queued.
5. **When online (automatic):** queued transactions sync up; master data syncs down. Badge shows
   **Synced / Pending N / Offline**.

---

## 5. Build phases

### Phase 1 — Make it installable (PWA wiring)   *(small)*
- **Link the manifest** in the SPA shell blade: `<link rel="manifest" href="/manifest.json">` +
  `<meta name="theme-color" content="#7c4dff">` + apple-touch-icon tags (iOS).
- Confirm HTTPS + service-worker scope `/` (already true on the live subdomains).
- **Exit:** Chrome/Edge show the "Install app" option; installs to its own window.

### Phase 2 — Per-company branding (installed app shows the company)   *(small–medium)*
- Serve a **dynamic manifest**: route `GET /manifest.webmanifest` that reads the request host →
  `company_domains` → company → returns `name`, `short_name`, `icons` (company logo), `theme_color`.
  (So `trader.techsolsint.com`'s installed app is named "Trader" with Trader's logo.)
- Fallback to the static defaults when host isn't a mapped company.
- **Exit:** each company's installed PWA shows their own name + logo.

### Phase 3 — "Download / Install" entry point — **SUPER-ADMIN ONLY**   *(small)*
> **Access rule: only the platform super-admin can download/install.** Regular company users do **not**
> see any install/download button. (Enforced by the super-admin role + the `super_admin` route guard.)

- **Super-admin Sites "⬇ Download" action** (the circled spot in the Sites → Actions column): opens a
  modal with that company's **install link + QR code + 3-step instructions**. The super-admin uses this
  to install the PWA when setting up the customer's device (or hands the link to a trusted operator).
- The install itself uses the browser's `beforeinstallprompt` → native "Install app" prompt, triggered
  **from within this super-admin flow** (e.g. an "Install now on this device" button in the modal when
  opened on the target device), not exposed to normal users.
- **iOS/Safari:** show the "Add to Home Screen" hint inside the same super-admin modal.
- **Gate:** the install UI is rendered only when `currentUser.is_super_admin` (frontend) **and** any
  supporting endpoint is behind the `super_admin` middleware (backend).
- **Exit:** only the super-admin can produce/trigger an install for a site; company users cannot.

### Phase 4 — Offline completeness (verify & close gaps)   *(medium)*
- Audit that a **full offline workday** works end-to-end on the PWA: login (PIN unlock), make sales,
  purchases, returns, payments, print receipts, view products/stock — all from IndexedDB.
- Reuse the existing offline pages/queue; close any screen not yet offline-covered.
- Ensure first-run **snapshot** (`full_snapshot`) caches everything the shop needs.
- **Exit:** disconnect for a day → everything still works.

### Phase 5 — Sync (mostly built — verify & harden)   *(small–medium)*
- **Up:** offline queue → `offline/sync_ops` (idempotent via `client_uuid`). Already built — verify.
- **Down (optional/enhancement):** `GET /sync/pull?since=` to refresh master data (products/prices)
  without a full snapshot. Add if incremental updates are needed.
- Background sync on reconnect + manual "Sync now" button; status badge.
- **Exit:** reconnect → all local txns land in cloud exactly once; master data refreshes.

---

## 6. What syncs, and which way
(Same model as the offline engine — reused.)

| Data | Direction | Strategy |
|---|---|---|
| Sales, Purchases, Returns, Payments, stock moves | **Up** (device → cloud) | Append-only, idempotent `client_uuid`, via `sync_ops` |
| Products, prices, categories, customers, settings | **Down** (cloud → device) | Snapshot on first run; optional incremental `/sync/pull` |
| Invoice numbers | pre-allocated per device | Existing offline invoice-number pre-allocation |

---

## 7. Key decisions & notes

| Topic | Decision |
|---|---|
| Platform | **PWA** (installable web app) — reuses the existing SW + offline + sync. |
| Per-company identity | Natural: each company uses **their subdomain** → scoped origin → their data. |
| Branding | **Dynamic manifest** per host so the installed icon/name = the company. |
| First-run requirement | **One online visit** to install + seed (browser limitation — acceptable). |
| Multi-device | Each installed device syncs independently; cloud merges (idempotent). |
| Data location | Browser-managed (IndexedDB + Cache Storage) — nothing to install. |
| CDN caveat | Keep `sw.js` + `manifest` `no-cache` (already fixed for sw.js via `.htaccess`); purge CDN on bundle deploys. |

---

## 8. Effort & sequencing (much lighter than desktop)

| Phase | Work | Size |
|---|---|---|
| 1. PWA wiring (link manifest) | Blade + meta tags | **Small** |
| 2. Per-company dynamic manifest | 1 route + logic | Small–Medium |
| 3. Install button + admin link/QR | Vue + modal | Small |
| 4. Offline completeness audit | Verify/extend existing offline | Medium |
| 5. Sync verify + optional pull | Mostly exists | Small–Medium |

**First milestone:** Phases 1 + 3 → the POS is **installable** (own window, offline) from any company's
subdomain. Then Phase 2 (branding) + Phase 4/5 (offline completeness + sync hardening).

---

## 9. Testing
- **Install:** visit subdomain → "Install app" → opens in standalone window with company name/icon.
- **Offline day:** disconnect → sell/buy/return/print → all works from IndexedDB.
- **Sync:** reconnect → queued txns appear in cloud exactly once (no duplicates).
- **Branding:** `trader.techsolsint.com` installs as "Trader"; `elite2…` as "Elite2".
- **Multi-device:** two devices offline → both sync → cloud has both.
- **Update:** new bundle deployed → installed PWA updates on next online load (SW self-heal; Ctrl+F5 / CDN purge if needed).

---

## 10. Build checklist (first milestone)
- [ ] Phase 1: link `manifest.json` + theme-color + apple-touch-icon in the SPA shell blade
- [ ] Phase 1: verify "Install app" appears on an HTTPS subdomain
- [ ] Phase 3: super-admin Sites **⬇ Download** action → modal (install link + QR + steps + "Install now") — **gated to `is_super_admin` (UI) + `super_admin` guard (backend)**
- [ ] Phase 3: `beforeinstallprompt` capture used **only inside the super-admin install modal** (no button for normal users)
- [ ] Phase 3: iOS "Add to Home Screen" hint (inside the super-admin modal)
- [ ] Phase 2: dynamic `GET /manifest.webmanifest` (per-host company name/logo/theme)
- [ ] Phase 4: offline workday audit → close gaps; verify first-run snapshot caches everything
- [ ] Phase 5: verify outbound `sync_ops`; add optional `/sync/pull`; "Sync now" + status badge
- [ ] Testing matrix (§9)
