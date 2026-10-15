<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCompanyFieldsToUsersTable extends Migration {

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public function up()
	{
		Schema::table('users', function(Blueprint $table)
		{
			// nullable — NULL is reserved for the platform super-admin (sees all companies)
			if (!Schema::hasColumn('users', 'company_id'))     $table->unsignedInteger('company_id')->nullable()->index();
			if (!Schema::hasColumn('users', 'is_super_admin')) $table->boolean('is_super_admin')->default(0);
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::table('users', function(Blueprint $table)
		{
			if (Schema::hasColumn('users', 'company_id')) {
				$table->dropIndex('users_company_id_index');
				$table->dropColumn('company_id');
			}
			if (Schema::hasColumn('users', 'is_super_admin')) $table->dropColumn('is_super_admin');
		});
	}

}
