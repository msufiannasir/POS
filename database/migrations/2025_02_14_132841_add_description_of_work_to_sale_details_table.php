<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDescriptionOfWorkToSaleDetailsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // Check if the column doesn't exist before adding it
        if (!Schema::hasColumn('sale_details', 'description_of_work')) {
            Schema::table('sale_details', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                // Add description_of_work after quantity
                $table->text('description_of_work')->nullable()->after('quantity');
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
        Schema::table('sale_details', function (Blueprint $table) {
            // Drop the column if it exists
        });
    }
}
