<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddVehicleAndCustomerFieldsToQuotationsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->string('customer_name')->after('warehouse_id')->nullable()->index();
            $table->string('customer_phone')->after('customer_name')->nullable()->index();
            $table->string('customer_address')->after('customer_phone')->nullable()->index();
            $table->string('make_model')->after('customer_address')->nullable()->index();
            $table->string('reg_no')->after('make_model')->nullable()->index();
            $table->string('chasis_vin')->after('reg_no')->nullable()->index();
            $table->string('color')->after('chasis_vin')->nullable()->index();
            $table->integer('kilometer')->after('color')->nullable()->index();
            $table->string('engine_no')->after('kilometer')->nullable()->index();
            
            
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('quotations', function (Blueprint $table) {
           // Drop columns if they exist
        });
    }
}
