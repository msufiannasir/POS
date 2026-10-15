<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateCashRegistersTable extends Migration
{
    /**
     * Cash-drawer shifts: one row per open→close session. Powers the
     * "cash mismatch" daily alert (counted vs expected at close).
     */
    public function up()
    {
        if (Schema::hasTable('cash_registers')) {
            return;
        }

        Schema::create('cash_registers', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->integer('warehouse_id')->nullable();
            $table->string('status')->default('open');          // open | closed
            $table->dateTime('opened_at');
            $table->double('opening_cash')->default(0);
            $table->dateTime('closed_at')->nullable();
            $table->double('cash_sales')->nullable();            // cash collected during the shift
            $table->double('expected_cash')->nullable();         // opening + cash_sales
            $table->double('counted_cash')->nullable();          // what the cashier physically counted
            $table->double('variance')->nullable();              // counted - expected (−shortage / +over)
            $table->text('note')->nullable();
            $table->unsignedInteger('company_id')->nullable()->index();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down()
    {
        Schema::dropIfExists('cash_registers');
    }
}
