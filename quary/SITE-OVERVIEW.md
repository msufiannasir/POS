# Elite POS — System Overview

## Executive Summary

Elite POS is a **Laravel 8 + Vue 2 multi-tenant Point-of-Sale and ERP application** delivered as a shared-instance SaaS platform. A single codebase and single MySQL database serve many isolated companies (tenants), each seeing only its own data thanks to row-level multi-tenancy keyed on a `company_id` column. The product covers the full commercial lifecycle: point-of-sale (online and offline-first), inventory and stock management (products, variants, combos, units, warehouses, adjustments, transfers), procurement (purchases, returns, supplier payments), customer and e-commerce account management, financial accounting (accounts, deposits, expenses, inter-account transfers, currencies), human resources (employees, attendance, leave, payroll, departments), project/task tracking, comprehensive reporting and dashboards, and a platform super-admin layer for company provisioning, custom-domain routing, feature gating, and support impersonation. The Vue 2 SPA is offline-capable — cashiers can keep selling and receiving stock when the network or database is down, with idempotent device-side queueing that syncs automatically on reconnect.

---

## Architecture at a Glance

### Stack

- **Backend:** Laravel 8 (PHP), Laravel Passport (OAuth2 tokens), MySQL (InnoDB, `utf8mb4`, `strict = false` for legacy data), Nwidart Modules for addons.
- **Frontend:** Vue 2 SPA (webpack code-splitting / lazy-loaded chunks), Vuex store, Vue Router, Vue-i18n (18 languages), VeeValidate, Vue Good Table, ECharts, Stripe.js.
- **Offline layer:** Service Worker (`public/sw.js`), IndexedDB (`elitepos_offline`), custom sync engine, connectivity heartbeat.
- **Auth:** Dual-guard — `web` (session-based, for login/setup/impersonation and the SPA shell) and `api` (Passport tokens, for all business endpoints). A third `store` guard serves e-commerce clients.

### Request Lifecycle

Two routing pipelines with distinct middleware stacks:

**Web pipeline** (`routes/web.php`) — login, password reset, setup/update wizards, impersonation, catch-all SPA route `/{vue?}`:
```
web group
  ├─ ResolveTenantFromDomain   (Phase 5: Host header → company, runs EARLY)
  ├─ EncryptCookies
  ├─ AddQueuedCookiesToResponse
  ├─ StartSession
  ├─ ShareErrorsFromSession
  ├─ VerifyCsrfToken
  ├─ SubstituteBindings
  ├─ CreateFreshApiToken        (Passport: mints HttpOnly laravel_token)
  ├─ ResolveTenant              (user-based tenant resolution)
  └─ EnsureCompanyActive        (suspend check)
```

**API pipeline** (`routes/api.php`) — all business endpoints under `/api/*`:
```
api group
  ├─ SubstituteBindings
  ├─ ResolveTenant              (user.company_id → currentCompany)
  ├─ EnsureCompanyActive        (companies.is_active check)
  ├─ EnforceDomainCompany       (Phase 5: verified-domain authority)
  └─ EnsureFeatureEnabled       (per-company feature gating)
```

Per-route middleware layers on top: `auth:api` / `auth:web`, `Is_Active` (user status), `super_admin`, `company_active`, `feature`. Rate limiting: login (5/min/IP), password reset (6/min/IP).

### Multi-Tenancy Model

Row-level isolation via the `BelongsToCompany` trait (`app/Traits/BelongsToCompany.php`) applied to every tenant-owned model:

- **Global scope:** Adds `WHERE company_id = <current>` to every query when a `currentCompany` is bound in the service container.
- **Auto-stamp:** On create, fills `company_id` from the current company automatically.
- **Safe-by-default:** If no `currentCompany` is bound (super-admin, CLI, queued jobs, unmigrated DB), nothing is scoped and nothing is auto-filled — the app keeps working during phased rollout.
- **Escape hatch:** `Model::allCompanies()` removes the scope for cross-tenant super-admin reports.
- **Raw queries:** `DB::table('sales')->tenant()` macro (registered in `AppServiceProvider`) opts raw builder queries into company scoping.

The tenant is resolved by `ResolveTenant` (from the logged-in user's `company_id`, or a super-admin's optional `elite_view_company` view-filter cookie) and, before login, by `ResolveTenantFromDomain` (from a verified custom domain / subdomain in `company_domains`). A platform **super-admin** has `company_id = NULL` and `is_super_admin = 1`, sees all companies, and never gets scoped unless it opts into a view filter.

### High-Level Component Diagram

```
                         Browser (Vue 2 SPA)
     ┌───────────────────────────────────────────────────────────┐
     │  Router (lazy chunks) · Vuex (auth/config/offline/i18n)    │
     │  Offline layer: SW + IndexedDB + syncEngine + heartbeat    │
     └───────────────┬───────────────────────────┬───────────────┘
             axios /api/* (Passport)      fetch /api/ping (heartbeat)
                     │                            │
     ┌───────────────▼────────────────────────────▼───────────────┐
     │                     Laravel 8 Backend                       │
     │  Middleware: ResolveTenant(FromDomain) → EnsureCompany      │
     │              Active → EnforceDomainCompany → Feature gate    │
     │                                                             │
     │  Controllers: Pos · Sales · Purchases · Products · Report   │
     │               Dashboard · HRM · Accounting · SuperAdmin …   │
     │                                                             │
     │  Models (BelongsToCompany global scope) + Policies (44)     │
     │  Services: CompanyOnboarding · Shortcut                     │
     │  Jobs: VerifyCompanyDomain · IssueSslCertificate            │
     └───────────────┬───────────────────────────┬───────────────┘
                     │                            │
        ┌────────────▼─────────┐      ┌───────────▼──────────────┐
        │  MySQL (single DB,   │      │  Filesystem / .env /      │
        │  row-level tenancy,  │      │  Stripe · Twilio/Infobip  │
        │  company_id column)  │      │  Passport keys · backups  │
        └──────────────────────┘      └───────────────────────────┘
```

---

## How It Fits Together — A Sale, End to End

1. **Frontend (Quick Sale).** A cashier opens `quick_sale.vue`. Products load from `/api/pos/get_products_pos` (online) or from an IndexedDB snapshot cached via `/api/pos/offline_bootstrap` (offline). The cart supports multi-bill/hold (persisted to `localStorage`), per-line discounts (% or fixed), unit conversion, "sell by amount," a "don't reduce stock" (`keep_stock`) toggle, and offline-aware stock badges that reflect queued deltas.

2. **Payment.** The cashier opens the payment modal (Ctrl+P). Online payments allow cash, transfer, check, other, and Stripe credit card; offline is cash-only, paid in full.

3. **API — online path.** `POST /api/pos/create_pos` (permission `Sales_pos`) validates `client_id`, `warehouse_id`, `payment.amount`, then runs `check_stock()` **before** any writes (blocks the sale on shortage). Inside a DB transaction it calls `create_pos_sale()` (header + `Ref` via `getNumberOrder()`, stamps `company_id`), `store_sale_details()` (bulk-inserts line items — **explicitly stamping `company_id`** because `insert()` bypasses the trait — and decrements `product_warehouse.qte` with unit-aware conversion unless `keep_stock=1`), and `record_sale_payment()` (creates `PaymentSale`, credits the account, optionally charges Stripe). A Stripe failure rolls the whole transaction back.

4. **API — offline path.** When offline, the device pops a pre-reserved real invoice number from its `numberPool` (reserved earlier via `/api/pos/reserve_invoice_numbers`), mints a `client_uuid`, and writes the sale to the IndexedDB `outbox`. On reconnect, `syncEngine.drainOutbox()` batches (25/req) to `POST /api/pos/offline_sync`, which replays each sale through the **same** `create_pos_sale → store_sale_details → record_sale_payment` code path. Idempotency is guaranteed by a `UNIQUE(company_id, client_uuid)` index — retries return `duplicate`, never double-charge. Overselling is **flagged (`stock_conflict`), not blocked**, since offline devices can't see live stock.

5. **Stock, payment, ledger.** Warehouse stock decrements atomically within the transaction; the payment updates `sale.paid_amount` and `payment_statut` (unpaid/partial/paid) and credits the account balance. After a successful offline drain, the SPA does a full-page reload so dashboards, stock reports, and the Pending Sync page reflect authoritative server state.

Every step is server-authoritative: `company_id`, `user_id`, and the final `Ref` always come from the server/token, never from the device.

---

## Table of Contents

1. [Multi-Tenancy, Auth & Authorization Core](#1-multi-tenancy-auth--authorization-core)
2. [POS Sales, Returns, Quotations & Payments](#2-pos-sales-returns-quotations--payments)
3. [Products, Warehouses & Stock Management](#3-products-warehouses--stock-management)
4. [Purchase Management](#4-purchase-management)
5. [HRM Module](#5-hrm-module)
6. [Financial Management (Accounts, Deposits, Expenses, Transfers, Currencies)](#6-financial-management)
7. [Customers, E-commerce & Project/Task Tracking](#7-customers-e-commerce--projecttask-tracking)
8. [Reports, Dashboard, Backups & Setup](#8-reports-dashboard-backups--setup)
9. [Settings, Company Management & Integrations](#9-settings-company-management--integrations)
10. [Backend Wiring (Routes, Middleware, Console, Mail, Config)](#10-backend-wiring)
11. [Database & Migration Architecture](#11-database--migration-architecture)
12. [Frontend SPA Architecture](#12-frontend-spa-architecture)
13. [Offline-First Architecture](#13-offline-first-architecture)
14. [Cross-Cutting Concerns](#cross-cutting-concerns)
15. [Where to Look](#where-to-look)

---

## 1. Multi-Tenancy, Auth & Authorization Core

The system evolved through phases (2–5) toward full row-level multi-tenancy. Each record carries `company_id`; a platform super-admin (`company_id = NULL`) manages tenants; normal users belong to exactly one company.

### Core Tenancy Files

- **`app/Traits/BelongsToCompany.php`** — `bootBelongsToCompany()` registers the global company scope and auto-stamps new rows; `scopeAllCompanies()` is the super-admin escape hatch; `company()` is the belongs-to relation. If no `currentCompany` is bound, nothing is scoped or filled.
- **`app/Support/Tenant.php`** — per-company helpers: `id()`, `settings()`, `invoicePrefix()`/`refPrefix()` (document numbering, e.g. `ZT-`, `BRI-PR_`), `logo()`, `assetName()` (secure per-tenant upload names `c{companyId}_{random}.{ext}` with an image-extension whitelist — blocks `.php/.svg/.html`), and `storagePath()` (`companies/{id}/{sub}` or `shared`).
- **`app/Support/Sort.php`** — sanitizes client sort params (`field()` regex `^[A-Za-z_][A-Za-z0-9_.]*$`, `dir()` normalizes to asc/desc) to prevent column-sort injection / info disclosure.

### Company, Domain & User Models

- **`Company`** (`companies`, soft deletes): `name`, `email`, `phone`, `country`, `slug`, `is_active`, `trial_ends_at`, `plan_id`, `owner_user_id`, `offline_enabled`. Methods: `users()`, `owner()`, `disabledFeatures()`, `featureEnabled()`, `enabledFeatures()`. Company is the tenant root — it does **not** use `BelongsToCompany`.
- **`CompanyDomain`** (`company_domains`, NOT tenant-scoped — looked up pre-auth): `company_id`, `domain`, `type` (`subdomain`|`custom`), `is_primary`, `verification_token`, `verified_at`, `ssl_status`. `isVerified()` checks `verified_at`.
- **`User`** (`users`, soft deletes): core fields plus `role_id`, `company_id` (nullable; NULL = super-admin), `is_super_admin`, `is_all_warehouses`, `statut`. Uses `BelongsToCompany`. Relations: `company()`, `roles()` (many-to-many via `role_user`), `oauthAccessToken()`, `assignedWarehouses()`. Methods `assignRole()`, `hasRole()`.
- **`Role`** (`roles`): `name`, `status`, `label`, `description`, `company_id` (nullable). **Scope logic:** when a company is bound, roles filter to `company_id = current OR company_id IS NULL` — so tenant admins see their own roles plus the global templates (needed for role resolution and super-admin viewing), while other companies' roles stay hidden.
- **`Permission`** (`permissions`, GLOBAL, not tenant-scoped): global catalog linked to roles via `permission_role`.
- **`role_user`** — user↔role pivot (not tenant-scoped; user scope filters).

### Authentication

- **`AuthController`** — `POST /api/getAccessToken` (5/min/IP): validates credentials + `statut == 1`, sets non-secret `Stocky_token` cookie (presence-only) plus the real HttpOnly `laravel_token` Passport cookie, issues a 15-day personal access token. `logout()` revokes the token and clears the cookie.
- **`Auth/LoginController`** — web login; `credentials()` adds `statut: 1`.
- **`Auth/RegisterController`** — standard Laravel registration.

### Tenant Resolution & Authorization Middleware

- **`ResolveTenant`** (web + api) — binds `currentCompany`: normal user → their company; super-admin → `elite_view_company` cookie if set (view filter, not a boundary); guests/CLI → nothing.
- **`ResolveTenantFromDomain`** (Phase 5, early) — maps Host to a VERIFIED `company_domains` row before login; safe no-op if table missing.
- **`Authenticate`** — redirects to `/setup` when uninstalled, `/store/*` to store login, JSON 401 for API, else `/login`.
- **`EnsureSuperAdmin`** — `is_super_admin = 1` or 403.
- **`EnsureCompanyActive`** (Phase 2) — suspended company → 403 (API) or logout+redirect (web); super-admin exempt.
- **`EnforceDomainCompany`** — on a verified custom domain, the user's `company_id` must equal the domain's owner or 403 (fail-open when not a verified domain / not authenticated / super-admin).
- **`EnsureFeatureEnabled`** — maps `/api` path → feature (`config/features.php`); 403 if disabled for the company; super-admin always allowed.
- **`Is_Active`** / **`IsActiveToken`** — user status / token expiry checks.
- **`SetSessionConfig`** — separate session config for `/store/*` (cookie `store_session`, path `/store`) vs. main (`web_session`, `/`).

### Impersonation & "View As" (SuperAdmin/CompanyController)

- **Tenant management:** `index`, `store` (via `CompanyOnboardingService`), `show`, `update`, `suspend`/`activate`, `destroy` (soft delete).
- **Custom domains:** `addDomain` (returns DNS TXT token), `verifyDomain` (real DNS TXT lookup for `eliteposapp-verify={token}`), `forceVerifyDomain` (dev only, aborts in production), `deleteDomain`, `domains`.
- **Feature access:** `features`/`saveFeatures` (transactional upsert to `company_features`).
- **Impersonation:** `users` (picker, uses `allCompanies()`), `impersonate` (validates target is not super-admin/self, stores `impersonator_id` in **server session**, logs target into web guard, mints fresh Passport cookie, logs START to `impersonation_logs` with IP/UA), `stopImpersonate` (reads `impersonator_id` from server session, logs STOP, restores super-admin). Session ID is **intentionally not regenerated** (to preserve the SPA's CSRF/`laravel_token` pairing). Super-admins cannot be impersonated.
- **`selectCompany`** — sets/clears the `elite_view_company` cookie (30-day); a pure data-view filter, not a login.

### Policy Pattern

All 44 policies follow a permission-based pattern: look up the `Permission` by name, then `return $user->hasRole($permission->roles)`. Registered in `AuthServiceProvider`, which also sets Passport token lifetimes (access 15 days, refresh 30 days, personal 15 days). Policies are **not** tenant-scoped at the policy level — tenancy is enforced by the model trait. The super-admin has no roles by default, so must set `elite_view_company` to pass policy checks when "viewing as" a company.

### Login Flow (simplified)

```
POST /api/getAccessToken → Auth::attempt + statut=1 → createToken (15d)
  → Set-Cookie laravel_token (HttpOnly) + Stocky_token=1
  → subsequent /api/* runs ResolveTenant → EnsureCompanyActive
    → EnforceDomainCompany → EnsureFeatureEnabled → scoped Eloquent
```

---

## 2. POS Sales, Returns, Quotations & Payments

Handles complete sales workflows: online/offline POS, invoice (non-POS) sales, returns, quotations, shipments, payments (cash + Stripe), and offline sync.

### Key Controllers & Models

- **Controllers:** `PosController` (POS create, offline sync, invoice reservation), `SalesController` (invoice sales CRUD), `SalesReturnController`, `QuickSaleShortcutController`, `PaymentSalesController`, `PaymentSaleReturnsController`, `QuotationsController`, `ShipmentController`, `StripeController`.
- **Models:** `Sale` (`is_pos`, `client_uuid`, `Ref`, `statut`, `payment_statut`, `paid_amount`, `GrandTotal`, plus walk-in customer & automotive fields), `SaleDetail` (`keep_stock`, `tax_method`, `discount_method`, `imei_number`), `SaleReturn`/`SaleReturnDetails`, `PaymentSale`/`PaymentSaleReturns`, `DraftSale`/`DraftSaleDetail`, `PosSetting`, `QuickSaleShortcut`, `Quotation`/`QuotationDetail`, `Shipment`, `InvoiceNumberReservation`, `PaymentWithCreditCard`.

### Key Tables

- **`sales`** — `is_pos`, `Ref`, `client_uuid` (idempotency), `statut` (completed/pending/ordered), `payment_statut`, `paid_amount`, `GrandTotal`, tax/discount/shipping, walk-in fields (`customer_name/phone/address/note`), `is_public`, automotive fields (`reg_no`, `make_model`, `engine_no`, `chasis_vin`, etc.).
- **`sale_details`** — `tax_method` (1=exclusive/2=inclusive), `discount_method` (1=%/2=fixed), `keep_stock` (skip inventory), `imei_number`.
- **`sale_returns`/`sale_return_details`** — reverse a sale; increments stock when `statut='received'`.
- **`payment_sales`/`payment_sale_returns`** — `Reglement` (cash/credit card), `montant`, `change`, `account_id`.
- **`invoice_number_reservations`** — `Ref`, `device_id`, `status`, `UNIQUE(company_id, Ref)`.
- **`pos_settings`** — POS UI toggles (`products_per_page`, `show_barcode`, etc.).

### Core Flows

**Online POS (`POST /api/pos/create_pos`).** Permission `Sales_pos`; validates client/warehouse/payment; `check_stock()` blocks on shortage; DB transaction: `create_pos_sale()` → `store_sale_details()` (bulk insert with explicit `company_id` stamp; unit-aware decrement unless `keep_stock=1`) → `authorize_record()` → `record_sale_payment()` (cash `PaymentSale` or `charge_credit_card()` via Stripe, saving `charge_id`).

**Stock decrement logic:** if `keep_stock=0` and a warehouse row exists — operator `/` → `qte -= qty / operator_value`; operator `*` → `qte -= qty * operator_value`; else 1:1. Products without a sale unit but `type != is_service` fall back to 1:1. Missing row or `keep_stock=1` skips entirely.

**Offline sync (`POST /api/pos/sync_offline_sales`).** Per sale: check `UNIQUE(company_id, client_uuid)` → `duplicate` if present; rebuild the request; bind company (from warehouse for super-admin); **flag** (never block) overselling; replay through the same transaction. Response returns `created`/`duplicate`/`error` with `server_id`, `Ref`, `stock_conflict`.

**Invoice number pre-allocation (`POST /api/pos/reserve_invoice_numbers`).** Reserves a block (1–1000, default 500) of collision-safe random refs per device, prefixed by `Tenant::refPrefix('SL')`, into `invoice_number_reservations`. Used offline refs are marked `used` on sync.

**Offline bootstrap (`GET /api/pos/offline_bootstrap`).** Returns a tenant snapshot (warehouses, clients, categories, brands, units, accounts, suppliers, products, stock) for IndexedDB caching.

**Returns / Payments / Quotations / Shipments.** Returns increment stock when `statut='received'`. Payment capture recomputes `payment_statut` and credits/debits account balances (Stripe refunds on deletion). Quotations are non-taxable, no stock impact, convertible to sale, carry `description_of_estimate`. Shipments link to `sale_id` and update `sale.shipping_status`.

**Quick Sale shortcuts.** Three-tier resolution (user > company > system default) via `GET/POST /api/quick_sale/shortcuts[/company|/user]`; company save requires `manageCompany`, user save is auth-user-only.

### Business Rules

Payment status: unpaid (due == total), partial (0 < due < total), paid (due ≤ 0). Account balance is a running ledger (payment +, delete −, return −). Online generates random 8-digit refs skipping existing/reserved; offline uses pre-allocated refs; `UNIQUE(company_id, Ref)` guards collisions. Record ownership: users lacking `record_view` may only edit their own sales/returns (`authorize_record()`).

### Notable/Risky Patterns

Bulk `SaleDetail::insert()` bypasses the trait — `company_id` must be stamped explicitly or line items become invisible. Stripe charges are not idempotency-keyed (retry-after-lost-response could double-charge — recommend a Stripe idempotency key). Offline overselling is intentionally flagged, not blocked. Unit operator direction is data-entry dependent (no schema validation). Missing warehouse rows silently skip stock management (consistent between `check_stock` and decrement).

---

## 3. Products, Warehouses & Stock Management

All product-related models use `BelongsToCompany`. **Critical:** bulk `product_warehouse::insert()` in `ProductsController::store` (lines 490, 885, 923) and `WarehouseController::store` (line 107) must set `company_id` explicitly — `insert()` bypasses the creating hook.

### Products & Variants

**`Product`** — `code`, `Type_barcode`, `name`, `cost`, `price`, `unit_id`/`unit_sale_id`/`unit_purchase_id`, `stock_alert`, `category_id`, `brand_id`, `is_variant`, `is_imei`, `tax_method`, `type`. Types: `is_single`, `is_combo` (components in `combined_products` with per-component `quantity`), `is_variant` (children in `product_variants`, parent cost/price 0), `is_service` (non-inventoried). Three unit fields enable buy/store/sell in different units via `operator` (`*`/`/`) and `operator_value`.

**`ProductVariant`** — distinct SKU with independent cost/price/barcode; tracked in `product_warehouse` via `product_variant_id`. **`CombinedProduct`** — combo component (`product_id`, `combined_product_id`, `quantity`); adjusting a combo `add` decrements components and increments the combo.

### Warehouse & Stock

**`Warehouse`** — storage location; `assignedUsers()` many-to-many via `user_warehouse`. Creating a warehouse auto-creates `product_warehouse` rows for all products. **`product_warehouse`** — `qte` (base-unit quantity), `manage_stock` (0 = non-inventoried), nullable `product_variant_id`; queries filter `deleted_at = null`. **`UserWarehouse`** (`user_id`, `warehouse_id`) — **not tenant-scoped (a known bug)**.

**`Unit`** — base units (`base_unit=NULL`, `operator='*'`, value 1) and derived units. All `product_warehouse.qte` values are stored in the base unit; conversions happen on-the-fly at sale/purchase time.

### Adjustments & Transfers

**`Adjustment`/`AdjustmentDetail`** — `type` add/remove; per-company `Tenant::refPrefix('AD')`; combos validate then adjust component + combo stock in-transaction. **`Transfer`/`TransferDetail`** — `statut` pending/sent/completed; `sent` decrements source, `completed` also increments destination; unit conversion via `purchase_unit_id`; delete/status-change reverses movements.

### Controllers (highlights)

`ProductsController`: `index`, `store` (variants/combos, auto warehouse rows), `add_stock` (idempotent top-up via `save()`), `update` (complex variant/combo transitions, 200×200 image resize), `quick_update` (catalog-only, rejects variant/combo), `import_products` (CSV `;`-delimited, all `is_single`), `Products_by_Warehouse` (eager-loads units to avoid N+1; unit conversion + tax-method Net_price), `Products_Alert`, `count_stock_list`/`store_count_stock` (Excel export). `AdjustmentController`, `TransferController`, `WarehouseController`, `UnitsController` (prevents self-reference, refuses delete if sub-units exist), `BrandsController` (multi-category, image), `CategorieController`.

### Reporting & Security

**`StockExport`** — formula-injection prevention (prefixes cells starting with `=`, `+`, `-`, `@`, tab, CR with a single quote); quantity column set to TEXT. Image uploads use `Tenant::assetName()` (random name + company id + extension whitelist), stored flat in `public/images/` with filename-embedded isolation.

### Risky Patterns

Bulk-insert `company_id` omission; N+1 in `Products_by_Warehouse` without eager loading; combo validation assumes component `product_warehouse` rows exist; unit conversion with null `unitPurchase`; `UserWarehouse` not tenant-scoped.

---

## 4. Purchase Management

Complete supplier workflow — purchase orders, stock receiving, returns, supplier payments, reconciliation. All models use `BelongsToCompany`; all mutations wrap in `DB::transaction(..., 10)` (isolation level 10).

### Controllers

- **`PurchasesController`** — `index`, `store` (validates supplier/warehouse; `getNumberOrder()` ref `{prefix}PR_XXXX`; `client_uuid` for offline; **stock receiving** when `statut='received'` with unit conversion; bulk `PurchaseDetail::insert`), `sync_offline_purchases` (idempotent `UNIQUE(company_id, client_uuid)`, company from warehouse if unbound), `update` (reverse old stock, apply new, block if a return exists), `destroy` (reverse stock + payments), `show`, `get_Products_by_purchase`, PDF/email/SMS/WhatsApp, `store_import_purchases` (CSV).
- **`PurchasesReturnController`** — returns (stock out when `statut='completed'`), standalone or linked to a purchase.
- **`PaymentPurchasesController`** / **`PaymentPurchaseReturnsController`** — supplier payments (`account.balance -= montant`) and credits (`+= montant`); reversible.
- **`ProvidersController`** — supplier master + aggregated dues; `pay_supplier_due` / `pay_purchase_return_due` allocate one payment across multiple invoices oldest-first.

### Models

`Purchase` (`statut` pending/received, `payment_statut`, `paid_amount`, `client_uuid`), `PurchaseDetail` (cost, `tax_method` 1/2, `discount_method` 1/2, `purchase_unit_id`, `imei_number`), `PurchaseReturn`/`PurchaseReturnDetails`, `PaymentPurchase`/`PaymentPurchaseReturns`, `Provider`. (`PurchaseClient`/`PurchaseClientDetail` are unused remnants.)

### Stock & Financials

Receiving/return applies unit conversion (`operator '/'` → `qte += qty / value`; `'*'` → `qte += qty * value`; else 1:1) and reverses on delete/update. Payment status uses exact `===` float comparison (**risk:** rounding). Line tax/discount by method flags: discount `2`=fixed / else `%`; tax `1`=on-top / `2`=inclusive.

### Risky Patterns

Unit-conversion stock logic duplicated ~15× (refactor candidate); float-equality on `payment_statut`; silent stock-update failure when `product_warehouse` missing; CSV import not transaction-wrapped.

---

## 5. HRM Module

Employee lifecycle, org structure, attendance, leave, payroll — all scoped by `BelongsToCompany`.

### Controllers (`app/Http/Controllers/hrm/`)

`EmployeesController` (CRUD + leave-allocation delta logic on `total_leave` change, social profiles, experiences, accounts), `AttendancesController` (shift-based `late_time`/`depart_early`/`overtime`/`total_work` computed against `office_shifts`; non-admins see only own records), `LeaveController` (duration = end − start + 1; approving deducts `remaining_leave`; status/duration changes rebalance; attachment cleanup), `PayrollController` (double-entry with account balance; transactional; `PS_N` refs), `DepartmentsController`, `DesignationsController`, `LeaveTypeController`, `OfficeShiftController` (14 day-time columns, `HH:iA` format), `HolidayController`, `EmployeeAccountController` (allowlist `$request->only()`), `EmployeeExperienceController`, `CompanyController` (super-admin gated CRUD; normal users manage own company only), `CoreController` (dependent dropdowns).

### Models

`Employee` (dept/designation/office_shift FKs, `total_leave`/`remaining_leave`, `basic_salary`/`hourly_rate`, active = `deleted_at IS NULL AND leaving_date IS NULL`), `Attendance`, `Leave`, `LeaveType`, `Payroll`, `Department` (`department_head` FK), `Designation`, `OfficeShift`, `Holiday`, `EmployeeAccount`, `EmployeeExperience`, `EmployeeProject`/`EmployeeTask` (M-to-M pivots).

### Business Rules

Approving a leave immediately deducts balance; insufficient balance → 422. Attendance compared per day-of-week; null shift-day → present, no penalties. Payroll is bidirectional with `account.balance`; account optional. All mutations transactional.

### Risky Areas

Complex leave-balance branching; DateTime shift parsing throws raw exceptions; hard-coded `HH:iA` format; non-transactional file cleanup; duplicate `get_departments_by_company` routes; no audit trail on approvals/payroll.

---

## 6. Financial Management

Accounts (bank/cash), deposits (money in), expenses (money out), inter-account transfers, currencies — all `BelongsToCompany`; balances mutated atomically.

### Models & Tables

`Account` (`initial_balance` immutable, `balance` mutated by every deposit/expense/transfer), `Deposit` (`deposit_ref`, `+= amount`), `DepositCategory` (global, `title`), `Expense` (`Ref`, `warehouse_id`, `-= amount`), `ExpenseCategory` (user-scoped `name`), `TransferMoney` (`from/to_account_id`, moves funds), `Currency`. FK constraints RESTRICT; soft deletes throughout.

### Controllers

`AccountController`, `DepositsController` (transactional; `getNumberOrder()` DP prefix), `ExpensesController` (EXP prefix; warehouse-scoped), `CategoryDepositController`, `CategoryExpenseController` (user-scoped), `TransferMoneyController` (requires distinct accounts + sufficient balance; 400 on violation), `CurrencyController`. Deposits/Expenses filter to own records without `record_view`.

### Invariant & Flows

`balance = initial_balance + deposits − expenses + transfers_in − transfers_out`. All create/update/delete adjust balance atomically and reverse on soft-delete. Reference numbers per-tenant via `Tenant::refPrefix('DP'|'EXP')`.

### Risks

Concurrent transfers lack pessimistic locking (balance-check race); no amount-sign validation; balance skipped silently on missing account; `getNumberOrder()` uses `latest('id')` (id gaps); `Deposit` uses `hasOne` where `belongsTo` is correct; no currency-per-account; `warehouse_id` cross-tenant leak risk if warehouses were global (they are scoped).

---

## 7. Customers, E-commerce & Project/Task Tracking

### Customers (`Client` / `ClientController`)

`name`, `code` (per-company sequential), `adresse`, `email`, `phone`, `country`, `city`, `tax_number`; soft deletes. `index` computes per-client `total_amount/paid/due` + return equivalents via `DB::table('sales'|'sale_returns')->tenant()`. `clients_pay_due` / `pay_sale_return_due` allocate a payment across unpaid sales/returns oldest-first, creating `PaymentSale` records and adjusting `account.balance`. CSV import (600s timeout).

### E-commerce (`EcommerceClient` / `ClientsEcommerceController`)

One optional storefront account per `Client`; `AuthenticatableTrait`; email unique **per company**; password hashed (`min:6`); `status` flag. `store` rejects if the client already has an account (403); `update` keeps `Client.email` and `EcommerceClient.email` in sync. Risks: username not re-synced on `Client.name` change; implicit password-clear via `'null'` string; email-uniqueness in `update()` relies on middleware for company scope.

### Projects & Tasks

`Project` (belongs to both Company and Client; `assignedEmployees()` via `employee_project`; status not_started→progress→completed/cancelled), `Task` (belongs to Project; `employee_task`; unused `priority`/`task_progress`/`estimated_hour`). `TaskController::show` references non-existent `TaskDiscussion`/`TaskDocument` models (**broken**); `create()` uses `view` auth (should be `create`). No date validation, no cascade-on-delete, no store/update validation that assigned employees belong to the project's company.

---

## 8. Reports, Dashboard, Backups & Setup

### ReportController (~2814 lines)

Customer/supplier/warehouse reports, stock & inventory (`Warhouse_Count_Stock`, `count_quantity_alert`), **Profit & Loss** (`ProfitAndLoss` → `CalculeCogsAndAverageCost` with per-product FIFO/average COGS), top products/customers, user-activity reports, stock report, product-sales details. Uses `DB::table()->tenant()`, `authorizeForUser()`, `App\Support\Sort`. Standard `perPage = -1` = all rows.

**Performance issues:** `CalculeCogsAndAverageCost` is ~O(n²) with 8+ queries/product; `users_Report` runs 7 tenant queries/user (N+1); `stock_Report` and `get_sales_by_product` have in-loop queries. **Bugs:** `Returns_Purchase_Warehouse` (line 1354) uses `orWhere` instead of `where`; `CalculeCogsAndAverageCost` (line 1978) uses `=` instead of `==`.

### DashboardController (656 lines)

`dashboard_data()` returns 7-day sales/purchases/payments charts, top customers (month), top products (year), and a consolidated report (today/yesterday totals, stock alerts, last 5 sales). Warehouse filtering (`is_all_warehouses` or `UserWarehouse`), `record_view` scoping. `Payment_chart` runs 5 payment queries (UNION candidate).

### Backups / Update / Setup / TestDb / BaseController

`BackupController` lists/generates/deletes SQL dumps in `storage/app/public/backup/` (super-admin only; whole shared DB). `UpdateController` version check + `lastStep()` (migrate, re-seed role-1 permissions, SMS gateway swap). `SetupController` install wizard (`changeEnv()` regex `.env` edit, `migrate:fresh --seed`, Passport install, `installed` marker). `TestDbController` PDO connection test (creates DB on error 1049). `BaseController` utilities: `default_warehouse()`, `sendResponse/sendError`, cookie helpers (raw `$_COOKIE`), `Set_config_mail()`, `get_Module_Info()`.

**Concerns:** unsafe regex `.env` editing (no escaping/transactional safety), `migrate:fresh` destructive, cookies via `$_COOKIE` not the facade, no result caching for expensive reports.

---

## 9. Settings, Company Management & Integrations

### Settings Controllers

`SettingsController` (general settings, logo 80×80 with `Tenant::assetName()`, `.env` timezone via `setEnvironmentValue()` + `config:cache`, `get/update_pos_Settings` via `PosSetting::currentOrCreate()`/`findOrFail`, `Clear_Cache`), `ModuleSettingsController` (Nwidart modules: enable/disable, migrate, upload ZIP + seed role-1 permissions), `MailSettingsController` (`Server` SMTP row — plaintext password), `Sms_SettingsController` (Twilio/Nexmo/Infobip to `.env`, default gateway in `settings.sms_gateway`), `Payment_gateway_SettingsController` (Stripe keys to `.env`), `Notifications_Template` (tenant-scoped `SMSMessage`/`EmailMessage`; email body sanitized via HTMLPurifier whitelist).

### Super-Admin Company Management (`SuperAdmin/CompanyController`)

Unscoped cross-tenant `index`/`show` (users/products/sales counts), `store` (onboarding + slug uniqueness vs `company_domains`), `update`, domain management (add/verify/force-verify/delete, real DNS TXT lookup), `suspend`/`activate`, `setOfflineEnabled`, `destroy`, `users` (`allCompanies()`), `impersonate`/`stopImpersonate` (server-side `impersonator_id`, `impersonation_logs`), `selectCompany` (`elite_view_company` cookie), `features`/`saveFeatures` (`company_features`), `impersonationLogs`.

### Tenant Domain & Onboarding

`CompanyDomainController` (tenant-facing add/verify/force-verify, scoped by `companyId()`), `CompanyOnboardingController` (public signup → service). **`CompanyOnboardingService::create()`** runs one transaction creating: Company, default Currency (USD), Walk-in Client, Main Warehouse, cloned company-specific Owner Role (copies template permissions), Owner User (`company_id`/`is_super_admin` set explicitly, not mass-assignable), `role_user` pivot, Settings (auto invoice prefix), PosSetting, and (if table exists) a primary auto-verified CompanyDomain. Runs with no tenant bound — every row's `company_id` is set explicitly.

### User & Permission Management

`UserController` — `index` (scoped; `record_view` or self), **`GetUserAuth`** (SPA init: avatar, `is_super_admin`, `company_id`, `viewing_company_id/name`, `enabled_features`, `offline_enabled`, `quick_sale_shortcuts` via `ShortcutService`, currency/logo/language/permissions/role), `store`/`edit`/`update` (avatar 128×128, warehouse assignment, `role_user`), `updateProfile`, `IsActivated`. `PermissionsController` — roles CRUD; shared template roles (`company_id = NULL`) are super-admin-only to modify.

### ShortcutService & Domain/SSL Jobs

`ShortcutService` — 3-level resolution (system defaults ← company ← user) from `config/shortcuts.php` and `quick_sale_shortcuts`; normalizes keys, validates against allowed/reserved lists, detects collisions. `VerifyCompanyDomainJob` (10 retries/5-min backoff, DNS TXT poll → demote other primaries → dispatch SSL). `IssueSslCertificateJob` (proxy mode marks `ssl_status='issued'`; certbot mode shells out + reloads Apache).

### Security Risks

Plaintext credentials in `.env` and DB (SMS/Stripe/SMTP); direct `.env` string manipulation (no transactional safety); impersonation session not regenerated (intentional trade-off); broad HTMLPurifier whitelist; suppressed DNS errors; `@unlink()` without logging.

---

## 10. Backend Wiring

### Routes (dual pipeline)

**Web** (`routes/web.php`): login, password reset, setup/update wizards, impersonation (web pipeline for consistent session encryption + `CreateFreshApiToken`), catch-all SPA `/{vue?}`. **API** (`routes/api.php`): all business endpoints (`auth:api` + `Is_Active`), public `/api/ping`, rate-limited auth. Route groups: POS/Sales, Inventory/Products, Purchases, People/HRM, Financials, Settings/Shortcuts/Mail/SMS/Payment/Templates, Reports, Backup (super-admin), Print/PDF (now auth-required), Modules, Super-Admin panel (`/api/super-admin/companies`).

### Middleware, Console, Mail, Exceptions

Kernel groups as in "Request Lifecycle." Console: `DatabaseBackUp` (`database:backup`, daily, `mysqldump` via `DUMP_PATH`, whole shared DB), `Migrate` (`auto:Migrate`). Mail: `CustomEmail`, `Password_Reset_Request`, `Password_Reset_Success`, `ResetMail` (markdown templates). `Exceptions/Handler` returns JSON 404/403 for `ModelNotFound`/`AuthorizationException`.

### Config & Helpers

`config/features.php` (per-company feature → label/nav/paths), `config/shortcuts.php` (keyboard defaults, allowed F2–F10/ENTER/ESC/TAB/ARROW/CTRL-ALT combos, reserved F1/F5/F11/F12). `config/auth.php` guards web/api/store. `config/backup.php` (Spatie retention). `app/utils/helpers.php`: `filter()`, `Show_Records()` (record_view scoping), `Get_Currency()/Code()`, `numberToWords()`.

### Notable Risks

`Is_Active` middleware runs **after** `$next($request)` (controller already executed); most API endpoints lack rate limiting; single monolithic backup exposes all tenants; MySQL `strict:false`; per-company invoice counter may race under concurrency.

---

## 11. Database & Migration Architecture

### Tenancy Foundation

`companies` (root), `company_domains` (Host→company, pre-auth), `company_features` (negative list: row = disabled; absence = enabled). `users.company_id` (NULL = super-admin) + `is_super_admin`. Migration `2026_08_24_100002` adds nullable indexed `company_id` to ~50 tenant tables (products, sales, purchases, payments, accounts, HR, settings, drafts, ecommerce, combos, messaging, etc.). `2026_08_24_100004` backfills all existing data to Company #1 (idempotent, no-op down).

### Roles Per Company (`2026_08_25_100002`)

Solved globally-shared roles: added `roles.company_id`; clones each shared role used by a tenant into a company-owned copy and repoints users; keeps `company_id = NULL` templates for super-admin and onboarding. Role scope: `company_id = current OR company_id IS NULL`.

### Offline Support

`invoice_number_reservations` (`UNIQUE(company_id, Ref)`), `sales.client_uuid` (`UNIQUE(company_id, client_uuid)`; NULL for online), `companies.offline_enabled` (default 1), `sales UNIQUE(company_id, Ref)`.

### Feature Migrations

`quick_sale_shortcuts` (`UNIQUE(company_id, user_id, action)`), `impersonation_logs` (server-side `impersonator_id`), automotive sale/quotation fields, `sales.discount_percentage`/`is_public`/`note`, `settings.invoice_prefix`, `brands.category_id`, payment `account_id` columns.

### Seeders & Migration Timeline

Laravel-5-era seeders in `/database/seeds/` (User/Setting/Permissions/Role/PermissionRole/UserRole + reference data); backfill migration handles `company_id = 1`. Timeline phases: 2022 HR, 2023 accounting, 2025 automotive, 2026-08 multi-tenancy Phase 1–2, 2026-08-26 audit/shortcuts, 2026-09 offline Phases 1.1–1.3.

### Notable Patterns / Risks

Clever: global-scope fallback, NULL-company role templates, negative feature list, asset-name isolation, `UNIQUE(company_id, Ref)`. Risky: nullable-`company_id` = super-admin semantics, `user_warehouse` not tenant-scoped, backfill down() is a no-op, role-cloning migration can be slow on large DBs, permissions catalog global, seeders not tenant-aware, `settings` assumed single-row-per-company.

---

## 12. Frontend SPA Architecture

### Bootstrap & Routing

`main.js` configures axios (`/api/`, CORS credentials), registers the service worker, IndexedDB, sync engine, connectivity heartbeat, warmup, request/response interceptors, and plugins (VeeValidate, Vue-Select, i18n, etc.). `router.js` (1552 lines) uses lazy chunks with `FEATURE_ROUTE_MAP` gating, super-admin `meta.superAdmin` guards, offline-safe routes (`/app/sales/sale`, `/app/pos`, `/app/offline/pending`, `/app/purchases/create`), and offline bounce-to-Quick-Sale.

### Vuex Store

Modules: `auth` (user/permissions/features/modules; `refreshUserPermissions()` hits `/api/get_user_auth`, offline-caches to `localStorage.elite_auth_cache`), `config` (theme/RTL/layout), `language` (18 locales), `largeSidebar`/`compactSidebar`, `offline` (connectivity, pending count, sync timestamps).

### Layout & Navigation

`largeSidebar/index.vue` (TopNav + Sidebar + Footer + impersonation banner + router-view). `Sidebar.vue` (1100+ lines) shows menu sections gated by permissions **and** features (`featureOn()` vs `enabledFeatures`), with keyboard-shortcut hints. `nav_shortcuts.js` — Ctrl+key direct navigation, `?` help overlay.

### i18n & Multi-Tenancy Frontend

18 languages via Vue-i18n; user's `default_language` drives initial locale. Backend `GetUserAuth` returns `enabled_features`, `offline_enabled`, `viewing_company_id/name`, and `quick_sale_shortcuts` for the SPA. Feature gating is enforced at three levels (sidebar visibility, router guard, backend 403).

### Risks

Cookie-based "view-as" is not a security boundary (relies on backend 403); single-role model; permission enumeration in `GetUserAuth`; stale offline inventory cache; unsandboxed addon modules; `/api/ping` every ~1s (server load); no localStorage quota management.

---

## 13. Offline-First Architecture

Four-phase design: connectivity detection (Phase 2), offline queueing (Phase 3), auto-sync (Phase 4), staff-visibility UI (Phase 6). Works even with MySQL down.

### Client Modules (`resources/src/offline/`)

- **`connectivity.js`** — heartbeat `GET /api/ping` every 20s (8s timeout); OS offline flag authoritative; persists `elite_net_online`.
- **`offlineDb.js`** — Promise-wrapped IndexedDB `elitepos_offline` with stores `refdata`, `outbox`, `synced`, `numberPool`, `purchase_outbox`, `purchase_synced`.
- **`refCache.js`** — tenant snapshot cache + **90-day offline window** (`withinOfflineWindow()`, `markSynced()`).
- **`numberPool.js`** — reserve real invoice numbers (block of 500, refill when low) via `/api/pos/reserve_invoice_numbers`; stable device UUID.
- **`purchaseOffline.js`** — offline stock-in mirror; `drainPurchaseOutbox()` → `/api/pos/offline_sync_purchases`.
- **`syncEngine.js`** — `drainOutbox()` batches (25) to `/api/pos/offline_sync`, exponential backoff (5s→60s), moves `created`/`duplicate` to `synced`, retries `error`, full-page reload after success.
- **`warmup.js`** — proactively caches all POS reads on online boot.

### Service Worker (`public/sw.js`) & Interceptors

Network-first for navigations (falls back to `/offline.html`), cache-first for assets, never caches `/api/*`; cache version `elitepos-shell-v6`. `main.js` request interceptor fail-fasts GET reads when offline (falls back to IndexedDB); response interceptor re-pings on 5xx/no-response to flip state instantly.

### Backend Endpoints

`GET /api/ping` (fast TCP probe → 200/503), `GET /api/pos/offline_bootstrap` (tenant snapshot), `POST /api/pos/offline_sync` (idempotent replay via `UNIQUE(company_id, client_uuid)`; flags `stock_conflict`), `POST /api/pos/reserve_invoice_numbers`, `POST /api/pos/offline_sync_purchases`.

### Decisions & UI

Offline-first sales; **cash-only offline**; overselling flagged not blocked; 90-day window; device-minted idempotency UUIDs; pre-allocated invoice numbers. The Pending Sync page (`pending_sync.vue`) shows waiting/synced sales & purchases, manual "Sync Now," reprint (shared `InvoicePOS`), delete, and stock-conflict badges. Server-authoritative throughout (`company_id`/`user_id`/`Ref` from token). Fully staged for Quick Sale and Create Purchase.

### Risks

90-day stale-data window; overselling requires manual inventory adjustment; per-browser (not per-user) IndexedDB; lost pre-allocated numbers on device death (no TTL cleanup); rare concurrent-reservation contention (guarded by UNIQUE index).

---

## Cross-Cutting Concerns

### Multi-Tenancy

Row-level isolation is the single most important invariant: the `BelongsToCompany` global scope + `ResolveTenant`/`ResolveTenantFromDomain` middleware + `Tenant` helper enforce it consistently. Bulk `insert()` calls (sale/purchase details, product_warehouse) **must** stamp `company_id` explicitly since they bypass the creating hook. Cross-tenant access is only via the explicit `allCompanies()` escape hatch (super-admin reports/backup) or a super-admin's `elite_view_company` view filter. File uploads embed `c{companyId}_` in filenames; storage paths use `companies/{id}/`.

### Permissions & Policies

Users have a single `role_id`; roles carry many permissions (`permission_role`); 44 policies check `$user->hasRole($permission->roles)`. Roles are per-company with NULL-company global templates; **permissions are a global catalog** (a known limitation — no per-tenant permission customization). `record_view` controls own-vs-all record visibility across many modules. Frontend gating is UX only — the backend enforces 403.

### Offline Mode

Idempotent device-UUID queueing, pre-allocated invoice numbers, 90-day window, cash-only, overselling-flagged-not-blocked. Service worker + IndexedDB let the entire SPA boot and operate with zero network. Per-company `offline_enabled` toggle (default on).

### Performance

- **OPcache** enabled (`php.ini`); config/route caching applied (note: switching `.env` requires `config:cache`).
- **N+1 fixes:** `Products_by_Warehouse` eager-loads units (fixed a ~5000ms→460ms regression); further N+1 remain in `ReportController::users_Report`/`stock_Report` and `Payment_chart`.
- **P&L COGS** (`CalculeCogsAndAverageCost`) is ~O(n²) — the top optimization target (recommend DB-side COGS / materialized views / caching).
- Duplicated unit-conversion stock logic (~15×) is a maintainability/consistency risk.

### Known Limitations

- **Globally-shared permissions catalog** (only roles are per-company).
- **`user_warehouse` pivot not tenant-scoped** (bug; relies on business logic).
- Plaintext credentials in `.env`/DB (SMS, Stripe, SMTP); unsafe regex `.env` editing.
- `Is_Active` middleware runs after the controller executes.
- Most API endpoints have no rate limiting; monolithic backup exposes all tenants.
- Float-equality on `payment_statut`; no amount-sign validation; concurrent-transfer/invoice-number races without pessimistic locking.
- `TaskController::show` references non-existent models (broken); `Returns_Purchase_Warehouse` `orWhere` bug; `CalculeCogsAndAverageCost` `=` vs `==` bug.
- Cookie-based "view-as" is a convenience filter, not a security boundary.

---

## Where to Look

| Task | File(s) / Directory |
|------|---------------------|
| Tenant scoping / global scope | `app/Traits/BelongsToCompany.php` |
| Per-company branding, prefixes, upload names, storage | `app/Support/Tenant.php` |
| Safe sort params | `app/Support/Sort.php` |
| Tenant resolution | `app/Http/Middleware/ResolveTenant.php`, `ResolveTenantFromDomain.php` |
| Feature gating (backend) | `app/Http/Middleware/EnsureFeatureEnabled.php`, `config/features.php` |
| Company suspend / domain / super-admin guards | `EnsureCompanyActive.php`, `EnforceDomainCompany.php`, `EnsureSuperAdmin.php` |
| Login / token issuance | `app/Http/Controllers/AuthController.php`, `Auth/LoginController.php` |
| Policies & token lifetimes | `app/Policies/*`, `app/Providers/AuthServiceProvider.php` |
| Raw-query `->tenant()` macro | `app/Providers/AppServiceProvider.php` |
| Online POS + offline sync + invoice reservation | `app/Http/Controllers/PosController.php` |
| Stock decrement / bulk-insert stamping | `PosController::store_sale_details` (line ~1011), `check_stock` |
| Invoice sales / ref generation | `app/Http/Controllers/SalesController.php` |
| Sales returns / return payments | `SalesReturnController.php`, `PaymentSaleReturnsController.php` |
| Quotations / shipments | `QuotationsController.php`, `ShipmentController.php` |
| Stripe integration | `StripeController.php`, `PaymentSalesController.php`, `PaymentWithCreditCard` model |
| Quick Sale UI (offline-aware) | `resources/src/views/app/pages/sales/quick_sale.vue` |
| Traditional sale form | `resources/src/views/app/pages/sales/create_sale.vue` |
| POS invoice print | `resources/src/views/app/pages/sales/InvoicePOS.vue` |
| Product CRUD / variants / combos / import | `app/Http/Controllers/ProductsController.php` |
| Adjustments / transfers / warehouses / units | `AdjustmentController.php`, `TransferController.php`, `WarehouseController.php`, `UnitsController.php` |
| Stock export (formula-injection safe) | `app/Exports/StockExport.php` |
| Purchases + offline sync + supplier dues | `PurchasesController.php`, `ProvidersController.php` |
| Purchase returns / payments | `PurchasesReturnController.php`, `PaymentPurchasesController.php`, `PaymentPurchaseReturnsController.php` |
| HRM (employees/attendance/leave/payroll) | `app/Http/Controllers/hrm/*` |
| Accounts / deposits / expenses / transfers / currencies | `AccountController.php`, `DepositsController.php`, `ExpensesController.php`, `TransferMoneyController.php`, `CurrencyController.php` |
| Customers / payment allocation / CSV import | `ClientController.php` |
| E-commerce storefront accounts | `ClientsEcommerceController.php` |
| Projects / tasks | `ProjectController.php`, `TaskController.php` |
| Reports (incl. P&L COGS) | `app/Http/Controllers/ReportController.php` |
| Dashboard metrics/charts | `app/Http/Controllers/DashboardController.php` |
| Backups / update / setup / db-test | `BackupController.php`, `UpdateController.php`, `SetupController.php`, `TestDbController.php` |
| Company settings / logo / caches | `SettingsController.php` |
| Modules / mail / SMS / payment gateway / templates | `ModuleSettingsController.php`, `MailSettingsController.php`, `Sms_SettingsController.php`, `Payment_gateway_SettingsController.php`, `Notifications_Template.php` |
| Super-admin company/domain/feature/impersonation | `app/Http/Controllers/SuperAdmin/CompanyController.php` |
| Tenant onboarding (single transaction) | `app/Services/CompanyOnboardingService.php` |
| Keyboard-shortcut resolution | `app/Services/ShortcutService.php`, `config/shortcuts.php` |
| Domain DNS verify / SSL issuance | `app/Jobs/VerifyCompanyDomainJob.php`, `IssueSslCertificateJob.php` |
| SPA init / user context | `UserController::GetUserAuth`, `resources/src/store/modules/auth.js` |
| Routes | `routes/api.php`, `routes/web.php`, `routes/console.php` |
| Console commands / schedule | `app/Console/Kernel.php`, `app/Console/Commands/DatabaseBackUp.php` |
| Global helpers | `app/utils/helpers.php` |
| Offline client layer | `resources/src/offline/*` (`connectivity`, `offlineDb`, `refCache`, `numberPool`, `purchaseOffline`, `syncEngine`, `warmup`) |
| Service worker / offline shell | `public/sw.js`, `public/offline.html` |
| Pending-sync staff UI | `resources/src/views/app/pages/offline/pending_sync.vue` |
| Router / sidebar / nav shortcuts | `resources/src/router.js`, `containers/layouts/largeSidebar/Sidebar.vue`, `config/nav_shortcuts.js` |
| Multi-tenancy migrations | `database/migrations/2026_08_24_*`, `2026_08_25_*`, `2026_09_*` |
| Seeders | `database/seeds/*` |
