<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCompanyIdToTenantTables extends Migration {

	/**
	 * Tenant-owned tables that need a company_id.
	 * (Excludes: the 9 HR tables that already have company_id, the companies table
	 *  itself, and global/framework tables — migrations, oauth_*, permissions,
	 *  roles, role_user, permission_role, servers, sms_gateway, password_resets,
	 *  user_warehouse pivot.)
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
	];

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public function up()
	{
		foreach ($this->tables as $t) {
			if (Schema::hasTable($t) && !Schema::hasColumn($t, 'company_id')) {
				Schema::table($t, function(Blueprint $table)
				{
					$table->unsignedInteger('company_id')->nullable()->index();
				});
			}
		}
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		foreach ($this->tables as $t) {
			if (Schema::hasTable($t) && Schema::hasColumn($t, 'company_id')) {
				Schema::table($t, function(Blueprint $table) use ($t)
				{
					$table->dropIndex($t . '_company_id_index');
					$table->dropColumn('company_id');
				});
			}
		}
	}

}
