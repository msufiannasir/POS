# Offline PIN‑Unlock — ONE‑PAGE Fast Pass

> Run in **your own Chrome** on the shop PC (`http://localhost:8890`) — the automated browser can't reach localhost.
> Full detail / troubleshooting: `offline-pin-unlock-e2e-test.md`. This is the 10‑minute critical‑path subset.

## Prep (once)
- [ ] **Ctrl+Shift+R** (twice if needed). DevTools → Application → Service Workers → active SW = **`174d9fdb5ec67ac8`**.
- [ ] Log in as a **normal company user** (not super‑admin). Keep DevTools open on **Application** (Local Storage · IndexedDB `elitepos_offline` · Cookies).

## Online basics
- [ ] **No‑PIN state:** Local Storage `elite_auth_cache` = **readable JSON**; TopNav user menu has **no** "Lock" item; Settings sidebar shows **"Offline Unlock PIN"**.
- [ ] **Enrol:** Settings → Offline Unlock PIN → `12345` rejected (needs 6 digits); set PIN `246802` ×2 → **"PIN is set"**.
- [ ] **Persist:** normal reload (Ctrl+R) → still "PIN is set". IndexedDB `pinLock` has one record with `salt`/`verifier`/`iterations:210000` and **no `pin` field**.
- [ ] **Encrypted at rest:** Local Storage `elite_auth_cache` now = **`{"v":1,"enc":1,"blob":"…"}`** (not readable JSON).

## 🔴 CRITICAL #1 — boot guard (must pass)
- [ ] With PIN enrolled + cache encrypted, **full reload (Ctrl+R) while ONLINE** → you stay **logged in**, app loads, `pinLock` record **still exists**, offline queues intact.
  *(Logged out / `pinLock` emptied = boot‑guard regression → STOP & report.)*

## Lock / unlock (online, fast)
- [ ] TopNav → **Lock (offline PIN)** → full‑screen unlock overlay (no sidebar behind).
- [ ] Wrong PIN → "N attempt(s) left" and N decrements. Correct `246802` → lands on **Quick Sale**.

## 🔴 CRITICAL #2 — real offline boot + it's the "works offline" proof (must pass)
- [ ] Ensure PIN enrolled + visited online once. **Stop Apache/MySQL** (or DevTools → Network → **Offline**). **Reload.**
- [ ] App boots to the **unlock screen** — NOT a "can't connect" page, NOT a bounce to `/login`.
- [ ] Enter `246802` → **Quick Sale opens offline** with cached products.
- [ ] Navigate Quick Sale → Pending Sync → back: **no** bounce to `/login`.
- [ ] Ring a **cash sale** offline → saves with a number, pending badge **+1**. Add cart items, **reload while offline**, unlock → **cart still there**.

## Reconnect + sync (finishes the offline proof)
- [ ] Bring server back / Network → Online → queued sale **auto‑uploads**, pending badge → **0**, sale appears in **Sales list** with a real invoice #.

## Session‑expired banner (brief)
- [ ] With ≥1 queued sale, delete cookies `laravel_token`+`Stocky_token`, hit a server page → **red banner** "session expired … N sale(s) will upload after sign in" + **Sign in** (NOT an abrupt `/login`). Sign in → queued sale syncs.
- [ ] With **no** queued sale, delete `laravel_token` again → straight to `/login` (normal, no banner).

## Logout / identity (brief)
- [ ] Logout → `elite_auth_cache`, `elite_pin_identity`, and `pinLock` store all **cleared**. Different user → has **no** PIN, can't see prior user's data.

## Cleanup
- [ ] Remove the test PIN (Settings → Remove) and delete any throwaway offline sales that synced.

---
**Report back:** the two 🔴 CRITICAL blocks + the reconnect‑sync line are the pass/fail that matter; tell me any that fail (with the DevTools symptom) and I'll triage against the code. Everything here is on whichever DB `.env` points to — behavior is identical (shared bundle); v1 has **no DB migration** (IndexedDB `v5→6` auto‑upgrades in‑browser).
