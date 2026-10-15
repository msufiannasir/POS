<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HARD guarantee against duplicate product codes — enforced by the DATABASE, so a duplicate is
 * impossible in EVERY path (online create, offline sync replay, a race between two devices, or any
 * code path that skips the Laravel validator). Until now uniqueness was validator-only, which a
 * race or offline collision could slip past.
 *
 * Scope = PER COMPANY (multi-tenant correct): two tenants may both use code "ABC", but one company
 * can never have "ABC" twice. Confirmed against live data — no per-company duplicates exist.
 *
 * Soft-delete aware: uniqueness applies to ACTIVE rows only, so a DELETED product's code can still
 * be reused (matches the existing Rule::unique(...)->where('deleted_at', null) behaviour). MariaDB
 * treats NULLs in a unique index as distinct, so we build a PERSISTENT generated column that is the
 * "company:code" key for active rows and NULL for soft-deleted rows, then make THAT unique.
 */
class AddUniqueProductCodeIndexes extends Migration
{
    public function up()
    {
        // products: unique active code per company. COALESCE(company_id,0) so the (rare) NULL-company
        // rows are still guarded together rather than escaping the constraint entirely.
        if (Schema::hasTable('products') && !Schema::hasColumn('products', 'code_active')) {
            DB::statement(
                "ALTER TABLE products ADD COLUMN code_active VARCHAR(255) " .
                "AS (IF(deleted_at IS NULL, CONCAT(COALESCE(company_id,0), ':', code), NULL)) PERSISTENT"
            );
            DB::statement("ALTER TABLE products ADD UNIQUE INDEX products_active_code_uq (code_active)");
        }

        // product_variants: unique active variant code (matches the validator's global variant-code
        // rule; variants carry no company_id column here).
        if (Schema::hasTable('product_variants') && !Schema::hasColumn('product_variants', 'code_active')) {
            DB::statement(
                "ALTER TABLE product_variants ADD COLUMN code_active VARCHAR(255) " .
                "AS (IF(deleted_at IS NULL, code, NULL)) PERSISTENT"
            );
            DB::statement("ALTER TABLE product_variants ADD UNIQUE INDEX pv_active_code_uq (code_active)");
        }
    }

    public function down()
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'code_active')) {
            DB::statement("ALTER TABLE products DROP INDEX products_active_code_uq");
            DB::statement("ALTER TABLE products DROP COLUMN code_active");
        }
        if (Schema::hasTable('product_variants') && Schema::hasColumn('product_variants', 'code_active')) {
            DB::statement("ALTER TABLE product_variants DROP INDEX pv_active_code_uq");
            DB::statement("ALTER TABLE product_variants DROP COLUMN code_active");
        }
    }
}
