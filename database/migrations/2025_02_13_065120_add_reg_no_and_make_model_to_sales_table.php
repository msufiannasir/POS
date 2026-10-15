<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddRegNoAndMakeModelToSalesTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // Check if the columns don't exist before adding them
        if (!Schema::hasColumn('sales', 'reg_no') && !Schema::hasColumn('sales', 'make_model')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                // Add reg_no and make_model after notes
                $table->string('reg_no')->after('notes')->nullable()->index('reg_no');
                $table->string('make_model')->after('reg_no')->nullable()->index('make_model');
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
