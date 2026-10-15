<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-company feature access control.
 *
 * A row here means the feature is DISABLED for that company. Absence of a row =
 * enabled. So existing companies keep ALL features by default (no backfill),
 * and toggling a feature OFF simply inserts a row.
 */
class CreateCompanyFeaturesTable extends Migration {

	public function up()
	{
		if (Schema::hasTable('company_features')) return;

		Schema::create('company_features', function(Blueprint $table)
		{
			$table->engine = 'InnoDB';
			$table->bigIncrements('id');
			$table->unsignedInteger('company_id')->index();
			$table->string('feature', 60);          // e.g. 'products', 'sales', 'reports'
			$table->timestamps();
			$table->unique(['company_id', 'feature']);   // one disabled row per company/feature
		});
	}

	public function down()
	{
		Schema::dropIfExists('company_features');
	}

}
