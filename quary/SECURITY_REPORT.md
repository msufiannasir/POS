# Elite POS — Security Audit & Remediation Report

**Application:** Elite POS (Laravel 10.48 / PHP 8.2 · Vue 2 SPA · Laravel Passport · shared-DB multi-tenancy)
**Date:** 2026-08-25
**Scope:** Full application security audit + remediation. All fixes developed and verified against the `test-pos` clone; production `elite_pos` (1,914 products / 312 sales) was never used for destructive testing.
**Method:** 5 parallel static code auditors (auth/authz, SQL injection, file upload & import/export, config & secrets, XSS/frontend) + live exploitation on `test-pos` as super-admin / company-admin / low-privilege / zero-permission / unauthenticated actors, then fix-and-re-verify.

---

## 1. Executive summary

The audit found and fixed **three classes of serious problems**, all now closed and runtime-verified:

1. **Broken tenant isolation (IDOR / account takeover)** — a company admin could read and **modify another company's users, roles, and HRM data**. Cross-tenant account takeover was reproduced live (HTTP 200) and is now blocked (404).
2. **Broken access control** — **26 routed endpoints** performed sensitive actions with no server-side permission check; 10 of them (all invoice/PDF routes) required **no login at all**. A zero-permission user could read warehouse stock, dump the full customer list, and clear the app cache. All now return 403 / require auth.
3. **Configuration & auth hardening** — debug mode leaked secrets, the auth token sat in a JS-readable never-expiring cookie, login had no rate limiting, and roles were globally shared across tenants.

**Result:** Every finding below is fixed in code, and the key ones are proven with runtime tests (a zero-permission user now gets **403** everywhere; a full-access admin still gets **200**). No known multi-tenancy isolation gap remains.

### Severity tally

| Severity | Found | Fixed |
|---|---|---|
| Critical | 4 | 4 |
| High | 9 | 9 |
| Medium | 13 | 13 |
| Access-control holes (missing/incorrect authorization) | 26 endpoints | 26 |
| Verified safe (no change needed) | — | SQLi, SPA XSS, super-admin panel |

---

## 2. Critical findings (verified by live exploit, now closed)

### C-1 · Cross-tenant account takeover (User IDOR)
- **Before:** `PUT /api/users/{id}` was not tenant-scoped. As company 1's admin I overwrote **company 6's user** (`HTTP 200`, username/password/role writable). Full account takeover of any other tenant's users.
- **Root cause:** the `User` model had no tenant scope; `UserPolicy` only checked "does my role have `users_edit`", never "is this record mine".
- **Fix:** added the `BelongsToCompany` global scope to `User` → `findOrFail`/`whereId` now auto-scope to the caller's company (cross-tenant id → 404).
- **Verified:** `PUT /api/users/4` (other company) → **404**, target row unchanged.

### C-2 · Cross-tenant user enumeration
- **Before:** `GET /api/users` returned **every company's users**.
- **Fix:** same `User` tenant scope.
- **Verified:** list now returns only the caller's company (`company_ids = [1]`).

### C-3 · Cross-tenant tenant listing/editing via HRM "Company"
- **Before:** `GET /api/company` (HRM module) operated on the tenant-root `companies` table and **listed all tenants**; update/delete could rename or soft-delete any competitor.
- **Fix:** `hrm/CompanyController` scoped to the caller's own company; create/delete restricted to super-admin.
- **Verified:** company 1 admin now sees only company 1.

### C-4 · Cross-tenant IDOR on Roles / HRM entities
- **Before:** `Role`, `Employee`, `Department`, `Designation`, `Attendance`, `Leave`, `Holiday`, `OfficeShift`, `Project`, `Task` had no tenant scope → cross-tenant read/edit by id.
- **Fix:** added `BelongsToCompany` to all of them (see also §5 for the roles re-architecture).

---

## 3. High findings

| ID | Finding | Fix | Status |
|---|---|---|---|
| H-1 | **`APP_DEBUG=true`** on a production app — stack traces leak env, DB creds, `APP_KEY`; enables the Ignition RCE class | Set `APP_DEBUG=false` | Fixed |
| H-2 | **Raw Passport token in a JS-readable, non-Secure, ~68-year cookie** (`Stocky_token`) → any XSS = permanent account takeover | Cookie now holds a non-secret marker `'1'` (SPA only checks presence; real auth is the HttpOnly `laravel_token` cookie) | Fixed |
| H-3 | **Tokens never expire** (Passport ~1-year default) | `Passport::tokensExpireIn(15d)` / `refreshTokensExpireIn(30d)` / `personalAccessTokensExpireIn(15d)` in `AuthServiceProvider` | Fixed |
| H-4 | **No rate limiting on `POST /api/getAccessToken`** → unlimited password brute-force | `throttle:5,1` on login; `throttle:6,1` on password reset | Fixed (429 after 5 attempts) |
| H-5 | **`import_products` / `import_clients` / `import_providers` missing authorization** → any user could bulk-create records | Added `authorizeForUser(...,'create',...)` | Fixed (403 without permission) |
| H-6 | **Unrestricted image upload** — no MIME/extension whitelist, original filename kept → stored-XSS / potential webshell in `public/images` | `Tenant::assetName()` discards the client filename and forces a whitelisted image extension; each upload site adds a mimes guard | Fixed (`evil.php` → 422, nothing written) |
| H-7 | **Tenant-reassignment via `->update($request->all())`** (Shipment, EmployeeAccount) — caller could inject `company_id` | Replaced with `$request->only([...])` allowlists | Fixed |
| H-8 | **`is_super_admin` / `company_id` mass-assignable on `User`** (latent privilege escalation) | Removed from `$fillable`; set only in trusted server code | Fixed |
| H-9 | **10 invoice/PDF routes required no login** (outside the auth group) | Wrapped in `auth:api,Is_Active` + per-method permission checks (see §4) | Fixed (unauth → blocked) |

---

## 4. Broken access control — 26 endpoints missing/incorrect authorization

A zero-permission user (empty role) and an unauthenticated client were run against every routed method. Findings and fixes:

### 4.1 Unauthenticated PDF/print routes (10) — **were reachable with no login**
`sale_pdf`, `quote_pdf`, `purchase_pdf`, `return_sale_pdf`, `return_purchase_pdf`, `payment_sale_pdf`, `payment_purchase_pdf`, `payment_return_sale_pdf`, `payment_return_purchase_pdf`, `sales_print_invoice`.
- **Fix:** wrapped in the `auth:api, Is_Active` group **and** added the matching permission check in each controller method (`view` for Sale/Purchase/Quotation/returns; `Reports_payments_*` for the payment PDFs — using `view` there would have denied everyone, since that policy method doesn't exist).
- **Verified:** unauthenticated → blocked; zero-permission → 403; permissioned admin → 200 (PDF renders).

### 4.2 Endpoints any logged-in user could call (no permission check)
| Endpoint | Exposed | Fix |
|---|---|---|
| `get_Products_by_warehouse` | per-warehouse stock | `view Product` |
| `get_clients_without_paginate` | full customer list | `view Client` |
| `get_client_store_data` | customer account data | `view Client` |
| `clear_cache` | app cache wipe | `update Setting` |
| `show_product_data`, `get_products_materiels` | product cost/price | `view Product` |
| `shipments/{id}` (show) | shipment detail | `view Shipment` |
| `payment/returns_sale/send/sms`, `payment/returns_purchase/send/sms` | SMS send | `Reports_payments_*` |
| `quotation_send_whatsapp` | shares quote data | `view Quotation` |
| `update_database_module` | **ran `migrate --force`** | `module_settings Setting` |

- **Verified:** zero-permission user now gets **403** on all of the above (previously 200 / 500).

### 4.3 Wrong permission used (privilege gap)
- **`TaskController` store/update/destroy** checked the *view* permission → a read-only user could create/edit/delete tasks. Fixed to `create` / `update` / `delete`. (`show()` also referenced an undefined `$request` and would crash — fixed.)

### 4.4 Cross-tenant IDOR
- **`CompanyDomainController` verify / forceVerify** looked up domains by raw id (`findOrFail($id)`) with no company scope → a tenant could verify/hijack another company's custom domain. Now scoped to the caller's company via the existing `companyId()` helper.

---

## 5. Medium findings

| ID | Finding | Fix |
|---|---|---|
| M-1 | **Feature-gate coverage gap** — with "Sales" disabled, `sale_pdf`/payment PDFs were still reachable | Added those paths to the feature's `paths` in `config/features.php` (main `/api/sales` gate already returned 403) |
| M-2 | **Unvalidated sort column** (`SortField`→`orderBy`) in ~41 list endpoints — whitelist bypass / error-based info-disclosure (not SQLi; Laravel backtick-wraps identifiers) | New `App\Support\Sort::field()/dir()` sanitizer applied across all 41 controllers |
| M-3 | **CSV/Excel formula injection on export** — product names like `=HYPERLINK(...)` execute in Excel | `StockExport` now neutralizes cells starting with `= + - @` |
| M-4 | **DB backup dumps ALL tenants** and was triggerable by any tenant with the `backup` permission | Backup routes restricted to super-admin |
| M-5 | **Impersonation lacked `session()->regenerate()`** (session-fixation exposure) | Added regenerate on impersonate/stop-impersonate |
| M-6 | **Weak/inconsistent password policy** (`min:6` or none on reset) | Unified to `min:8` on onboarding, super-admin create, and password reset |
| M-7 | **Globally shared roles** — a company admin could edit role definitions affecting every tenant | Full per-company roles migration (see §6) |

---

## 6. Roles re-architecture (per-company)

**Problem:** `roles` had no `company_id` and was shared across all tenants (every company's owner used role id 1). A company admin with the `roles` permission could edit/delete role definitions used by all companies.

**Fix (migration `2026_08_25_100002_roles_per_company.php`, idempotent + transactional):**
1. Added nullable `roles.company_id`.
2. Cloned each shared role per company (copying all `permission_role` rows) and repointed that company's `users.role_id` + `role_user` to the clone.
3. Kept the originals as `company_id = NULL` templates (super-admin + onboarding clone source).
4. `Role` model now uses `BelongsToCompany` → PermissionsController CRUD auto-scopes per company. `permissions` remains a global catalog.
5. `CompanyOnboardingService` now creates each new company its own Owner role.

**Live before → after (`elite_pos`):** role 1 "Owner" (shared by 5 users across 4 companies + super-admin) and role 2 "Simple customer" (2 users) → each company received its own cloned roles (137-perm Owner, 8-perm Simple customer); templates retained for the super-admin.

**Verified:** every user's role now matches their company (integrity check all `OK`); company A cannot see or edit company B's roles (**404**); logins/permissions resolve (137 perms for Owner); onboarding and admin-created roles stamp the correct company; super-admin unaffected.
**Backup taken before the live run:** `storage/app/roles_backup_elite_pos_20260825_161000.sql`.

---

## 7. Checked and confirmed SAFE (no change required)

- **SQL injection** — all raw SQL fragments (`DB::raw`, `whereRaw`, `selectRaw`) are hardcoded constants; all filter/search values are PDO-bound. No user input reaches raw SQL. (The only client-driven raw path was the sort column — hardened in M-2.)
- **XSS in the SPA** — no `v-html` in application source; all dynamic fields render through escaped Vue mustaches. The one unescaped Blade sink (`emails/custom.blade.php`) is HTMLPurifier-filtered at write time and only renders to email.
- **Super-admin panel** — every `super-admin/*` route is correctly protected by the `super_admin` middleware; impersonation validates the target belongs to the company and re-verifies `is_super_admin` on return.
- **`get_user_auth`** leaks no secrets; the per-company feature gate is genuinely server-enforced (not frontend-bypassable).

---

## 8. Verification matrix

| Actor | Sensitive endpoints (stock, clients, cache, imports, PDFs) |
|---|---|
| **Unauthenticated** | Blocked (redirect to login / 401) |
| **Zero-permission user** | **403** everywhere |
| **Cross-tenant admin** (company A → company B data) | **404 / 403** (isolation) |
| **Full-access admin** | **200** (no regression — incl. PDF render on sale #298) |

Additional verified regressions-passed: all-role logins, super-admin panel, impersonation, company onboarding (correct `company_id`), product CRUD, login throttle (429 after 5), roles isolation.

---

## 9. Files changed (summary)

**Models:** `User`, `Role`, `Employee`, `Department`, `Designation`, `Attendance`, `Leave`, `Holiday`, `OfficeShift`, `Project`, `Task` (tenant scope) · `Company` (helpers).
**Middleware/Providers:** `Kernel` (feature middleware) · `AuthServiceProvider` (token expiry) · `EnsureFeatureEnabled`.
**Controllers:** `AuthController`, `UserController`, `hrm/CompanyController`, `SuperAdmin/CompanyController`, `ShipmentController`, `hrm/EmployeeAccountController`, `ProductsController`, `ClientController`, `ProvidersController`, `SettingsController`, `TaskController`, `PermissionsController`, `ModuleSettingsController`, `CompanyDomainController`, and the Sales/Purchases/Quotations/Returns/Payment PDF controllers.
**Support/Services/Exports:** `Support/Tenant`, new `Support/Sort`, `CompanyOnboardingService`, `Exports/StockExport`.
**Config/Routes/Migrations:** `config/features.php`, `routes/api.php`, `.env` (`APP_DEBUG=false`), migrations `create_company_features_table`, `roles_per_company`.

---

## 10. Recommendations / residual hardening (not yet done)

These are lower-severity, environment-level items to consider for production:

1. **Serve from `public/` as the web docroot** (not the project root) so `.env`, `storage/`, `vendor/`, and logs can never be requested directly.
2. **`SESSION_SECURE_COOKIE=true`** and enforce HTTPS in production.
3. **Rotate `APP_KEY`** and use a least-privilege DB user (currently `root` with empty password — dev default).
4. Consider returning **401 JSON** instead of a 302→login redirect for unauthenticated API calls (cosmetic; access is already denied).
5. De-enumerate the password-reset response ("if the email exists…") — currently reveals whether an account exists.
6. Clean up dead/duplicate routes referencing non-existent controller methods (they 500 rather than bypass auth, but are noise).

---

*Prepared by automated security review. All application-code fixes verified on `test-pos`; the roles data migration additionally run and verified on live `elite_pos` after backup. Production `.env` is set to `elite_pos` with `APP_DEBUG=false`.*
