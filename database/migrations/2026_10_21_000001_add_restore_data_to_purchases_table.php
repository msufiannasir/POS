<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddRestoreDataToPurchasesTable extends Migration
{
    /**
     * Snapshot of a purchase's line items, saved at delete time so the purchase can be
     * restored later (purchase_details are hard-deleted, so they must be captured here).
     */
    public function up()
    {
        if (!Schema::hasColumn('purchases', 'restore_data')) {
            Schema::table('purchases', function (Blueprint $table) {
                $table->text('restore_data')->nullable();
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('purchases', 'restore_data')) {
            Schema::table('purchases', function (Blueprint $table) {
                $table->dropColumn('restore_data');
            });
        }
    }
}
