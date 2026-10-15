<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddTenantFieldsToCompaniesTable extends Migration {

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public function up()
	{
		Schema::table('companies', function(Blueprint $table)
		{
			if (!Schema::hasColumn('companies', 'slug'))          $table->string('slug')->nullable()->unique()->after('name');
			if (!Schema::hasColumn('companies', 'is_active'))      $table->boolean('is_active')->default(1)->after('country');
			if (!Schema::hasColumn('companies', 'trial_ends_at'))  $table->timestamp('trial_ends_at')->nullable()->after('is_active');
			if (!Schema::hasColumn('companies', 'plan_id'))        $table->unsignedInteger('plan_id')->nullable()->after('trial_ends_at');
			if (!Schema::hasColumn('companies', 'owner_user_id'))  $table->unsignedInteger('owner_user_id')->nullable()->after('plan_id');
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::table('companies', function(Blueprint $table)
		{
			foreach (['slug','is_active','trial_ends_at','plan_id','owner_user_id'] as $col) {
				if (Schema::hasColumn('companies', $col)) $table->dropColumn($col);
			}
		});
	}

}
