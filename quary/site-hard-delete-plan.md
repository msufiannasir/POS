# Plan — Hard-Delete a Site (Super-Admin): Permanently Purge from the Database

**Author:** generated for Elite POS
**Date:** 2026-10-07
**Status:** PLAN ONLY — not implemented. Build on **test-pos first**, then promote to elite_pos.

---

## 1. Goal
When a super-admin deletes a site in the Super-Admin panel, allow a **permanent purge**:
every record belonging to that company is physically removed from the database so that
**no record of the site exists anywhere** — company row, its users, products, sales,
purchases, settings, domains, HRM data, everything.

This is a **destructive, irreversible** operation and must be engineered as such:
safe by default, impossible to trigger by accident, always backed up first.

---

## 2. Current behavior (what exists today)
- `SuperAdmin\CompanyController@destroy($id)` performs a **soft delete only**:
  `$company->delete()` sets `deleted_at`; the row and ALL tenant data remain in the DB.
  It only clears `company_domains` mappings.
- There is **no** user-delete endpoint at all (`users` resource excludes `destroy`).
- So "delete" today = hide. Nothing is ever physically removed.

**Decision:** keep soft-delete as the normal action, and add a **separate, explicit
"Permanently Delete / Purge" action** that does the real hard delete. Two-step model:
`Soft-delete (recoverable)` → `Purge (irreversible)`.

---

## 3. Scope of data to purge (the cascade map)
A company's data is spread across **70 tables carrying a `company_id`** plus a few
related-by-key tables. Confirmed list (from `information_schema`, elite_pos):

accounts, adjustments, adjustment_details, attendances, brands, brand_category,
categories, clients, combined_products, company_domains, company_features, count_stock,
currencies, departments, deposits, deposit_categories, designations, draft_sales,
draft_sale_details, ecommerce_clients, email_messages, employees, employee_accounts,
employee_experiences, employee_project, employee_task, expenses, expense_categories,
holidays, impersonation_logs, invoice_number_reservations, leaves, leave_types,
office_shifts, offline_op_log, payment_purchases, payment_purchase_returns,
payment_sales, payment_sale_returns, payment_with_credit_card, payrolls, pos_settings,
products, product_variants, product_warehouse, projects, providers, purchases,
purchase_details, purchase_returns, purchase_return_details, quick_sale_shortcuts,
quotations, quotation_details, roles, sales, sale_details, sale_returns,
sale_return_details, settings, shipments, sms_messages, tasks, transfers,
transfer_details, transfer_money, units, users, warehouses.

**Plus** the parent row itself: `companies`.

**Also audit (may reference the company indirectly, no `company_id`):**
`permissions` / role-permission pivot (scoped by role), `oauth_*` Passport tokens
(scoped by user_id), password_resets, notifications, any files on disk
(`storage/app/.../{company_id}` uploads, product images, avatars, logos).

### Foreign keys
- 134 FK constraints exist (9 → companies, 21 → users, 14 → warehouses).
- Because FKs exist and are **not guaranteed `ON DELETE CASCADE`**, a naive
  `DELETE FROM companies` will fail on constraint violations.
- Two viable strategies (pick in §5):
  - **(A) Ordered manual delete** children → parents (safe, explicit, recommended).
  - **(B) Wrap in a transaction with `SET FOREIGN_KEY_CHECKS=0`** for the duration,
    delete every table by `company_id`, then re-enable and verify. Faster, but relies
    on us catching every table.

---

## 4. Safety requirements (non-negotiable)
1. **Super-admin only** — guard the route with the existing super-admin middleware;
   reject everyone else with 403.
2. **Never purge company id = 1 (Default Company)** — hard block.
3. **Never purge the super-admin's own currently-active company.**
4. **Two-step gate:** a site must already be **soft-deleted** before it can be purged
   (purge only operates on `deleted_at IS NOT NULL`), OR require an explicit
   `confirm=PURGE` flag. Prevents one-click accidental destruction of a live site.
5. **Typed confirmation in UI:** the super-admin must type the exact site name (and/or
   the word `DELETE`) to enable the purge button.
6. **Automatic backup BEFORE purge** (see §6) — no backup, no purge (fail closed).
7. **Single DB transaction** — all-or-nothing. Any error → full rollback, nothing lost.
8. **Audit log** — write who/when/what (company id, name, row counts deleted) to a
   `purge_audit` table and the Laravel log BEFORE committing.
9. **Count & report** — return the number of rows deleted per table for verification.

---

## 5. Backend design

### 5.1 New route (super-admin group, `routes/api.php`)
```
Route::delete('companies/{id}/purge', 'SuperAdmin\CompanyController@purge')
      ->middleware('super_admin');   // whatever the existing super-admin guard is
```
Keep the existing `destroy` (soft delete) untouched.

### 5.2 New service class: `app/Services/SitePurger.php`
Encapsulate the destructive logic in one tested place (not inline in the controller).

```php
class SitePurger
{
    /** Ordered list: children first, parents last. companies is ALWAYS last. */
    private const PURGE_ORDER = [
        // level 3 (line-item / detail tables)
        'sale_details','sale_return_details','purchase_details','purchase_return_details',
        'quotation_details','transfer_details','adjustment_details','draft_sale_details',
        'payment_sales','payment_sale_returns','payment_purchases','payment_purchase_returns',
        'payment_with_credit_card','shipments',
        // level 2 (transactions)
        'sales','sale_returns','purchases','purchase_returns','quotations','transfers',
        'adjustments','draft_sales','count_stock','transfer_money','deposits',
        'expenses','offline_op_log','invoice_number_reservations','impersonation_logs',
        // HRM
        'attendances','leaves','payrolls','employee_task','employee_project',
        'employee_experiences','employee_accounts','tasks','projects','employees',
        'designations','departments','office_shifts','holidays','leave_types',
        // product graph
        'product_warehouse','product_variants','combined_products','products',
        'brand_category','brands','categories','units','providers','clients',
        'ecommerce_clients','accounts','deposit_categories','expense_categories',
        // settings / misc
        'pos_settings','settings','currencies','quick_sale_shortcuts',
        'email_messages','sms_messages','company_features','company_domains',
        // identity (roles/users tied to company) — Passport tokens cleared per user first
        'roles','users',
        // parent
        'companies',
    ];

    public function purge(int $companyId): array { /* see 5.3 */ }
}
```
> The array must be reconciled against the live 70-table list in §3 during build —
> a CI/test assertion should fail if any `company_id` table is missing from the order.

### 5.3 Purge algorithm
```
DB::transaction(function () use ($companyId) {
    // 1. Pre-flight guards: id != 1, not own company, exists.
    // 2. Delete Passport tokens for this company's users (oauth_access_tokens,
    //    oauth_refresh_tokens) by user_id — these have no company_id.
    // 3. For each table in PURGE_ORDER:
    //       $counts[$t] = DB::table($t)->where('company_id', $companyId)->delete();
    //    (users/roles also by company_id; companies by id).
    // 4. Write purge_audit row (actor, company name, counts, timestamp).
    // 5. Commit.
});
// 6. After commit: delete on-disk files for the company
//    (storage uploads, product images, logos) — do this LAST, outside the txn,
//    because filesystem deletes can't be rolled back.
```
- Use **chunked deletes** for huge tables (sales/sale_details) if row counts are large,
  to avoid lock/timeout — delete in batches of e.g. 5000 inside the transaction, or
  raise `innodb_lock_wait_timeout` for the session.
- Prefer **Strategy A (ordered delete)**. Only fall back to
  `SET FOREIGN_KEY_CHECKS=0` if ordering proves impractical — and if used, re-enable in
  a `finally` and run a post-check for orphans.

### 5.4 New migration — audit table
```
Schema::create('purge_audit', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('company_id');
    $t->string('company_name');
    $t->unsignedBigInteger('actor_user_id');
    $t->json('row_counts');       // {table: rows_deleted}
    $t->timestamp('purged_at');
});
```

---

## 6. Automatic backup before purge (mandatory)
Before the transaction runs, dump **only this company's data** (or a full DB dump if
simpler) so the action is recoverable in an emergency:
- Option 1 (simple, robust): full `mysqldump` of the DB to
  `deploy/backups/purge_<slug>_<timestamp>.sql` via `exec()` /
  `Symfony\Process`. If the dump command fails → **abort the purge** (fail closed).
- Option 2 (targeted): dump per-table `WHERE company_id = ?` rows. More work; defer.
- Store the backup path in the `purge_audit` row.

---

## 7. Frontend (Super-Admin panel)
In the super-admin companies/sites view (`superadmin/*.vue` — the Sites list):
1. Keep existing **Delete** = soft delete.
2. On a **soft-deleted** site, show a red **"Permanently Delete"** button.
3. Clicking opens a **danger modal**:
   - Explains it is irreversible and lists what will be destroyed.
   - Requires the admin to **type the exact site name** to enable the confirm button.
   - Optional second checkbox: "I have a backup / I understand."
4. On confirm → `DELETE /companies/{id}/purge`.
5. Show the returned per-table deletion counts as a success toast; refresh the list.
6. Guard the button so it never shows for company id = 1 or the admin's own company.

---

## 8. Offline / sync considerations
- A purged company's `offline_op_log` rows are deleted; any device still holding
  queued offline ops for that company will fail to sync (company gone) — expected.
  The existing `op_dead` / rejected-op handling already parks unresolvable ops, so no
  infinite DB-hammer. Note this in release notes.
- Service worker / client caches on the admin's browser are irrelevant (server-side purge).

## 9. Testing plan (test-pos first — mandatory per project workflow)
1. Pick a throwaway company on **test-pos** (e.g. create "purge-test").
2. Seed it with: products, a sale, a purchase, a user, roles, settings, a domain.
3. Soft-delete it, then purge.
4. Assert: `SELECT COUNT(*)` on **all 70 tables** `WHERE company_id = X` = 0, and the
   `companies` row is gone.
5. Assert: no orphaned `oauth_*` tokens for the deleted users.
6. Assert: **other companies' data is untouched** (row counts before == after for a
   control company). This is the critical cross-tenant safety check.
7. Assert: FK integrity check passes (`SET FOREIGN_KEY_CHECKS` re-enabled; no orphans).
8. Assert: backup file was created and is non-empty.
9. Negative tests: purge of id=1 blocked; purge of own company blocked; non-super-admin
   gets 403; purge without prior soft-delete blocked (if that gate is chosen).
10. Automated regression test asserting PURGE_ORDER covers every `company_id` table.

## 10. Promotion to elite_pos
- Code is shared (one codebase, two DBs) → promotion = run the `purge_audit` migration
  on elite_pos + rebuild frontend bundle. Follow the standard test-pos → elite_pos flow.
- Take a full `elite_pos` backup before first production use.

## 11. Rollback / recovery
- Within the transaction: any failure auto-rolls back — DB is untouched.
- After commit: recovery only via the pre-purge backup (§6). This is why the backup is
  mandatory and fail-closed.

---

## 12. Build checklist (in order)
- [ ] Migration: `purge_audit` table (test-pos).
- [ ] `SitePurger` service + PURGE_ORDER reconciled to live schema.
- [ ] Coverage test: every `company_id` table is in PURGE_ORDER.
- [ ] Pre-purge `mysqldump` backup (fail-closed).
- [ ] `CompanyController@purge` + super-admin route + guards (id!=1, not own, 403).
- [ ] Passport token cleanup by user_id.
- [ ] Post-commit filesystem cleanup.
- [ ] Super-admin UI: soft-deleted list + "Permanently Delete" danger modal w/ typed name.
- [ ] Full test suite on test-pos (§9), incl. cross-tenant untouched check.
- [ ] Promote migration + bundle to elite_pos; full backup first.

---

### Summary
Normal delete stays a safe, recoverable **soft delete**. A new, separate, super-admin-only
**Purge** path does the real thing: automatic backup → single transaction → ordered
cascade delete across all 70 tenant tables + users/roles/tokens/files → audit row →
per-table deletion report. Guarded so it can never fire by accident or wipe the wrong
site. After purge, **no record of that site exists in the database.**
