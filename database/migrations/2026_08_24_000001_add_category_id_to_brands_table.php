<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCategoryIdToBrandsTable extends Migration {

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public function up()
	{
		if (!Schema::hasColumn('brands', 'category_id')) {
			Schema::table('brands', function(Blueprint $table)
			{
				$table->integer('category_id')->nullable()->after('description');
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
		if (Schema::hasColumn('brands', 'category_id')) {
			Schema::table('brands', function(Blueprint $table)
			{
				$table->dropColumn('category_id');
			});
		}
	}

}
