<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDiscountPercentageToSalesTable extends Migration {

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public function up()
	{
		if (!Schema::hasColumn('sales', 'discount_percentage')) {
			Schema::table('sales', function(Blueprint $table)
			{
				$table->decimal('discount_percentage', 5, 2)->nullable()->after('discount');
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
		if (Schema::hasColumn('sales', 'discount_percentage')) {
			Schema::table('sales', function(Blueprint $table)
			{
				$table->dropColumn('discount_percentage');
			});
		}
	}

}
