<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDescriptionOfEstimateToQuotationDetailsTable extends Migration
{
    /** 
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('quotation_details', 'description_of_estimate')) {
            Schema::table('quotation_details', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->text('description_of_estimate')->nullable()->after('imei_number');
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
        Schema::table('quotation_details', function (Blueprint $table) {
            // Drop the column if it exists
        });
    }
}
