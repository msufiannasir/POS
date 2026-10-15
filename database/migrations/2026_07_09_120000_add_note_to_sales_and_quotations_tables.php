<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddNoteToSalesAndQuotationsTables extends Migration
{
    /**
     * Run the migrations.
     *
     * The create forms show this straight after the customer phone field. It is
     * separate from the existing `notes` column, which those forms relabelled to
     * "Rupees In Words".
     *
     * @return void
     */
    public function up()
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->text('note')->nullable()->after('customer_phone');
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->text('note')->nullable()->after('customer_phone');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('note');
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
}
