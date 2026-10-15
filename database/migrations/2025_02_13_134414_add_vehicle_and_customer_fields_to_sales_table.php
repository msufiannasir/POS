<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddVehicleAndCustomerFieldsToSalesTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // Check if the columns don't exist before adding them
        if (
            !Schema::hasColumn('sales', 'customer_name') && 
            !Schema::hasColumn('sales', 'customer_phone') && 
            !Schema::hasColumn('sales', 'customer_address') && 
            !Schema::hasColumn('sales', 'engine_no') && 
            !Schema::hasColumn('sales', 'kilometer') && 
            !Schema::hasColumn('sales', 'color') && 
            !Schema::hasColumn('sales', 'chasis_vin')
        ) {
            Schema::table('sales', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                // Add the fields in the specified order
                $table->string('customer_name')->after('client_id')->nullable()->index('customer_name');
                $table->string('customer_phone')->after('customer_name')->nullable()->index('customer_phone');
                $table->string('customer_address')->after('customer_phone')->nullable()->index('customer_address');
                $table->string('engine_no')->after('customer_address')->nullable()->index('engine_no');
                $table->integer('kilometer')->after('engine_no')->nullable()->index('kilometer');
                $table->string('color')->after('kilometer')->nullable()->index('color');
                $table->string('chasis_vin')->after('color')->nullable()->index('chasis_vin');
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('sales', function (Blueprint $table) {
            // Drop columns if they exist
        });
    }
}
