<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddKeepStockToSaleDetailsTable extends Migration
{
    /**
     * When keep_stock = 1, this sale line did NOT reduce warehouse stock
     * (cashier ticked "don't reduce stock" on the Quick Sale screen).
     * Additive + guarded so it is safe to re-run on any DB.
     */
    public function up()
    {
        Schema::table('sale_details', function (Blueprint $table) {
            if (!Schema::hasColumn('sale_details', 'keep_stock')) {
                $table->boolean('keep_stock')->default(0)->after('discount_method');
            }
        });
    }

    public function down()
    {
        Schema::table('sale_details', function (Blueprint $table) {
            if (Schema::hasColumn('sale_details', 'keep_stock')) {
                $table->dropColumn('keep_stock');
            }
        });
    }
}
