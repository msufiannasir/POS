# Elite POS — Multi-Tenancy Vue UI (wiring status)

Vue 2 + Vuex + vue-router + bootstrap-vue + vue-good-table. Axios base = `/api/`.

## ✅ Already wired (done in code)

| Item | Where |
|------|-------|
| **Backend routes moved to `routes/api.php`** (SPA calls them under `/api/`) | `super-admin/companies*`, `company-domains*`, `company/signup` |
| **Guards work under Passport** (`api` guard) | `EnsureSuperAdmin`, `EnsureCompanyActive` use `$request->user()`; `EnsureCompanyActive` added to the `api` middleware group |
| **`GetUserAuth` exposes `is_super_admin` + `company_id`** | `UserController@GetUserAuth` → `currentUser` in the store |
| **Router routes registered** | `router.js`: `/app/super-admin/companies` (meta.superAdmin) and `/app/settings/domains` |
| **Client-side super-admin guard** | `router.js` `beforeEach` redirects non-super-admins away from `meta.superAdmin` routes |
| **Sidebar link** (super-admin only) | `largeSidebar/Sidebar.vue` — "Companies" item, `v-show="currentUser && currentUser.is_super_admin"`; `currentUser` added to its `mapGetters` |
| **Components** | `superadmin/companies.vue` (list/create/suspend/activate/impersonate/delete), `domains/index.vue` (add/verify, calls `company-domains`) |

All backend endpoints are **tested** (`tests/Feature/SuperAdminApiTest.php` — 403 for staff, 200 for super-admin, domains list, user-auth context).

> ⚠️ Route naming gotcha (already handled): domain routes use **`company-domains`**,
> NOT `company/domains`, because the hrm `Route::resource('company', ...)` wildcard
> `company/{company}` would otherwise shadow it. Keep it hyphenated.

## 🔧 Remaining manual steps

1. **Sidebar link for Domains (optional).** The route `/app/settings/domains` exists;
   add a link inside the Settings submenu in `Sidebar.vue` if you want it in the menu
   (or navigate directly). Pattern: copy an existing settings sub-item `<router-link>`.

2. **Invoice-prefix field in Settings.** `settings.invoice_prefix` is in `Setting::$fillable`
   and the existing settings-update endpoint accepts it. Add one input bound to
   `settings.invoice_prefix` in `views/app/pages/settings/System_settings...` (System
   Settings form). Logo upload already works and is per-company.

3. **Public signup page (optional).** `POST /api/company/signup` (public) creates a
   company + owner. Build a page under `resources/src/auth/` mirroring the sign-in page
   posting `{ company_name, owner_email, owner_password, owner_firstname, owner_lastname }`.

4. **Build the assets:**
   ```
   npm install
   npm run dev          # or: npm run watch  /  npm run production
   ```

## Post-build test checklist
- [ ] Log in as super-admin (`is_super_admin=1`) → sidebar shows **Companies** → list loads with stats.
- [ ] Log in as a normal company user → **no** Companies link; visiting the URL redirects to dashboard; API returns 403.
- [ ] Create a company from the panel → log in as its owner → empty isolated POS.
- [ ] Suspend it → the owner is blocked (API returns 403) on next action.
- [ ] `/app/settings/domains` → add `abx.local`, `force-verify` (dev), map it in `company_domains`, hit `http://abx.local:8890`.
- [ ] Settings → set an invoice prefix → new sale Ref uses it.
