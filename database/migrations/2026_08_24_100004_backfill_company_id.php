<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BackfillCompanyId extends Migration {

	/**
	 * Every table that carries a company_id and should be attributed to the
	 * existing business (Company #1). Includes the 9 pre-existing HR tables so
	 * nothing is left NULL.
	 */
	private $tables = [
		'accounts', 'adjustments', 'adjustment_details', 'brands', 'brand_category',
		'categories', 'clients', 'combined_products', 'count_stock', 'currencies',
		'deposits', 'deposit_categories', 'draft_sales', 'draft_sale_details',
		'ecommerce_clients', 'email_messages', 'employee_accounts', 'employee_experiences',
		'employee_project', 'employee_task', 'expenses', 'expense_categories', 'leave_types',
		'payment_purchases', 'payment_purchase_returns', 'payment_sales', 'payment_sale_returns',
		'payment_with_credit_card', 'payrolls', 'pos_settings', 'products', 'product_variants',
		'product_warehouse', 'providers', 'purchases', 'purchase_details', 'purchase_returns',
		'purchase_return_details', 'quotations', 'quotation_details', 'sales', 'sale_details',
		'sale_returns', 'sale_return_details', 'settings', 'shipments', 'sms_messages',
		'transfers', 'transfer_details', 'transfer_money', 'units', 'warehouses',
		// pre-existing HR tables that already had company_id
		'attendances', 'departments', 'designations', 'employees', 'holidays', 'leaves',
		'office_shifts', 'projects', 'tasks',
		// users belong to the existing business too
		'users',
	];

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public function up()
	{
		// Ensure a "Company #1" exists for all existing data.
		$companyId = DB::table('companies')->min('id');
		if (!$companyId) {
			$companyId = DB::table('companies')->insertGetId([
				'name'       => 'Default Company',
				'slug'       => 'default',
				'is_active'  => 1,
				'created_at' => now(),
				'updated_at' => now(),
			]);
		}

		foreach ($this->tables as $t) {
			if (Schema::hasTable($t) && Schema::hasColumn($t, 'company_id')) {
				DB::table($t)->whereNull('company_id')->update(['company_id' => $companyId]);
			}
		}
	}


	/**
	 * Reverse the migrations.
	 * (Non-destructive: we do NOT null the column back out, since that would be
	 *  indistinguishable from real data. Reversing the schema is handled by the
	 *  add_* migrations' down().)
	 *
	 * @return void
	 */
	public function down()
	{
		// intentionally a no-op
	}

}
