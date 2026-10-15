# Plan — Make Impersonation Seamless (no re-login)

**Problem:** When the super-admin clicks **Impersonate**, the app shows the **login page** and forces a manual login. Clicking **Return to Super Admin** shows the login page **again**. Impersonation should switch instantly with **no login page and no password** — the way "Select Site" already does.

**Constraint:** Build & verify on **test-pos** first. No production changes until approved. Keep the audit log and the server-side `impersonator_id` exactly as they are.

---

## 1. Why it happens (root cause — confirmed by diagnostics)

The app has **two identities** and impersonation only switches one of them:

| Mechanism | Who sets it | Used for |
|---|---|---|
| **`laravel_token` cookie** (Passport JWT) | `CreateFreshApiToken` middleware — runs **only in the web group / on login** | The *real* credential every `/api/*` call uses |
| **Web session** (`auth('web')->login`) | The impersonate endpoint | Only the session identity |
| **`Stocky_token` cookie** (presence flag) | Login only | The SPA router guard ("am I logged in?") |
| **401 handler** | `main.js` → `window.location.href = '/login'` | Bounces to login on any 401 |

**The bug:** `impersonate()` switches the **web session** to the target user, but it **never issues that user a fresh `laravel_token`**. So when the dashboard reloads and calls `get_user_auth`, the API guard sees no valid token for the target → **401 / 302** → the 401 handler redirects to **/login**. Same on **stop** (the admin's token isn't re-issued). Diagnostic proof: `get_user_auth` right after impersonate returns **HTTP 302** (redirect to login).

**Why "Select Site" is seamless (and impersonation isn't):** Select Site never changes *who you are* — you stay the super-admin, it only sets a cookie + reloads, so the existing token stays valid. Impersonation changes *identity*, so it must **re-mint the credential** — which it currently doesn't.

---

## 2. The fix (surgical, code-only)

Re-mint the credential during impersonate/stop — the exact same cookie `CreateFreshApiToken` makes on login:

```php
// Passport already exposes this factory:
$cookie = app(\Laravel\Passport\ApiTokenCookieFactory::class)
            ->make($user->getAuthIdentifier(), $request->session()->token());
return response()->json([...])->withCookie($cookie);
```

### 2.1 `impersonate()`
- After `auth('web')->login($target)` + `session()->regenerate()`, mint a fresh `laravel_token` for **`$target`** and attach it to the JSON response.
- Refresh the `Stocky_token` presence cookie (so the router guard is satisfied).
- Then the SPA's redirect to `/app/dashboard` loads **as the target — no login page.**

### 2.2 `stopImpersonate()`
- After `auth('web')->login($superAdmin)`, mint a fresh `laravel_token` for the **super-admin** and attach it.
- Then the redirect to the panel loads **as the admin — no login page.**

### 2.3 Cookie pipeline
- Ensure both routes run through `EncryptCookies` + `AddQueuedCookiesToResponse` + `StartSession` so the minted cookies actually attach to the response. (They already have EncryptCookies + StartSession; add `AddQueuedCookiesToResponse` if the cookie doesn't land in testing.)

### 2.4 Unchanged (already correct)
- `impersonator_id` stays in the **server session** (never from the browser).
- The **audit log** (Start/Stop with impersonator, user, company, IP, UA, timestamp) keeps working.
- The `Role` template fix and per-company scoping stay as-is.

**Alternative (fallback if 2.1–2.3 misbehave):** move the two impersonate routes into the **web middleware group** so `CreateFreshApiToken` runs for them automatically. More moving parts (CSRF), so we try the surgical mint first.

---

## 3. Verification (test-pos, in a real browser)

1. Super-admin → Impersonate a user → **dashboard loads as that user, NO login page**, correct menus/permissions.
2. Click **Return to Super Admin** → **panel loads as the admin, NO login page.**
3. **Impersonation Log** still shows the Start and Stop rows.
4. Regression: a normal login still works; the super-admin panel + "Select Site" still work; a normal company user is unaffected.

Also re-run the command-line check: `get_user_auth` immediately after impersonate must return **200 as the target** (not 302).

---

## 4. Rollout & safety

- **Code-only — no migration, no DB change.** Nothing to back up schema-wise.
- Build and fully verify on **test-pos**.
- Apply to live only after approval (it's the same shared code; a frontend rebuild + the controller change).
- **Rollback:** revert the two controller methods (and route middleware) — instantly restores current behavior. The audit table and everything else are untouched.

---

## 5. Effort
- ~15 lines across `SuperAdmin/CompanyController@impersonate` and `@stopImpersonate`, plus possibly one middleware entry on 2 routes.
- One frontend rebuild (no Vue logic change needed — the existing redirect/banner already work once the credential is valid).

---

*Summary: impersonation fails because it changes identity without re-issuing the Passport `laravel_token` the SPA relies on, so the app 401s and bounces to /login. The fix mints that token for the target on start and for the admin on stop — making both switches instant and password-free, exactly like "Select Site". Verified on test-pos before any production change.*
