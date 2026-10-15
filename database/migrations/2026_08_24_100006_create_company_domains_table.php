<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateCompanyDomainsTable extends Migration {

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public function up()
	{
		if (Schema::hasTable('company_domains')) return;

		Schema::create('company_domains', function(Blueprint $table)
		{
			$table->engine = 'InnoDB';
			$table->bigIncrements('id');
			$table->unsignedInteger('company_id')->index();
			$table->string('domain')->unique();               // "abx.com" or "abx.eliteposapp.com"
			$table->string('type')->default('custom');        // 'subdomain' | 'custom'
			$table->boolean('is_primary')->default(0);         // which domain to use in generated links/emails
			$table->string('verification_token')->nullable();  // shown to the client to prove ownership
			$table->timestamp('verified_at')->nullable();      // null until DNS check passes
			$table->string('ssl_status')->default('pending');  // 'pending' | 'issued' | 'failed'
			$table->timestamps();
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::dropIfExists('company_domains');
	}

}
