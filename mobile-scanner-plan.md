# Mobile Companion Scanner — Build Plan

**Date:** 2026-11-12
**Scope decided:** Scanner companion **now**; standalone mobile POS **later**.
**Transport decided:** **Both** — LAN-direct primary (instant, offline), cloud-relay fallback (works off-network).

The goal in one line: **install the POS on a phone via a link, pair/login to a shop by scanning that shop's QR, then use the phone's camera to scan products straight into whichever bill is currently open on the laptop POS — switching bills on the laptop re-targets the scans automatically.**

---

## 0. What already exists (reused, not rebuilt)

| Capability | Where | Reuse |
|---|---|---|
| Full PWA (manifest, SW precaching 170+ assets, offline shell, `beforeinstallprompt`) | `public/manifest.json`, `public/sw.js`, `resources/src/main.js:233-250` | Install-via-link is packaging + a slim view, not a new app |
| QR rendering (`qrcode.vue`) | bundled, used by PayQR | Render the pairing QR |
| Per-device pairing + fingerprint + signed license | `app/Models/LicenseKey.php`, `app/Http/Controllers/LicenseController.php`, `app/Support/DesktopLicense.php` | Pattern for mobile device registration + one-time pairing token |
| Passport OAuth + tenant auto-scoping | `AuthController@getAccessToken`, `app/Traits/BelongsToCompany.php`, `app/Http/Middleware/ResolveTenant.php` | Mobile token is a company-scoped Passport token |
| Active bill (cart) + held-bill switching | `quick_sale.vue:602-967` (`bills[]`, `activeIndex`, `switchBill`, `holdBill`), `add_product()` @1551, `increment_qty_scanner()` @1635, `onScan()` @1382 | Inject scanned items via existing add-to-cart path |
| Desktop local server + per-site identity + cloud sync | `deploy/desktop/settings.json:28` (127.0.0.1:8899), `app/Support/DesktopDb.php`, `SyncController`, `SyncPush`/`SyncPull`, `SyncOutbox` | LAN endpoint host + cloud relay host |

## 0.1 The core problem this plan solves

- The open bill lives **only in memory** in `quick_sale.vue` (`bills[activeIndex]`) + `localStorage`. The server has **no idea** which bill is open. → We must register the active bill as a short-lived **scan session**.
- The laptop serves **loopback only** (`127.0.0.1:8899`), DB loopback-only, UA-locked to the desktop shell. A phone **cannot reach it today**. → LAN mode requires opening a *narrow, authenticated* surface to the local network.
- Cloud sync runs every **1–5 min** — far too slow for live scanning. → The scan channel is its own fast path, separate from `sync:all`.

---

## 1. Concepts / data model

**ScanSession** — the "which bill is open" record.
- `id` (uuid), `company_id`, `device_user_id` (who owns the laptop session), `bill_key` (maps to `bills[activeIndex]`), `warehouse_id`, `status` (active|closed), `last_seen_at`.
- Lives on BOTH the laptop's local DB (LAN mode) and optionally cloud (fallback mode). Short-lived; closed on sale complete / tab close / idle timeout.

**ScanEvent** — one queued scan from the phone.
- `id`, `scan_session_id`, `code` (barcode/sku), `qty` (default 1), `created_at`, `consumed_at`.
- Phone appends; laptop drains (poll/SSE) and injects into the active bill, then marks consumed.

**MobileDevice** (mirror of LicenseKey pattern) — a paired phone.
- `id`, `company_id`, `device_label`, `device_fingerprint` (phone-side generated), `token_id` (fk → `oauth_access_tokens`), `paired_at`, `last_seen_at`, `status` (active|revoked).

**PairingToken** — one-time, short-lived QR payload.
- `id`, `company_id`, `token` (random, hashed at rest), `lan_hint` (ip:port, nullable), `expires_at` (e.g. 5 min), `used_at`.

---

## 2. Pairing / QR login flow

1. On the laptop/web POS, Owner opens **"Connect a phone"** → server mints a `PairingToken` (one-time, 5-min expiry) scoped to the current `company_id`, including the laptop's current **LAN IP:8899** when running on desktop.
2. Render a QR encoding: `{ v:1, cloud_url, pairing_token, lan:"192.168.x.x:8899" }`.
3. Phone opens the install link (Phase 1), taps **Scan QR**, reads payload.
4. Phone `POST /api/mobile/pair { pairing_token, device_fingerprint, device_label }`:
   - Validates token (unused, unexpired, company match), creates a **company-scoped Passport token** for a mobile service identity, creates `MobileDevice`, marks token used.
   - Returns `{ access_token, company, lan_hint }`.
5. Phone stores token + `lan_hint`. Now logged in to that shop. Re-pairing is idempotent by fingerprint (reuse LicenseKey rules).

Security: token one-time + short-lived; pairing requires the laptop/Owner to initiate (QR shown only to authenticated session); mobile tokens revocable from a "Paired phones" screen.

---

## 3. Transport = BOTH (LAN primary, cloud fallback)

A single **ScanChannel** abstraction with two providers. The phone picks at scan time; the laptop listens on whatever is available.

### 3a. LAN-direct (primary)
- **Desktop server change:** bind an additional listener (or switch) to `0.0.0.0:8899` so LAN clients can reach it. `deploy/desktop/settings.json:28`, `launch.bat:70`, `my.ini:5`.
- **Firewall:** installer adds an inbound allow rule for TCP 8899 (`installer.iss`).
- **UA-lock carve-out:** `RestrictDesktopToken` / UI-lock must allow a **narrow** route group (`/api/mobile/pair`, `/api/scan/*`) from non-shell clients, token-authenticated only. Everything else stays locked.
- **Same-subnet guard:** mobile scan endpoints reject requests whose client IP isn't on the laptop's LAN subnet.
- Phone `POST http://<lan_hint>/api/scan/push { session?, code, qty }`; laptop `quick_sale.vue` **short-polls** `GET /api/scan/pull` on the LOCAL server (or SSE). No internet required.

### 3b. Cloud-relay (fallback)
- When the phone can't reach `lan_hint` (different network / IP changed), it pushes scans to the **cloud** `POST /api/scan/push` instead.
- For the laptop to receive cloud scans it must be online; `quick_sale.vue` also polls the cloud scan channel when internet is up. (If the laptop is offline AND off-LAN, scanning simply isn't possible — expected.)
- Reuses existing Passport auth + `company_id` scoping; this is a **fast** dedicated poll, independent of the 1–5 min `sync:all`.

### 3c. Phone auto-select
On scan: ping `lan_hint` with a ~400ms timeout → reachable ⇒ LAN; else ⇒ cloud. Show a small badge ("Connected: LAN / Cloud / Offline").

---

## 4. Active-bill wiring in `quick_sale.vue`

- On mount / whenever `activeIndex` or `bills` changes (existing watcher @844-845), **upsert the ScanSession** for the active bill (debounced) → local server (+ cloud if online). `switchBill()` @891 and `holdBill()` @890 therefore re-target scans automatically.
- Add a **scan listener** loop (poll every ~1s or SSE) that drains new `ScanEvent`s and routes each `code` through the existing `onScan()` @1382 → `add_product()` @1551 (re-scan bumps qty via `increment_qty_scanner()` @1635). This reuses *all* current pricing/stock/wholesale logic.
- On sale complete / bill discard / tab close / idle → close the ScanSession.
- Edge cases: product not found in warehouse cache → surface a toast on both laptop and phone; offline laptop → events queue locally and drain when the session is live.

## 5. Phone scanner UI (Phase 1 slim view)
- New lean route e.g. `/m` (or `/app/scan`) — camera viewfinder (reuse the QR scanner component for barcodes/QR), big "last scanned" confirmation, qty +/- , connection badge, and a manual code entry fallback.
- Precache it so it loads offline once installed.
- Keep it out of the heavy `quick_sale.vue` bundle for fast phone load.

---

## 6. Phased delivery

- **Phase 1 — Install-via-link + slim mobile scanner view.** Per-site shareable install link (Super-admin); lean `/m` scanner page; verify PWA install on Android + iOS Safari (iOS install = Share → Add to Home Screen).
- **Phase 2 — QR pairing/login.** `PairingToken` + `MobileDevice` models + `POST /api/mobile/pair`; QR render on laptop/web ("Connect a phone"); "Paired phones" list + revoke.
- **Phase 3 — Live scan-to-open-bill.**
  - 3.1 ScanSession + ScanEvent models/endpoints; register/close session from `quick_sale.vue`; scan-listener loop + inject path.
  - 3.2 LAN-direct: desktop bind 0.0.0.0 + firewall rule + narrow UA carve-out + subnet guard; phone LAN push; laptop local poll/SSE.
  - 3.3 Cloud-relay fallback: cloud push/pull channel; phone auto-select; laptop cloud poll when online.
- **Phase 4 (later) — Standalone mobile POS:** phone rings up full sales + cloud sync; plus hardening (rate limits, pairing expiry audit, token rotation).

## 7. Key risks / decisions still open
- **Security posture:** opening 8899 to the LAN is the biggest change to the current loopback-only model. Mitigate: narrow route allowlist, token auth, same-subnet guard, revocable devices, firewall rule scoped to Private networks only.
- **LAN IP drift (DHCP):** `lan_hint` can go stale → re-pair, or add mDNS/`.local` discovery later.
- **No WebSockets** on PHP built-in server → use short-poll or SSE for the scan listener.
- **iOS PWA limits:** camera works in Safari PWA, but install UX is manual (Add to Home Screen) and background behavior is limited — fine for a foreground scanner.
- **Multi-device:** if two phones pair to one shop, scans from both land in the same active bill (acceptable; document it).

## 8. Testing
- Per workflow memory: stage/verify on **test-pos** first, then elite_pos.
- Scenarios: LAN happy path; cloud fallback (phone on mobile data); laptop offline (LAN still works); bill switch re-targets; re-scan bumps qty; product-not-in-warehouse; token revoke kills a phone; pairing token expiry/replay.
