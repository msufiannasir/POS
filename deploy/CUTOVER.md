# Elite POS — Multi-Tenancy Live Cutover Runbook

Takes the multi-tenancy work (Phases 1–5, migrations `2026_08_24_100001` … `100006`)
from the `test-pos` sandbox to the live `elite_pos` database.

> **Golden rule:** never run step 5 (the live migration) until steps 1–4 have all
> passed. Every destructive step has a rollback in `rollback.md`.

Paths assume this machine's XAMPP: `mysql` = `C:\xampp\mysql\bin\mysql.exe`,
`php` = `C:\xampp\php\php.exe`. Run the `.sh` scripts from Git-Bash in the project root.

---

## What the cutover changes on `elite_pos`

| Migration | Effect | Reversible |
|-----------|--------|------------|
| `100001_add_tenant_fields_to_companies_table` | adds `slug,is_active,trial_ends_at,plan_id,owner_user_id` to `companies` | drop columns |
| `100002_add_company_id_to_tenant_tables` | adds `company_id`(+index) to ~53 tenant tables | drop columns |
| `100003_add_company_fields_to_users_table` | adds `users.company_id`, `users.is_super_admin` | drop columns |
| `100004_backfill_company_id` | creates **Company #1**, assigns ALL existing rows to it | non-destructive (data-only) |
| `100005_add_invoice_prefix_to_settings_table` | adds `settings.invoice_prefix` | drop column |
| `100006_create_company_domains_table` | creates `company_domains` | drop table |

No existing column is altered or dropped; no existing row is deleted. Existing data
is only *tagged* with `company_id = 1`.

---

## Step 0 — Pre-flight

- [ ] Confirm all Phase 1–5 work is committed / on the server.
- [ ] Announce a short maintenance window (backfill on `product_warehouse` ≈ 2400 rows
      etc. is quick — expect < 1 minute of migration time, but plan for 15).
- [ ] Verify free disk for a full DB backup (`elite_pos` dump ≈ 1 MB here, tiny).

## Step 1 — Backup (MANDATORY)

```bash
bash deploy/backup.sh
```
Produces `deploy/backups/elite_pos_<stamp>.sql`. **Do not proceed without a good backup.**
Verify the file is non-empty and ends with `-- Dump completed`.

## Step 2 — Dry run on a throwaway copy

Proves the migrations succeed against a real copy of live data before touching live.

```bash
bash deploy/dry_run.sh
```
It copies `elite_pos` → `cutover_dryrun`, runs the 6 migrations, runs `deploy/verify.sh`
against it, and prints PASS/FAIL. **Only continue if it prints ALL CHECKS PASSED.**
(The script drops `cutover_dryrun` at the end.)

## Step 3 — Maintenance mode

```bash
C:/xampp/php/php.exe artisan down --render="errors::503"
```

## Step 4 — Final backup (with app quiesced)

```bash
bash deploy/backup.sh   # second, definitive snapshot while no writes happen
```

## Step 5 — Run the migration on LIVE

Make sure `.env` `DB_DATABASE="elite_pos"`, then:

```bash
C:/xampp/php/php.exe artisan config:clear
C:/xampp/php/php.exe artisan migrate --force
```
Expected: migrations `100001`–`100006` all `DONE`, 0 errors.

## Step 6 — Verify LIVE

```bash
bash deploy/verify.sh elite_pos
```
Must print **ALL CHECKS PASSED** (tables tagged, row counts unchanged, Company #1 exists,
no NULL `company_id`, isolation columns present).

## Step 7 — Post-migrate data setup

```bash
C:/xampp/php/php.exe artisan tinker --execute="require 'deploy/post_migrate.php';"
```
This: (a) clears Company #1's `invoice_prefix` to NULL (keeps existing SL_/PR_ formats),
(b) creates the platform **super-admin** user (prompts you to set the password —
edit the file first), (c) sanity-prints counts.

## Step 8 — Exit maintenance mode

```bash
C:/xampp/php/php.exe artisan up
```

## Step 9 — Smoke test live

- [ ] Log in as an existing user → everything looks normal (they are Company #1).
- [ ] Log in as the super-admin → can reach `/super-admin/companies`.
- [ ] Create a test 2nd company via the super-admin panel → it sees an empty POS.
- [ ] Delete that test company when satisfied.

---

## If anything goes wrong
Go straight to **`rollback.md`**. The fastest, safest rollback is restoring the
Step 4 backup. `migrate:rollback` is also available (drops the added columns/table).
