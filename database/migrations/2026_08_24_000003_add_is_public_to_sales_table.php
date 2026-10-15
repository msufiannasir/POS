<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddIsPublicToSalesTable extends Migration {

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public function up()
	{
		if (!Schema::hasColumn('sales', 'is_public')) {
			Schema::table('sales', function(Blueprint $table)
			{
				$table->boolean('is_public')->default(0)->after('shipping_status');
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
		if (Schema::hasColumn('sales', 'is_public')) {
			Schema::table('sales', function(Blueprint $table)
			{
				$table->dropColumn('is_public');
			});
		}
	}

}
