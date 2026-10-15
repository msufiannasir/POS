<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice-number pre-allocation — belt-and-suspenders uniqueness on sales.
 *
 * A UNIQUE (company_id, Ref) index so a reserved/allocated number can never be
 * persisted twice, even under a race. GUARDED: only added when there are no
 * existing duplicate (company_id, Ref) pairs, so it can never fail on legacy data.
 */
class AddUniqueIndexToSalesCompanyRef extends Migration
{
    public function up()
    {
        if ($this->indexExists('sales', 'sales_company_ref_unique')) {
            return;
        }

        $duplicates = DB::table('sales')
            ->select('company_id', 'Ref')
            ->whereNotNull('Ref')
            ->groupBy('company_id', 'Ref')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        if ($duplicates === 0) {
            Schema::table('sales', function (Blueprint $table) {
                $table->unique(['company_id', 'Ref'], 'sales_company_ref_unique');
            });
        }
        // else: leave it off; the reservation-ledger unique index + client_uuid
        // idempotency already prevent offline double-use.
    }

    public function down()
    {
        if ($this->indexExists('sales', 'sales_company_ref_unique')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropUnique('sales_company_ref_unique');
            });
        }
    }

    private function indexExists($table, $index)
    {
        $rows = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$index]);
        return count($rows) > 0;
    }
}
