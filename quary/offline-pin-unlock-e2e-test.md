# Offline PIN‑Unlock — Consolidated Browser E2E Test (Phase 6)

> Run in **your own browser** (the in‑editor Chrome can't reach `localhost`). Covers Phases 1–5 + the 3 regression fixes from the 2026‑09‑28 review. App: `http://localhost:8890`. **Current bundle SW stamp: `elitepos-shell-174d9fdb5ec67ac8`** (updated 2026‑09‑29 — the older `869b5a96…` stamp in earlier runs is stale; confirm DevTools → Application → Service Workers shows `174d9fdb5ec67ac8` as active after hard‑refresh). Verified 2026‑09‑29 that this bundle contains the shipped feature: `security_pin` chunk emitted, `unlockOffline`/`offlineLocked` in `main.min.js`, and the crypto‑core Node self‑test passes 25/25.

## Before you start
- **Hard refresh first:** open the app, then **Ctrl+Shift+R** (twice if needed) so the browser drops the old service‑worker bundle. Confirm in DevTools → Application → Service Workers that the active SW shows the new build, or in Console there are no stale‑chunk errors.
- Open **DevTools** (F12). You'll use **Application → Local Storage**, **Application → IndexedDB → `elitepos_offline`**, and **Application → Cookies**.
- Log in normally (online) as a **normal company user** (not the super‑admin) — e.g. a test‑pos company user.
- Terminology: "server down" = stop Apache (`httpd`) and/or MySQL so the app goes truly offline; "Lock button" = TopNav user menu → **Lock (offline PIN)**.

---

## A. Baseline — no PIN (backward compatibility)
**A1.** Before enrolling anything, DevTools → Local Storage → `elite_auth_cache` should be **readable JSON** (permissions/user visible). *This is the expected plaintext opt‑out state.*
**A2.** TopNav user menu should **NOT** show "Lock (offline PIN)" (no PIN enrolled yet).
**A3.** Settings sidebar shows **"Offline Unlock PIN"** (below Quick Sale Shortcuts). ✅ = Phase 2 route/link present.

---

## B. Phase 2 — Enrol / validate / persist / change / remove
**B1. Reject short/invalid.** Settings → Offline Unlock PIN → try `12345` (5 digits) → **error** "at least 6 digits". Try `12ab56` → **error** "digits only".
**B2. Reject mismatch.** Enter PIN `135790`, confirm `135791` → **error** "PINs do not match".
**B3. Enrol.** PIN `135790` + confirm `135790` → **success toast**, page now shows **"PIN is set"** with Change/Remove.
**B4. Persist across reload.** **Ctrl+R** (normal reload, still online) → Settings → Offline Unlock PIN still shows **"PIN is set"**. ✅ (persisted in IndexedDB `pinLock`).
**B5. IndexedDB check.** DevTools → IndexedDB → `elitepos_offline` → **`pinLock`** store → one record with `identity`, `salt`, `verifier`, `iterations:210000`, `attempts:0` — and **no `pin` field anywhere** (PIN is never stored). ✅
**B6. Change PIN.** Change → current `135790`, new `246802` ×2 → success. Then Change again with wrong current `000000` → **error** naming remaining attempts.

*(Leave a PIN of `246802` enrolled for section C. If you tripped the lockout in B6, see F3 to reset.)*

---

## C. Phase 4 — Encryption at rest
**C1. Cache is encrypted.** After B3/B6 (PIN enrolled), DevTools → Local Storage → `elite_auth_cache` should now be **`{"v":1,"enc":1,"blob":"…base64…"}`** — **not** readable permissions/user JSON. ✅ = at‑rest encryption working.
**C2. 🔴 CRITICAL regression check (boot guard).** With the PIN enrolled and cache encrypted, do a **full reload (Ctrl+R) while online**. Expected: you stay **logged in**, the app loads normally, and DevTools → IndexedDB → `pinLock` record **still exists** and offline queues are intact. *(If you get logged out or the `pinLock` store is emptied, the boot‑guard fix regressed — STOP and report.)*
**C3. Remove restores plaintext.** Settings → Offline Unlock PIN → **Remove** (confirm). Then Local Storage → `elite_auth_cache` is **readable plaintext** again, and `pinLock` store is empty. ✅ (Then re‑enrol `246802` for the rest.)

---

## D. Phase 3 — Lock / Unlock (fast path, ONLINE via the Lock button)
**D1. Lock.** TopNav user menu → **Lock (offline PIN)**. Expected: the whole app is replaced by the **full‑screen "Locked" unlock screen** (no sidebar/topnav visible behind it).
**D2. Wrong PIN.** Enter a wrong PIN → **error** "Wrong PIN. N attempt(s) left…", and N decrements each try.
**D3. Correct PIN.** Enter `246802` → app restores and lands on **Quick Sale**. ✅
**D4. Lockout → wipe.** Lock again, enter a wrong PIN **5 times**. Expected: message about clearing offline data, then a redirect to **`/login`**. After it lands, IndexedDB `pinLock` is empty and `elite_auth_cache` is gone. ✅ *(Log back in and re‑enrol `246802` to continue.)*

---

## E. Phase 3 — REAL offline boot (the core feature)
**E1. Prep.** Ensure the PIN `246802` is enrolled and you've visited the app online once (so the SW cached it).
**E2. Go offline.** Stop the server (stop `httpd`/MySQL) **or** DevTools → Network → set **Offline**. Then **reload the page**.
**E3. Expected:** the app boots to the **unlock screen** (NOT a bounce to `/login`, NOT a hang). ✅ = Phase 3 offline boot + the "authenticate.js is dead / real gate is the 401 interceptor" analysis holding.
**E4. Unlock offline.** Enter `246802` → the **POS (Quick Sale) opens offline** with your cached products. ✅
**E5. 401 non‑bounce.** While offline‑unlocked, navigate Quick Sale → Pending Sync → back. It must **not** bounce to `/login`. ✅
**E6. Make an offline sale.** Ring up a cash sale offline → it should save with a provisional/reserved number and the pending badge increments. (Leave it queued for section F.)
**E7. Cart key regression check.** Add items to the Quick Sale cart, **reload while still offline**, unlock again → the **cart is still there** (per‑user key resolved from `elite_cache_identity`, not the encrypted cache). ✅

---

## F. Phase 5 — Token‑expiry reconnect banner
**F1. Setup.** Have **≥1 queued offline sale** from E6 (pending badge ≥ 1). Bring the server back up / set Network back to **Online** if you used DevTools.
**F2. Simulate expired token.** DevTools → Application → Cookies (localhost:8890) → **delete `laravel_token`** (and `Stocky_token`). This makes the reachable server reject you as unauthenticated.
**F3. Trigger.** Navigate to any server page or let the sync retry fire. Expected: a **red banner** at the top — "Your session has expired. **N** offline sale(s) are saved and will upload after you sign in." + a **Sign in** button — and **NOT** an abrupt jump to `/login`. ✅
**F4. Recover + sync.** Click **Sign in** → log in → after boot, the **queued sale uploads** (pending badge → 0; the sale appears in the Sales list with a real invoice number). ✅
**F5. No‑queue contrast.** With **no** queued sales, delete `laravel_token` again and hit a server page → you should go **straight to `/login`** (normal expiry, no banner). ✅

---

## G. Shared‑browser / identity change
**G1.** With user A's PIN enrolled, **log out** → confirm `elite_auth_cache`, `elite_pin_identity`, and the `pinLock` store are all **cleared**.
**G2.** Log in as a **different** user B → B has **no** PIN (must enrol their own), and cannot see A's cached data. ✅

---

## H. Cleanup
- Remove any test PIN (Settings → Offline Unlock PIN → Remove) if you don't want it left on the device.
- Delete any test offline sales that synced, if they were throwaway.
- Everything here is on **test‑pos**. Promotion to `elite_pos` is frontend‑only (shared bundle already built) — serve it + hard refresh; the IndexedDB `DB_VERSION 5→6` upgrade happens automatically in‑browser, **no DB migration**.

---

## Pass/fail summary to report back
| # | Check | Pass? |
|---|-------|-------|
| A | No‑PIN plaintext + no Lock item | |
| B | Enrol/validate/persist/change | |
| C1 | Cache encrypted at rest | |
| **C2** | **Reload‑while‑online keeps session + pinLock (critical)** | |
| C3 | Remove → plaintext | |
| D | Lock button → unlock / wrong / lockout | |
| E3 | Offline boot → unlock screen (not /login) | |
| E4–E5 | Unlock offline → POS, no 401 bounce | |
| E7 | Cart survives offline reload | |
| F3–F4 | Session‑expired banner + queued sync | |
| G | Logout/identity wipe | |
