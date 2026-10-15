# Plan — Per-site + per-device License Keys (activation + super-admin control)

## Context
Today a shop install is gated only by **login** (email/password, works fully offline) and a per-site
**sync token** baked into the data pack. That means anyone who gets the installer + a login can run
the POS on **any** computer, and we can't stop them. We want to **license each install to a specific
machine** and keep central control:

- Every **site** has its own keys; every **computer** that runs the POS needs its **own unique key**.
- A key must be **activated** before the app will run — without a valid key the shop can't use it.
- The **super-admin** generates keys per site, sees every key + how many exist + which device/when,
  and can **block** a key so that computer's POS stops working.
- If a shop has several PCs, each PC gets its own key; a key can't be shared to a second machine.

This builds directly on the existing per-site sync-token + cloud-health plumbing — the cloud is
already the authority each shop talks to, so it's the natural place to hold and enforce licenses.

## Design decisions (sensible defaults — say the word to change any)
1. **Online activation once, then offline + periodic re-check.** First run must reach the cloud once:
   the device sends `{site, key, machine-fingerprint}`; the cloud validates the key and **binds it to
   that machine**. After that the app runs offline. It re-checks status whenever it's online (on the
   existing sync/ping timer). *This is required — a block can only take effect when the device checks
   in; a purely-offline key can never be revoked.*
2. **Key entered on FIRST RUN of the app** (not in the Inno installer). Same installer for everyone →
   an in-app **Activation screen** on first launch. Keeps the build simple and lets super-admin hand a
   key out separately from the download.
3. **One key = one device (core of the feature).** A key binds to the first machine fingerprint that
   activates it; reusing it on a 2nd machine is **rejected**. Using the **same installer on another PC
   needs ANOTHER unique key**, which the super-admin creates/manages. This *is* "each computer its own key".
4. **Block = lock on next online check — NO time limit.** Once a computer is activated it keeps working
   **offline indefinitely**; a super-admin block only takes effect when that PC next reaches the cloud.
   A legitimately-offline shop is **never** locked out by a timer. (Tradeoff accepted: a shop that
   stays permanently offline can't be remotely blocked — see the realism note below.)
5. **Fingerprint = Windows MachineGuid** (`HKLM\SOFTWARE\Microsoft\Cryptography\MachineGuid`) +
   volume serial, hashed (SHA-256). Stable per machine, readable via PowerShell/`exec` from PHP.
6. **Super-admin is authoritative**; generate / view / block / unblock all happen there.

## Architecture

### A) Cloud data model — new table `license_keys`
`id, company_id (the site), key (unique, formatted e.g. ABCD-EFGH-JKLM-NPQR), status
('unused'|'active'|'blocked'), device_fingerprint (null until activated), device_label (hostname),
activated_at, last_seen_at, blocked_at, created_by, notes, timestamps`.
A site (`companies`) **has many** `license_keys`. Plus a `companies.require_activation` flag (default
OFF). Migration shipped like the recent ones so the app-level **DesktopMigrator** creates it on shops
via OTA.

### B) Cloud backend
- Model `app/Models/LicenseKey.php` (belongsTo Company; `generateUniqueKey()`, `normalize()`).
- **Device-facing** `app/Http/Controllers/LicenseController.php`, authed by the install's existing
  **sync token** (so only a real install of that site can call it):
  - `POST /api/license/activate` `{key, fingerprint, hostname}` → validate key belongs to this
    company, is `unused` (or already bound to this same fingerprint = idempotent re-activate), not
    blocked → set `status=active`, store fingerprint/label/`activated_at`. Returns `{ok, status}`.
  - `POST /api/license/check` `{fingerprint}` → return `{status}` for this device + bump `last_seen_at`.
    Called on the desktop's online sync timer.
- **Super-admin** methods added to the existing `app/Http/Controllers/SuperAdmin/CompanyController.php`
  (same file as the `setOfflineEnabled` / feature toggles), gated automatically by the existing
  **`super_admin` middleware** (`app/Http/Middleware/EnsureSuperAdmin.php`) on the route group at
  `routes/api.php:663`:
  - `licenseKeys($id)` (list keys + status + device + last-seen) · `generateLicenseKey($id,{count})` ·
    `blockLicenseKey($id,$keyId)` / unblock · `destroyLicenseKey($id,$keyId)` · plus a
    `require_activation` toggle. New routes sit next to the existing `companies/{id}/offline` +
    `companies/{id}/desktop/*` routes.

### C) Desktop (install) side — reuse the existing cloud channel + %APPDATA% storage
- New `app/Support/DesktopLicense.php` (desktop-only, mirrors `DesktopDb`/`DesktopMigrator`
  guards + the `SyncToken`/cloud-base-url pattern):
  - `fingerprint()` — read MachineGuid + volume serial via PowerShell/`exec`, SHA-256.
  - `state()` — read the activation record from **`%APPDATA%\ElitePOS-<slug>\license.json`**
    (survives OTA/app updates — same dir family as `.migrated_version`).
  - `activate($key)` — POST `/api/license/activate`; on success write `license.json`
    `{key, fingerprint, status:'active', activated_at, last_checked_at}`.
  - `check()` — POST `/api/license/check` when online; update `status` + `last_checked_at`; mark
    **locked** only when the cloud reports `status=blocked`. **No time-based expiry** — an offline
    device keeps its last-known `active` state indefinitely.
- **Enforcement (reuse the existing token-health path, don't invent a new one):**
  - **Boot:** add a `license:check` artisan command run in `deploy/desktop/launch.bat` right next to
    the existing `sync:verify-token` at line ~119 (refreshes `license.json` before the window opens).
  - **Every request:** extend the existing `app/Http/Middleware/EnsureDesktopDb.php` (already runs on
    every API request and already self-heals DB + runs `DesktopMigrator`) to also read `license.json`
    and return **`423`** (`license_required` when missing, `license_locked` when blocked)
    — on desktop only. This is the hard gate that actually stops the shop working.
  - **Status + badge:** add `license_ok` / `license_reason` to `SyncController@status`
    (`/api/sync/status`) right beside the existing `token_ok` / `token_reason`. The frontend already
    polls this every 20s, so a super-admin block surfaces within one cycle.
- **Frontend**: reuse the existing `token_ok` → **"Setup needed"** badge plumbing in
  `resources/src/containers/layouts/largeSidebar/TopNav.vue` (`syncBadge`) for a parallel
  `license_ok` → **"Locked"** badge, plus two SPA screens: an **Activation screen** (enter key →
  desktop route runs `DesktopLicense::activate`) and a **Locked screen** ("This POS has been
  deactivated — contact your administrator"). Gate them in `main.js`/router beside the existing auth +
  `token_ok` handling. `connectivity.js` already treats a 503/non-200 as offline — the new 423 gets its
  own "needs activation/locked" branch rather than being mistaken for offline.

### D) Super-admin UI
Add a **"License Keys"** subsection inside the existing site **detail modal** in
`resources/src/views/app/pages/superadmin/companies.vue` (right after the Feature-access / Custom-domains
subsections — same proven pattern, no new sidebar item and no new router entry needed).
It shows: generate-N-keys, a table of keys (key, status badge, bound device/hostname, last-seen,
activated-at), **Block / Unblock**, copy, delete — with methods `loadLicenseKeys(id)`,
`generateKeys(row)`, `blockKey(row,keyId)` mirroring the existing `loadFeatures()`/`saveFeatures()`.

## Files (create / modify)
**Cloud (create):** `database/migrations/..._create_license_keys_table.php`,
`app/Models/LicenseKey.php`, `app/Http/Controllers/LicenseController.php` (device-facing activate/check).
**Cloud (modify):** `app/Http/Controllers/SuperAdmin/CompanyController.php` (+ the key methods),
`routes/api.php` (device routes + super-admin routes in the `:663` group),
`SyncController@status` to surface license status to the badge.
**Desktop (create):** `app/Support/DesktopLicense.php`, `app/Console/Commands/LicenseCheck.php`
(the boot `license:check`). **Modify** `app/Http/Middleware/EnsureDesktopDb.php` to add the license
gate and `deploy/desktop/launch.bat` (run `license:check` by the `sync:verify-token` line).
**Frontend (create/modify):** activation + locked Vue views under
`resources/src/views/app/pages/license/`, gate in `resources/src/.../main.js` + router, super-admin
Keys modal in the Sites page `companies.vue`. Rebuild SPA (`npm run production`).
**Reuse (do NOT re-invent):** `app/Support/SyncToken.php@health()` + the `token_ok`/`token_reason`
→ "Setup needed" badge flow (the license gate copies this exactly); `Http::withToken($token)` +
Passport `auth:api` for the cloud endpoints (token's `sub`→company via `BelongsToCompany`);
`app/Support/DesktopDb.php` / `DesktopMigrator.php` (desktop `isDesktop()` guard + the
`%APPDATA%\ElitePOS-<slug>\` dir that survives OTA + migration delivery); the `super_admin` middleware
route group (`routes/api.php:663`); the `cloud_health.json` 12s-cache for the online check.

## Rollout
Ship via **OTA** (DesktopMigrator creates `license_keys` on shops; code lands via `code:update`).
`companies.require_activation` defaults OFF so existing installs keep working until super-admin turns
licensing ON per site + hands out keys.

## Verification (end-to-end, local)
1. Super-admin → a site → **Keys** → generate 2 keys; confirm they list as `unused`.
2. Fresh/test install → first run shows **Activation screen** → enter key 1 → activates, bound to this
   machine's fingerprint; app opens. `license.json` written in `%APPDATA%`.
3. Re-enter key 1 on a *different* fingerprint (simulate) → **rejected** (one key = one device).
4. Super-admin **blocks** key 1 → trigger the desktop online check → app shows **Locked screen**;
   unblock → it recovers on next check.
5. **Offline-forever**: point the cloud URL at a dead host → the activated app keeps working
   **indefinitely** (no timer lock); a block lands only once it can reach the cloud again.
6. **Second PC**: run the same installer on another machine → must enter a *different* key; super-admin
   generates key 2 for it → activates independently (key 1 stays bound to PC 1).
7. `require_activation=OFF` site → install runs with no key (back-compat preserved).

## Realism note (important — stated by the user)
A local license check **discourages** unauthorized use, but because the customer controls the computer,
**no purely-local mechanism can guarantee** a determined user won't bypass it (edit `license.json`,
block the cloud, clone the machine). The goal is to make unauthorized **sharing difficult** and keep
**reliable central control** — not perfect DRM. The server stays authoritative: it binds one key to one
device and can block it the moment the device is online.

## Notes / open items
- Whether super-admin can set a per-site **max key count** is an easy optional knob (default: unlimited).
- Production enforcement needs M3 (prod cloud deploy) so shops check a reachable license server.

## Build + rollout order (agreed)
1. Cloud: migration + `LicenseKey` model + device endpoints (activate/check).
2. Desktop: `DesktopLicense` (fingerprint/activate/check) + `EnsureDesktopDb` gate + `license:check`
   boot + `SyncController@status` fields; frontend activation/locked screens + badge.
3. Super-admin: wire the Sites-modal "License Keys" subsection to generate / block / unblock.
4. **Test on a SEPARATE test install:** offline operation, a tampered `license.json`, duplicate
   activation (same key on a 2nd PC → rejected), and computer replacement (super-admin issues a new key).
5. Deploy cloud changes + OTA the desktop code, then **enable licensing for ONE test shop first**,
   verify, then expand to the other shops.
