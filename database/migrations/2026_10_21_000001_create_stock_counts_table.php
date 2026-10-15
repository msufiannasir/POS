<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateStockCountsTable extends Migration
{
    /**
     * Physical stock counts: one row per counted product. variance = counted − system
     * (captured at count time). Powers the "stock mismatch" / inventory-gap alert.
     */
    public function up()
    {
        if (Schema::hasTable('stock_counts')) {
            return;
        }

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->nullable();
            $table->integer('warehouse_id');
            $table->integer('product_id');
            $table->integer('product_variant_id')->nullable();
            $table->double('system_qty')->default(0);   // what the system showed at count time
            $table->double('counted_qty')->default(0);   // what the staff physically counted
            $table->double('variance')->default(0);      // counted − system (−missing / +extra)
            $table->text('note')->nullable();
            $table->date('date')->nullable();
            $table->unsignedInteger('company_id')->nullable()->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['company_id', 'created_at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('stock_counts');
    }
}
