# Elite POS — Multi-Tenancy Cutover Rollback

Two rollback paths. **Option A (restore backup) is the safest and preferred.**

---

## Option A — Restore from backup (preferred, guaranteed)

Use the backup taken in CUTOVER Step 1/Step 4.

```bash
# 1) maintenance mode (if not already)
C:/xampp/php/php.exe artisan down

# 2) restore (this DROPS and recreates the tables from the dump)
MYSQL=/c/xampp/mysql/bin/mysql.exe
"$MYSQL" -u root -e "DROP DATABASE IF EXISTS elite_pos; CREATE DATABASE elite_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
"$MYSQL" -u root elite_pos < deploy/backups/elite_pos_<stamp>.sql

# 3) clear caches + bring back up
C:/xampp/php/php.exe artisan config:clear
C:/xampp/php/php.exe artisan up
```

The DB is now exactly as it was before the cutover. Because the app code is
**safe-by-default** (the tenant scope/middleware no-op when the `company_id`
columns are absent), the app runs normally against the restored single-tenant DB
even with the multi-tenancy code deployed. You do NOT have to revert the code to
roll back the data.

Verify:
```bash
"$MYSQL" -u root -N -e "SELECT COUNT(*) FROM elite_pos.products;"   # back to original
"$MYSQL" -u root -N -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='elite_pos' AND column_name='company_id';"  # back to 9 (HR only)
```

---

## Option B — `migrate:rollback` (schema-only reverse)

Reverses the 6 migrations using their `down()` methods (drops the added columns,
drops `company_domains`). The backfill migration's `down()` is intentionally a
no-op, so this leaves data intact and simply removes the tenant columns.

```bash
C:/xampp/php/php.exe artisan down
C:/xampp/php/php.exe artisan migrate:rollback --step=6 --force
C:/xampp/php/php.exe artisan config:clear
C:/xampp/php/php.exe artisan up
```

Reverses (newest first): `company_domains` table, `settings.invoice_prefix`,
`users.company_id`+`is_super_admin`, backfill (no-op), `company_id` on ~53 tables,
`companies` tenant fields.

**Caveat:** any NEW company created after cutover, and any rows written with a
non-1 `company_id`, become un-scoped once the column is dropped — their data merges
back into the single pool. If any real second tenant was onboarded, prefer Option A
against a fresh backup instead.

---

## When to choose which

| Situation | Rollback |
|-----------|----------|
| Migration failed midway | **A** — restore Step-4 backup |
| App misbehaving post-cutover, no 2nd tenant yet | A or B |
| A real 2nd company was already onboarded | **A** against the latest backup (never B) |
| Just need the columns gone, data fine | B |

## After any rollback
- Confirm `.env` `DB_DATABASE="elite_pos"`.
- `php artisan config:clear`
- Smoke test: log in, view products/sales.
- Investigate the root cause in `test-pos` before re-attempting.
