<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Composite indexes for the heavy per-company sales filters.
 *
 * The sales list/report queries always scope by company_id and then filter on
 * date, statut, or payment_statut. These composite indexes let MySQL satisfy
 * those lookups without a full-table scan. GUARDED via indexExists() so the
 * migration is safe to re-run and won't fail if an index is already present.
 */
return new class extends Migration
{
    public function up()
    {
        if (!$this->indexExists('sales', 'sales_company_date_idx')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->index(['company_id', 'date'], 'sales_company_date_idx');
            });
        }

        if (!$this->indexExists('sales', 'sales_company_statut_idx')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->index(['company_id', 'statut'], 'sales_company_statut_idx');
            });
        }

        if (!$this->indexExists('sales', 'sales_company_paystatut_idx')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->index(['company_id', 'payment_statut'], 'sales_company_paystatut_idx');
            });
        }
    }

    public function down()
    {
        if ($this->indexExists('sales', 'sales_company_date_idx')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropIndex('sales_company_date_idx');
            });
        }

        if ($this->indexExists('sales', 'sales_company_statut_idx')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropIndex('sales_company_statut_idx');
            });
        }

        if ($this->indexExists('sales', 'sales_company_paystatut_idx')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropIndex('sales_company_paystatut_idx');
            });
        }
    }

    private function indexExists($table, $index)
    {
        $rows = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$index]);
        return count($rows) > 0;
    }
};
