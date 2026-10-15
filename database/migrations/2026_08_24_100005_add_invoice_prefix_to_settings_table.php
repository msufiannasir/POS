<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddInvoicePrefixToSettingsTable extends Migration {

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public function up()
	{
		Schema::table('settings', function(Blueprint $table)
		{
			if (!Schema::hasColumn('settings', 'invoice_prefix')) {
				$table->string('invoice_prefix', 20)->nullable()->after('logo');
			}
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::table('settings', function(Blueprint $table)
		{
			if (Schema::hasColumn('settings', 'invoice_prefix')) $table->dropColumn('invoice_prefix');
		});
	}

}
