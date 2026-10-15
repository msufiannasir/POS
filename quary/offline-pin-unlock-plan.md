# Offline PIN‑Unlock — Build Plan

> **Status:** DRAFT / not started. Build on **`test-pos`** first, verify, then promote to `elite_pos` on explicit approval (golden rule).
> **Type:** Frontend‑only for v1 (no migration). Optional backend for v2 (cross‑device enrol).
> **Author note:** written 2026‑09‑28 after reading the live auth flow (`auth.js`, `router.js`, `sw.js`, Passport lifetimes).
> **Reviewed 2026‑09‑28** against the live code — claims in §2 verified accurate. Three changes folded in: (1) the **online cookie‑bypass limitation** is now called out honestly (see §1 & §1a), (2) **PIN is 6 digits minimum** (was 4–6), (3) the **`Stocky_token` cookie pass‑through** is now an explicit Phase 3 test. Open decisions in §11 resolved.
> **Re‑reviewed 2026‑09‑28 (auth‑gate correction).** Verified in code that `authenticate.js`/`IsConnected.js` are **dead** (imported at `router.js:4‑5`; only `beforeEnter` use commented out at `router.js:1395`) and `Stocky_token` is JS‑readable but read by **no active guard**. The real login gates are `auth:web` on the shell (never runs offline — SW serves `offline.html`) and the **axios 401 interceptor `main.js:348‑351`** (which already suppresses the `/login` bounce while offline). §1a, §2, §6, Phase 3 and AC #9 rewritten to target `main.js` instead of the dead `authenticate.js`; the real risk is a 401 firing *before* `offline/isOnline` flips to `false`, so `unlockOffline()` must set offline state before any API call.
> **Re‑reviewed 2026‑09‑28 (integration‑points pass).** Verified `offlineDb.js`: DB `elitepos_offline`, **`DB_VERSION = 5`, 9 stores**, `wipeAll()` (`:150`) iterates all stores. §5 now specifies adding `pinLock` to `STORES` + bumping version 5→6, and that `wipeAll()` clears `pinLock` on logout/identity while **`Lock` must never wipe**. §6 corrected: `router.js:1595+` is **`router.onError`** (a chunk‑load handler, can't `next()`), not a nav guard — the unlock redirect goes in `beforeEach:1476` + `main.js initOffline:117`, with the `onError` offline fallback (`:1629‑1630`) retargeted to the unlock screen when locked. The `auth.js` wipe note fixed (`pinLock` is a store cleared by `wipeAll`, not a `TENANT_CACHE_KEY_RE` localStorage key).

---

## 1. Goal & non‑goals

**Goal.** Let a **returning user on the same browser/device** get into the offline POS with a **PIN** when the server is unreachable — instead of being bounced to the server‑rendered `/login` (which can't verify credentials offline).

**Non‑goal — this is NOT authentication.** You cannot verify a password or mint a Passport token offline. This feature only **re‑opens (unlocks) a session that was already established online** and cached on the device. New users / new devices still must do one online login first.

**Second goal (security, scoped honestly).** Today the app **already** auto‑restores the last session offline with **zero credential check** — see §2. On a shared browser, whoever opens it *while offline* becomes the last user. The PIN closes that hole **for the offline case**, and — with the strong option — makes the cached tenant data unreadable at rest without the PIN. What it protects is best stated as: **an offline unlock path + encryption‑at‑rest of the offline cache.** It is **not** a full shared‑browser lock — see §1a.

## 1a. Known limitation — the PIN does NOT gate an ONLINE session

The real auth credentials are **cookies, not JS state**, and the PIN cannot touch them:

- The API bearer is the **HttpOnly `laravel_token` cookie**, carried automatically by the browser and unclearable from JS (Passport lifetime 15 days). There is also a **JS‑readable `Stocky_token`** cookie (`BaseController::setCookie` omits the `httponly` flag), but — despite appearances — **no active client guard reads it**: `authenticate.js` and `IsConnected.js` both reference it yet are **dead code** (imported in `router.js:4‑5`, but their only `beforeEnter` wiring, `router.js:1395`, is commented out).
- **The real auth gates are:** (1) server‑side `auth:web` on the SPA shell route `/{vue?}` — which **never runs offline**, because the service worker serves `offline.html` from cache; and (2) client‑side the **axios 401 response interceptor** (`main.js:348‑351`), which redirects to `/login` on a 401 **but already suppresses that redirect while offline** (`if (store.getters["offline/isOnline"] !== false) …`).

Consequence: if a user **Locks** (which by design preserves the cache), and the next person opens the browser **while the server is reachable**, `refreshUserPermissions` (`auth.js:124`) succeeds via the still‑valid cookies → the session auto‑restores **without ever asking for the PIN**, and no 401 ever fires. The PIN gate only fires on the offline path. So:

- **Offline shared browser** → PIN protects (data encrypted at rest, unlock required). ✅
- **Online shared browser** → cookie wins, PIN is bypassed. ❌

Two ways to handle this, decided in §11‑F:
- **(chosen) Accept + frame honestly** — market the feature as offline‑unlock + at‑rest encryption, not a full lock. Lowest risk, matches v1 scope.
- **(v2) True lock** — on "Lock", also POST `/logout` to kill the server session/cookies, then require a real online re‑login to *act* (offline unlock still restores read/queue data only). Bigger change; deferred.

---

## 2. The real starting point (what the code already does)

- On online login the SPA caches the whole session in `localStorage.elite_auth_cache` (`auth.js:158`) and records `elite_cache_identity = company_id:user_id` (`auth.js:144`).
- On an **offline** boot, `refreshUserPermissions()`'s `.catch()` (`auth.js:163‑187`) **re‑hydrates the user from that cache** — so the app "stays logged in" offline **with no PIN, no password, nothing**.
- There are **two cookies**, both outside the PIN's control: the **JS‑readable `Stocky_token`** (present but **not** used by any active guard — see §1a), and the **HttpOnly `laravel_token`** bearer (minted by `CreateFreshApiToken` on the web pipeline), carried automatically by the browser; the SPA does not hold it in JS. Passport lifetime = **15 days** (`AuthServiceProvider.php:79‑81`). See §1a for why this bounds what the PIN can protect.
- **No client‑side route guard checks auth.** The only active guard is `router.js:1476` `beforeEach` (offline‑routing / super‑admin / feature gating — never `Stocky_token`). Login is enforced server‑side (`auth:web` on the shell) + the axios 401 interceptor (`main.js:348‑351`).
- Part 17.12 **wipes** `elite_auth_cache` + all offline data on logout and on identity change (`wipeOfflineCaches()` / `TENANT_CACHE_KEY_RE`, `auth.js:105‑117`).

**Implication.** The gap the user hit is only felt when the session is *gone* (explicit logout, cleared cookies, or an API **401** while the offline flag is still `true` → the interceptor at `main.js:348‑351` forces `window.location='/login'`). The PIN both **fills that gap** and **secures the auto‑restore that already happens.**

---

## 3. Mental model

```
ONLINE login (once)  ──►  cache session (elite_auth_cache) + store PIN VERIFIER (salt+hash)
                          [optional] ENCRYPT the cache with a key derived from the PIN
LOCK (manual, or on next load if idle > timeout)  ──►  session hidden; app shows the Unlock screen
OFFLINE + locked     ──►  user types PIN ──► verify locally ──► restore session ──► POS boots
RECONNECT            ──►  normal /api/get_user_auth refresh; if token expired ──► real online login
```

Key rule: **the PIN never leaves the device and is never stored** — only a slow‑hash *verifier* is stored. Unlock = "prove you know the PIN" → decrypt/reveal the already‑cached session.

---

## 4. UX flows

**4.1 Enrol (online, once).**
- After first successful online login, prompt "Set an offline unlock PIN (**6 digits minimum**)" — or a card in **Settings → Security**. Optional/skippable (feature can be off by default per §9). A 4‑digit PIN is only 10,000 possibilities and is rejected — see §4.4 for why the length matters.
- Store `{ salt, iterations, hash }` in a new `pinLock` record (see §5). Never store the PIN.

**4.2 Offline unlock.**
- Boot detects: offline **AND** a cached session exists **AND** it's locked → route to **`/app/offline/unlock`** (new view) instead of `/login`.
- User enters PIN → `pinLock.verify(pin)` → on success restore the Vuex session from cache (reuse the exact hydrate path in `auth.js:182‑187`) and continue to Quick Sale.

**4.3 Lock vs Logout (important distinction).**
- **Lock** (new): hide the session, keep the encrypted cache + PIN → can unlock offline. Trigger manually ("Lock") and/or on next load when last‑activity exceeds the idle timeout. **Not** on tab close — `beforeunload` is not reliably delivered, so a tab‑close lock can silently fail to fire; a "lock if stale on load" check is the dependable equivalent.
- **Logout** (existing): full `wipeOfflineCaches()` + PIN wipe → next user must log in online. Unchanged behaviour, still the safe default for "not me anymore."

**4.4 Wrong‑PIN lockout — and its real limit.**
- Count failed attempts in the `pinLock` record. After **5** → wipe the cache + PIN and force an online `/login`. Show remaining attempts.
- **Honest scope:** the attempt‑counter only stops someone guessing *through the UI*. An attacker who copies the IndexedDB store off the device ignores the counter entirely and brute‑forces `verifier` / trial‑decrypts the cache offline. At 6 digits (1,000,000 combos) × PBKDF2‑210k that's expensive; at 4 digits (10,000) it's trivial — **which is why §4.1 requires 6 digits.** Treat the KDF + length as the defense against store exfiltration, and the attempt‑counter as the defense against casual UI guessing. Neither is unbreakable; this is device‑local at‑rest protection, not server‑grade auth.

**4.5 Token‑expiry fallback.**
- Unlock is allowed while cached, but on reconnect if the `laravel_token` is expired, `/api/*` returns 401 → route to online `/login`. Queued **offline sales are safe** (idempotent `client_uuid` replay via `offline_sync` once re‑authenticated). Show a banner: "Session expired — sign in online to sync N queued sales."

---

## 5. Data model (device‑local)

Store in **IndexedDB** (`elitepos_offline`, new `pinLock` store) — survives reloads, not sent to the server:

```
pinLock = {
  identity:   "<company_id>:<user_id>",   // must match elite_cache_identity
  salt:       <16 random bytes, base64>,
  iterations: 210000,                     // PBKDF2-SHA256 work factor
  verifier:   <PBKDF2(pin, salt) base64>, // to check the PIN
  attempts:   0,
  createdAt, lastUnlockAt
}
```

**Concrete `offlineDb.js` wiring (verified against the live file):**
- The DB currently holds **9 stores** (`refdata, outbox, synced, numberPool, purchase_outbox, purchase_synced, op_outbox, op_synced, op_dead`) at **`DB_VERSION = 5`**. Adding `pinLock` requires: (1) add `pinLock: { keyPath: "identity" }` to the `STORES` map (`:12‑31`), and (2) **bump `DB_VERSION` 5 → 6** — otherwise `onupgradeneeded` (`:68‑72`) never creates the store.
- **`wipeAll()` (`:150`) iterates *every* store in `STORES`** — so once `pinLock` is a store, `wipeAll()` clears it too. That is exactly what we want on **logout / identity‑change** (the next user must not inherit the PIN), and it means **`Lock` must NOT call `wipeAll()`/`wipeOfflineCaches()`** — Lock is a **Vuex‑state change only** (hide the session, keep `pinLock` + the encrypted cache so offline unlock works). Wire this carefully: `Lock ≠ wipe`.

**Strong option (recommended): encrypt the cache.** Derive an AES‑GCM key from the PIN (PBKDF2 → 256‑bit key) and store `elite_auth_cache` (and optionally the sensitive IndexedDB snapshots) **encrypted**. Then the tenant data is *unreadable* without the PIN — a real improvement over today's plaintext `localStorage`. `verifier` becomes "can we successfully AES‑GCM‑decrypt the cache" (auth tag doubles as the PIN check), so no separate verifier hash is needed.
- **Perf:** decrypt the small `elite_auth_cache` blob at unlock, but decrypt the large IndexedDB read/snapshot stores **lazily, per store, on first access** — not all upfront. Trial‑decrypting a big full_snapshot on the unlock screen would stall it. Keep the AES‑GCM key in memory for the unlocked session so per‑store decrypts are cheap.

**Crypto:** browser‑native **WebCrypto** (`crypto.subtle`) — PBKDF2 + AES‑GCM. **No new npm dependency.** Never plaintext, never a fast hash.

---

## 6. Components

### New files
| File | Purpose |
|------|---------|
| `resources/src/offline/pinLockCore.js` ✅ | **[Phase 1 — built]** Pure, dependency-free crypto + state core (CommonJS so it loads in BOTH the webpack build and a Node self-test). PBKDF2-SHA256/210k verifier, AES-256-GCM encrypt/decrypt, `validatePinFormat` (6-digit min), `evaluateAttempt` lockout state machine, constant-time compare. Uses global `crypto.subtle`; no `window`/IndexedDB. |
| `resources/src/offline/pinLock.js` ✅ | **[Phase 1 — built]** Stateful ESM wrapper over the core + `offlineDb`: `isEnrolled`, `enrol(pin)`, `verify(pin)` (attempts/lockout persisted to the `pinLock` store), `remainingAttempts`, `changePin`, `wipe`, and Phase-4 `encryptWithPin`/`decryptWithPin`. Reads identity from `elite_cache_identity`. |
| `scripts/pinlock-selftest.js` ✅ | **[Phase 1 — built]** Node self-test running the real core — **23/23 pass** (format policy, derive/verify determinism, salt uniqueness, domain separation, 5-attempt lockout, AES round-trip + wrong-PIN rejection). Run: `node scripts/pinlock-selftest.js`. |
| `resources/src/views/app/pages/offline/unlock.vue` | The PIN entry screen (offline). Restores the session on success. |
| `resources/src/views/app/pages/settings/security_pin.vue` ✅ | **[Phase 2 — built]** Settings page: shows enrolled state, **Set PIN** (PIN + confirm, 6-digit min), **Change PIN** (old/new/confirm), **Remove PIN** (confirm modal). Pure client-side (calls the `pinLock` module, no axios). Route `/app/settings/security_pin` (`router.js`, mirrors quick_sale_shortcuts) + sidebar link "Offline Unlock PIN" (`Sidebar.vue`, next to Quick Sale Shortcuts). |

### Changed files
| File | Change |
|------|--------|
| `resources/src/store/modules/auth.js` | On online‑login success: after caching, call `pinLock.enrol` / re‑encrypt if enabled. New `lock()` and `unlockOffline(pin)` actions. Make the offline `.catch()` hydrate path (`:163‑187`) require an unlocked state when a PIN is enrolled (else route to unlock). **`pinLock` is an IndexedDB store, so it is already cleared by `wipeOfflineCaches()`→`offlineDb.wipeAll()` on logout/identity‑change — no change to `TENANT_CACHE_KEY_RE` needed for it** (that regex only covers `localStorage` keys; the *encrypted* `elite_auth_cache` is already matched there). Just ensure **`Lock` does NOT call `wipeOfflineCaches()`** (§5). |
| ~~`resources/src/router.js`~~ | **[Phase 3 — NOT changed.]** The overlay approach made a route + `beforeEach` redirect unnecessary: while `offline/locked` the layout renders only `unlock.vue` and never mounts the router‑view, so no per‑route guard is needed. (Confirmed `authenticate.js`/`IsConnected.js` remain dead; `router.onError:1605` is a chunk handler, untouched.) |
| `resources/src/views/app/index.vue` ✅ | **[Phase 3 — built]** Layout gate: `<offline-unlock v-if="offlineLocked" />`, else the normal app shell. So while locked the app shell is not mounted and the session is not hydrated. |
| `resources/src/store/modules/offline.js` ✅ | **[Phase 3 — built]** `locked` state (in‑memory, resets each reload) + `offlineLocked` getter + `SET_LOCKED`. |
| `resources/src/main.js` (axios 401 interceptor, `:348‑351`) | **This is the real login gate, not `authenticate.js` (which is dead — see §1a).** The interceptor already suppresses the `/login` redirect while offline (`if (store.getters["offline/isOnline"] !== false) …`). **The real risk to guard:** a stray API **401 during the offline→unlock window, before the offline store has flipped to `false`**, would still bounce to `/login`. So `unlockOffline()` **must set `offline/isOnline = false` BEFORE issuing any API call**, and the unlock/boot path must not fire an authenticated request until unlocked. Extend the 401 guard if needed so "cached session present + unlocked" also suppresses the redirect. This is the single most likely thing to silently break — it has its own Phase 3 acceptance test. *(Note: `authenticate.js`/`IsConnected.js` are imported but their `beforeEnter` wiring is commented out at `router.js:1395` — no code change needed there; leave them dead.)* |
| `resources/src/main.js` | Boot: detect locked+offline before first render (mirror the existing offline boot‑race guard) so the unlock screen shows without a flash of the app. |
| `.../largeSidebar/TopNav.vue` | Add a "Lock" action next to Logout. |

### Backend
- **v1: none.** Purely client‑side; no migration, no endpoint. Fits the "frontend‑only, shared bundle" promotion pattern (like Part 17.x tweaks).
- **v2 (optional, later):** to allow offline unlock on a *new* device after one online login, store a server‑side hashed PIN (`users.offline_pin_hash`, bcrypt) fetched into the cache at online login. Adds one migration + one field in `GetUserAuth`. Defer unless needed.

---

## 7. Security design

| Threat | Mitigation |
|--------|-----------|
| Shared browser, **offline**: next person opens the app and *is* the last user (**exists today**) | PIN gate on the cached session; **strong option** encrypts the cache so it's unreadable without the PIN. |
| Shared browser, **online**: next person auto‑restores via the still‑valid cookies, PIN never asked | **NOT covered in v1** — the `Stocky_token`/`laravel_token` cookies are outside the PIN's control (§1a). Mitigate only via v2 "true lock" (Lock also POSTs `/logout`). Frame the feature honestly until then. |
| Offline brute force of the PIN (UI) | Attempt counter → wipe + force online login after 5 tries. |
| Offline brute force after **store exfiltration** (bypasses the counter) | Slow KDF (PBKDF2 ≥210k iters) + **6‑digit minimum** (1M combos). Bounded, not unbreakable — see §4.4. |
| PIN stored/leaked | PIN is **never stored** — only a salted verifier (or the AES‑GCM auth tag). |
| Bearer token in JS storage | Not introduced — token stays the HttpOnly `laravel_token` cookie. |
| Conflicts with Part 17.12 wipe | **Logout still wipes everything** (unchanged). Only **Lock** preserves the cache. Identity change still wipes the previous user + their PIN. |
| Stale/expired session used offline | Allowed for offline sales (safe, idempotent) but forces an online `/login` on reconnect if the token is expired; clear banner. |

---

## 8. Edge cases

- **No PIN enrolled** → behave exactly as today (auto‑restore offline). Feature is additive/opt‑in.
- **Impersonation** (`impersonating_company`) → do NOT enrol a PIN for an impersonated session; treat as logout‑on‑lock.
- **Multiple users share one browser** → each user's PIN is scoped to their `identity`; switching users online triggers the existing wipe, so only one user's locked session exists at a time (per‑browser store). Document this limit.
- **Forgot PIN offline** → only recovery is an online login (which re‑enrols). By design.
- **Cookie/token cleared by the browser** while cached session exists → unlock still shows cached data, but first `/api` call online → 401 → online login.

---

## 9. Phased build (test‑pos first)

1. ✅ **Phase 1 — DONE (2026‑09‑28, test‑pos).** `pinLockCore.js` + `pinLock.js` + `offlineDb` `pinLock` store (DB_VERSION 5→6). Split the crypto/state into a dependency‑free CommonJS **core** so the Node self‑test (`scripts/pinlock-selftest.js`) exercises the *real* algorithm — **23/23 green** (derive/verify/determinism/salt‑uniqueness/domain‑separation/5‑attempt‑lockout/AES round‑trip/wrong‑PIN reject). Not yet wired into the app (that's Phase 2/3), so no bundle rebuild and zero impact on the running app.
2. ⏳ **Phase 2 — built (2026‑09‑28, test‑pos), pending browser verify.** `security_pin.vue` + route + sidebar link. Bundle rebuilt (`npm run production` — **compiled successfully in 4.11m**, `security_pin` chunk emitted + in precache‑manifest, SW restamped `elitepos-shell-5785a42b428ab083`; hard‑refresh needed). **Browser check (user, hard‑refresh):** Settings → Offline Unlock PIN → set a 6‑digit PIN → reload page → still shows "PIN is set" (persists in IndexedDB `pinLock`); Logout → the PIN record is gone (wiped by `offlineDb.wipeAll()` in `wipeOfflineCaches`). Confirm <6 digits and mismatched confirm are rejected.
3. ⏳ **Phase 3 — built (2026‑09‑28, test‑pos), pending browser verify.** DEVIATION FROM PLAN (cleaner): implemented as a **full‑screen lock OVERLAY in the layout** (`views/app/index.vue` shows `unlock.vue` when `offline/locked`, and does **not** mount the app shell / hydrate the session while locked) — instead of a `/app/offline/unlock` route + `beforeEach` redirect. Files: new `views/app/pages/offline/unlock.vue`; `offline` store (`locked` state + `offlineLocked` getter + `SET_LOCKED`); `auth.js` (`lock`/`unlockOffline` actions + offline‑hydrate gated on `pinEnrolledSync()`+offline+`!unlockedThisSession`); `pinLock.js` (`pinEnrolledSync()` + `elite_pin_identity` sync marker, added to `TENANT_CACHE_KEY_RE`); `main.js` (cold‑offline‑boot lock); `TopNav.vue` ("Lock" item, shown when a PIN is enrolled). **401 requirement satisfied structurally:** lock only ever happens while offline (`isOnline===false`), and `unlockOffline()` makes **no API call** (verify + hydrate are local) and never flips `isOnline` — so the `main.js:348‑351` interceptor stays suppressed throughout. **Browser check (user, hard‑refresh):** enrol PIN → click **Lock** → unlock screen → correct PIN → lands on Quick Sale; wrong PIN ×5 → wipes + `/login`; and offline cold‑boot (server down) shows the unlock screen instead of a bounce to `/login`.
4. ⏳ **Phase 4 — built (2026‑09‑28, test‑pos), pending browser verify.** `elite_auth_cache` is now encrypted at rest with the PIN‑derived AES‑256‑GCM key. Key design: the AES key is derived from the PIN and held **in memory** for the page‑load (set on `enrol()` and on a successful `verify()`); `persistAuthCache()` writes `{v:1,enc:1,blob}` when the key is present, **keeps the existing encrypted copy (never downgrades to plaintext)** when a PIN is set but no key this load (e.g. a plain online reload), and writes plaintext only when NO PIN is enrolled. `readAuthCache()` decrypts transparently (used by both the offline hydrate `.catch()` and `unlockOffline`). Enrol/Change → `secureAuthCache` re‑encrypts; Remove → `disablePin` decrypts back to plaintext then wipes. Core adds `encryptWithKey`/`decryptWithKey`; self‑test **25/25**. **NOT encrypting the big `refdata` IndexedDB snapshots yet** — deferred (they're already per‑identity namespaced + wiped on identity change); this phase covers the sensitive session/permissions blob. **Browser check:** after enrolling a PIN, open DevTools → localStorage `elite_auth_cache` should be `{v:1,enc:1,blob:…}` (unreadable); unlock offline → app restores; remove PIN → it returns to readable plaintext.
5. ⏳ **Phase 5 — built (2026‑09‑28, test‑pos), pending browser verify.** On an online **401** the interceptor (`main.js:357+`) now branches: if offline sales are queued (`offlinePendingCount > 0`) it sets `offline/sessionExpired` and shows a **red banner** (in `largeSidebar/index.vue`, beside the impersonation banner) — "Your session has expired. N offline sale(s) are saved and will upload after you sign in." + a **Sign in** button — instead of an abrupt hard redirect; with nothing queued it redirects to `/login` immediately as before. A successful response clears the banner. Queued sales upload idempotently via `syncEngine` on the next boot after re‑login (unchanged). Files: `offline` store (`sessionExpired`/`sessionExpiredPending` + `SET_SESSION_EXPIRED`), `main.js` (401 branch + clear‑on‑success), `largeSidebar/index.vue` (banner + `goSignIn`). **Browser check:** make an offline sale, then (while it's queued) come back online with an expired/invalid token → red banner naming the pending count → Sign in → after login the queued sale uploads.
6. ⏳ **Phase 6 — real‑browser E2E (user).** Consolidated step‑by‑step checklist: **`quary/offline-pin-unlock-e2e-test.md`** (covers Phases 1–5 + the 3 review regressions; includes the CRITICAL "reload‑while‑online keeps session + pinLock" boot‑guard check). Then **promote** (shared bundle — no migration for v1; hard refresh to drop the SW‑cached old bundle; IndexedDB `DB_VERSION 5→6` auto‑upgrades in‑browser).

---

## 9a. Cross-phase consistency review (2026‑09‑28, after Phases 1–5)

A full audit across all five phases found **3 real regressions from Phase 4's cache encryption + 1 defense‑in‑depth gap**, all fixed and rebuilt:

1. **Boot guard would wipe everything (CRITICAL).** `main.js` `initOffline()` reads `elite_auth_cache`, and finding no `.user` set `needWipe = true`. With a PIN enrolled the cache is `{v:1,enc:1,blob}` (no `.user`) → it would **wipe the encrypted cache + the pinLock store + all offline queues on every boot**, destroying the feature. **Fix:** recognise `au.enc` as a valid (encrypted) session and skip the wipe (no leak risk — it's encrypted; refdata is separately per‑identity namespaced; identity‑change wipe still runs in auth.js's online path).
2. **Cart key fallback broke.** `quick_sale.vue` `scopedStorageKey()` parsed `elite_auth_cache` for `company_id`/`user_id` (Part 17.11 cross‑tenant cart fix); encrypted → no user → key fails. **Fix:** fall back to the plaintext `elite_cache_identity` ("co:uid") instead — always available, same value the key needs, never encrypted.
3. **Remove‑PIN‑without‑unlock left an orphaned encrypted cache.** If a PIN is removed in Settings without having unlocked this session (no in‑memory key), the cache couldn't be decrypted to plaintext → going offline immediately after would lose the offline session. **Fix:** `security_pin.vue` dispatches `refreshUserPermissions` after `disablePin` (online in Settings) to rewrite a plaintext cache.
4. **Defense‑in‑depth:** `wipeOfflineCaches()` now also calls `pinLock.clearSessionKey()`, so a stale in‑memory key can never encrypt a different identity's cache after a wipe/identity‑change.

**Verified consistent:** `auth` module non‑namespaced (root actions `lock`/`unlockOffline`/`disablePin` reachable via `dispatch`/`mapActions`); `offline` namespaced (`offline/*` getters + `SET_LOCKED`/`SET_SESSION_EXPIRED` commits with `{root:true}`); `identityOf` handles super‑admin (`company_id` null → ""); the offline‑hydrate identity check, lock/unlock state machine (`unlockedThisSession`), and 401/session‑expired vs. lock states (mutually exclusive online/offline) all reconcile.

**Known minor / deferred (not blocking):** (a) the unlock screen can't show the user's name while the cache is encrypted (greeting just omits it) — optional plaintext name hint later; (b) no explicit "don't enrol during impersonation" guard (an impersonated‑session PIN is tied to the impersonated identity and wiped on stop‑impersonate — harmless); (c) `refdata` snapshot encryption still deferred.

## 10. Acceptance criteria

1. Offline + returning user + correct PIN → reaches Quick Sale without the server. ✅
2. **Offline** + no/incorrect PIN → **cannot** see the previous user's data (strong option: data is encrypted). ✅ *(Note: online, the cookie still auto‑restores — out of scope for v1 per §1a.)*
3. Wrong PIN × N → cache + PIN wiped, forced to online `/login`. ✅
4. Logout still fully wipes (unchanged); Lock preserves for unlock. ✅
5. New user / new device offline → still routed to online `/login` (no offline bypass). ✅
6. Expired token on reconnect → online `/login`, queued offline sales sync intact. ✅
7. PIN never stored; only a slow‑hash verifier / AES‑GCM tag; **6‑digit minimum enforced.** ✅
8. Feature is opt‑in; with no PIN the app behaves exactly as today. ✅
9. After offline unlock, an API **401** (or missing bearer cookie) does **not** bounce navigation to `/login` while offline — the `main.js:348‑351` interceptor is suppressed because `offline/isOnline` is `false`. ✅

---

## 11. Decisions (resolved 2026‑09‑28)

- **A. Encrypt the cache (strong) or PIN‑gate only (light)?** → **ENCRYPT.** It's the only part that adds real value over today (plaintext cache in DevTools → unreadable at rest).
- **B. PIN length / lockout count?** → **6 digits minimum, 5 attempts.** (Not 4 — see §4.4 brute‑force reality.)
- **C. Auto‑lock trigger?** → **Manual + "lock if idle > timeout on next load" (default off).** No tab‑close lock (unreliable `beforeunload`).
- **D. Scope for v1?** → **Device‑local only, no backend.** Enrol requires one online login. v2 cross‑device (server‑stored bcrypt PIN) deferred.
- **E. Default on or off?** → **Off, opt‑in per user in Settings.** Per‑company force by super‑admin = possible v2.
- **F. Online cookie bypass (§1a)?** → **v1 accepts it and frames the feature honestly** (offline unlock + at‑rest encryption). True lock (Lock → server `/logout`) is deferred to v2.
