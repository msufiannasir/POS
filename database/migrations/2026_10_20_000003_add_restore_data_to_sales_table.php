<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddRestoreDataToSalesTable extends Migration
{
    /**
     * Snapshot of a sale's line items, saved at delete time so the sale can be
     * restored later (sale_details are hard-deleted, so they must be captured here).
     */
    public function up()
    {
        if (!Schema::hasColumn('sales', 'restore_data')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->text('restore_data')->nullable();
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('sales', 'restore_data')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('restore_data');
            });
        }
    }
}
