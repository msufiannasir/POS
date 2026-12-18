<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
 */

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});

//--------------------------- Reset Password  ---------------------------

Route::group([
    'prefix' => 'password',
    // SECURITY: throttle password-reset requests (anti-enumeration / mail-bomb).
    'middleware' => 'throttle:6,1',
], function () {
    Route::post('create', 'PasswordResetController@create');
    Route::post('reset', 'PasswordResetController@reset');
});


// SECURITY: rate-limit login to stop password brute-forcing (5 attempts/min/IP).
Route::post('getAccessToken', 'AuthController@getAccessToken')->middleware('throttle:5,1');
// Connectivity heartbeat — PUBLIC (no auth, so no 401 spam) and DB-aware: 200 only when
// the database is reachable, so the app treats a DB outage as OFFLINE.
Route::get('ping', 'PosController@ping');
// Offline SPOOL — PUBLIC and DB-independent. Catches a completed sale/purchase when the
// server is up but MySQL is down; trust comes from an APP_KEY-signed ticket, not the DB.
Route::post('pos/offline_spool', 'PosController@offline_spool');

// Customer self-scan price-check (plan: "see your bill"). PUBLIC + READ-ONLY: a shopper has no
// account — trust is the shop's own QR token (?t=). Returns a product's name + retail price +
// in/out of stock only (never cost, stock qty, or any customer/sales data). Throttled to blunt
// catalogue scraping; the controller also checks the `customer_pricecheck` feature per shop.
Route::middleware('throttle:60,1')->group(function () {
    Route::get('shop/price-session', 'ShopPriceController@session');
    Route::get('shop/price',         'ShopPriceController@price');
});

// Mobile companion pairing (plan Phase 2). PUBLIC: the phone isn't authenticated yet — trust is
// the one-time, expiring pairing token in the QR. Throttled to blunt token-guessing. mobile_lan
// restricts it to the LAN on a desktop install (inert on cloud).
Route::post('mobile/pair', 'MobilePairController@pair')->middleware(['throttle:10,1', 'mobile_lan']);
// Bearer: the phone confirms/heartbeats which shop it's paired to.
Route::middleware(['auth:api', 'mobile_lan'])->get('mobile/me', 'MobilePairController@me');

// Shop-facing "Connect a phone" (plan Phase 3.2): any authenticated shop user generates a pairing
// QR for their OWN shop (works on a desktop install, which has no super-admin panel), and manages
// the paired phones. NOT the confined phone token — these are the shop owner's own session/token.
Route::middleware('auth:api')->group(function () {
    Route::post('my/pairing-token',                 'MobilePairController@myPairingToken');
    Route::get('my/mobile-devices',                 'MobilePairController@myDevices');
    Route::post('my/mobile-devices/{deviceId}/revoke', 'MobilePairController@myRevoke');
    Route::post('my/mobile-devices/{deviceId}/delete', 'MobilePairController@myDeleteDevice');
    // Mobile Activity monitor (gated by the mobile_monitor feature).
    Route::get('my/mobile-activity', 'MobilePairController@myActivity');

    // Customer price-check QR (plan: "see your bill"): any shop user views/prints their shop's QR;
    // only the super-admin may REGENERATE it (rotating the token invalidates the old printed QR).
    Route::get('my/shop-qr',  'ShopQrController@show');
    Route::post('my/shop-qr/regenerate', 'ShopQrController@regenerate')->middleware('super_admin');
    // Customer scan log (what customers checked on /cp): summary + top products + missing + feed.
    Route::get('my/customer-scans', 'ShopQrController@activity');
});

// Standalone mobile checkout (plan Phase 4): the phone resolves scanned codes and rings up a
// simple sale on its own, reusing the POS sale pipeline server-side.
Route::middleware(['auth:api', 'mobile_lan'])->group(function () {
    Route::get('mobile/resolve',   'MobilePosController@resolve');
    Route::post('mobile/checkout', 'MobilePosController@checkout');
    Route::get('mobile/sale-status/{id}', 'MobilePosController@saleStatus');   // phone polls approval outcome
    // Mobile product capture: add products to the catalogue by scanning on the phone.
    Route::get('mobile/product/refdata', 'MobilePosController@productRefdata');
    Route::get('mobile/product/lookup',  'MobilePosController@lookupProduct');
    Route::post('mobile/product/create', 'MobilePosController@createProduct');
});

// Live scan channel (plan Phase 3). The till (Quick Sale, web session) heartbeats + pulls; the
// phone (pairing Bearer token) pushes scans + checks status. All company-scoped by the user.
Route::middleware(['auth:api', 'mobile_lan'])->group(function () {
    Route::post('scan/session', 'ScanController@session');
    Route::get('scan/pull',     'ScanController@pull');
    Route::post('scan/push',    'ScanController@push');
    Route::get('scan/status',   'ScanController@status');
    Route::get('scan/pending-count', 'ScanController@pendingCount');   // app-shell "N scanned — open till" badge
    // Payment-proof photo: phone pushes a photo, the open till pulls + attaches it to its bill.
    Route::post('mobile/proof', 'MobilePosController@pushProof');            // one simple POST → saved in DB
    Route::get('scan/proof-pull', 'ScanController@proofPull');
    // Scan Bill: phone photographs a bill → AI reads it (bill-scan) → phone picks a destination and
    // pushes the items (bill-push); the matching web page pulls the pending bill (bill-pull).
    Route::post('mobile/bill-scan', 'MobilePosController@billScan');         // phone → AI extract, returns items
    Route::post('mobile/bill-push', 'MobilePosController@billPush');         // phone → store items for a target
    Route::get('bill-pull',         'ScanController@billPull');              // till → pull pending bill for a target
});
Route::middleware(['auth:api', 'Is_Active'])->group(function () {

    Route::get("dashboard_data", "DashboardController@dashboard_data");

    //-------------------------- Subscription (My Plan) --------------------------
    // The shop views its current plan + the other plans, and requests a change (recorded + emailed
    // to Techsols). Does NOT change the plan — only the super-admin applies a change.
    Route::get('subscription/plans',    'SubscriptionController@plans');
    Route::post('subscription/request', 'SubscriptionController@requestChange');
    
    Route::get('/retrieve-customer', 'StripeController@retrieveCustomer');
    Route::post('/update-customer-stripe', 'StripeController@updateCustomer');
    
    //-------------------------- Clear Cache ---------------------------

    Route::get("clear_cache", "SettingsController@Clear_Cache");

    //-------------------------- Reports ---------------------------

    Route::get("report/client", "ReportController@Client_Report");
    Route::get("report/client/{id}", "ReportController@Client_Report_detail");
    Route::get("report/client_sales", "ReportController@Sales_Client");
    Route::get("report/client_payments", "ReportController@Payments_Client");
    Route::get("report/client_quotations", "ReportController@Quotations_Client");
    Route::get("report/client_returns", "ReportController@Returns_Client");
    Route::get("report/provider", "ReportController@Providers_Report");
    Route::get("report/provider/{id}", "ReportController@Provider_Report_detail");
    Route::get("report/provider_purchases", "ReportController@Purchases_Provider");
    Route::get("report/provider_payments", "ReportController@Payments_Provider");
    Route::get("report/provider_returns", "ReportController@Returns_Provider");
    Route::get("report/sales", "ReportController@Report_Sales");
    Route::get("report/purchases", "ReportController@Report_Purchases");
    Route::get("report/get_last_sales", "ReportController@Get_last_Sales");
    // [removed dead route: method not implemented] Route::get("report/stock_alert", "ReportController@Products_Alert");
    // [removed dead route: method not implemented] Route::get("report/payment_chart", "ReportController@Payment_chart");
    Route::get("report/warehouse_report", "ReportController@Warehouse_Report");
    Route::get("report/sales_warehouse", "ReportController@Sales_Warehouse");
    Route::get("report/quotations_warehouse", "ReportController@Quotations_Warehouse");
    Route::get("report/returns_sale_warehouse", "ReportController@Returns_Sale_Warehouse");
    Route::get("report/returns_purchase_warehouse", "ReportController@Returns_Purchase_Warehouse");
    Route::get("report/expenses_warehouse", "ReportController@Expenses_Warehouse");
    Route::get("report/warhouse_count_stock", "ReportController@Warhouse_Count_Stock");
    // [removed dead route: method not implemented] Route::get("report/report_today", "ReportController@report_today");
    Route::get("report/count_quantity_alert", "ReportController@count_quantity_alert");
    Route::get("report/profit_and_loss", "ReportController@ProfitAndLoss");
    // Removed: dead route — ReportController@report_dashboard was never implemented (500 if hit; unused by the SPA).
    Route::get("report/top_products", "ReportController@report_top_products");
    Route::get("report/top_customers", "ReportController@report_top_customers");
    Route::get("report/product_report", "ReportController@product_report");
    Route::get("report/sale_products_details", "ReportController@sale_products_details");
    Route::get("report/product_sales_report", "ReportController@product_sales_report");
    Route::get("report/product_purchases_report", "ReportController@product_purchases_report");

    Route::get("report/users", "ReportController@users_Report");
    Route::get("report/stock", "ReportController@stock_Report");
    Route::get("report/get_sales_by_user", "ReportController@get_sales_by_user");
    Route::get("report/get_quotations_by_user", "ReportController@get_quotations_by_user");
    Route::get("report/get_sales_return_by_user", "ReportController@get_sales_return_by_user");
    Route::get("report/get_purchases_by_user", "ReportController@get_purchases_by_user");
    Route::get("report/get_purchase_return_by_user", "ReportController@get_purchase_return_by_user");
    Route::get("report/get_transfer_by_user", "ReportController@get_transfer_by_user");
    Route::get("report/get_adjustment_by_user", "ReportController@get_adjustment_by_user");

    Route::get("report/get_sales_by_product", "ReportController@get_sales_by_product");
    Route::get("report/get_quotations_by_product", "ReportController@get_quotations_by_product");

    Route::get("report/get_sales_return_by_product", "ReportController@get_sales_return_by_product");
    Route::get("report/get_purchases_by_product", "ReportController@get_purchases_by_product");
    Route::get("report/get_purchase_return_by_product", "ReportController@get_purchase_return_by_product");
    Route::get("report/get_transfer_by_product", "ReportController@get_transfer_by_product");
    Route::get("report/get_adjustment_by_product", "ReportController@get_adjustment_by_product");
    Route::get("report/stock_card_init", "ReportController@stock_card_init");
    Route::get("report/stock_card", "ReportController@stock_card");
    Route::get("report/client_pdf/{id}", "ReportController@download_report_client_pdf");
    Route::get("report/provider_pdf/{id}", "ReportController@download_report_provider_pdf");

    Route::get("report/inventory_valuation_summary", "ReportController@inventory_valuation_summary");
    Route::get("report/expenses_report", "ReportController@expenses_report");
    Route::get("report/deposits_report", "ReportController@deposits_report");

    //------------------------------Employee------------------------------------\\

    Route::resource('employees', 'hrm\EmployeesController');
    // [removed dead route: method not implemented] Route::post('employees/import/csv', 'hrm\EmployeesController@import_employees');
    Route::post('employees/delete/by_selection', 'hrm\EmployeesController@delete_by_selection');
    Route::get("get_employees_by_department", "hrm\EmployeesController@Get_employees_by_department");
    Route::put("update_social_profile/{id}", "hrm\EmployeesController@update_social_profile");
    Route::get("get_experiences_by_employee", "hrm\EmployeesController@get_experiences_by_employee");
    Route::get("get_accounts_by_employee", "hrm\EmployeesController@get_accounts_by_employee");
    Route::get("Get_employees_by_company", "hrm\EmployeesController@Get_employees_by_company");

    //------------------------------- Employee Experience ----------------\\
    //--------------------------------------------------------------------\\
    
    Route::resource('work_experience', 'hrm\EmployeeExperienceController')->only(['index','store','show','update','destroy']);


    //------------------------------- Employee Accounts bank ----------------\\
    //--------------------------------------------------------------------\\
    
    Route::resource('employee_account', 'hrm\EmployeeAccountController')->only(['index','store','show','update','destroy']);


     //------------------------------- company --------------------------\\
    //--------------------------------------------------------------------\\
    Route::resource('company', 'hrm\CompanyController')->only(['index','store','show','update','destroy']);
    Route::get("get_all_company", "hrm\CompanyController@Get_all_Company");
    Route::post("company/delete/by_selection", "hrm\CompanyController@delete_by_selection");


     //------------------------------- departments --------------------------\\
    //--------------------------------------------------------------------\\
    Route::resource('departments', 'hrm\DepartmentsController');
    Route::get("get_all_departments", "hrm\DepartmentsController@Get_all_Departments");
    // Fixed: pointed at the real method (was hrm\DepartmentsController@Get_departments_by_company, which doesn't exist → 500). The SPA uses /core/get_departments_by_company, but this duplicate is now also valid.
    Route::get("get_departments_by_company", "hrm\CoreController@Get_departments_by_company")->name('Get_departments_by_company');
    Route::post("departments/delete/by_selection", "hrm\DepartmentsController@delete_by_selection");

    //------------------------------- designations --------------------------\\
    //--------------------------------------------------------------------\\
    Route::resource('designations', 'hrm\DesignationsController');
    Route::get("get_designations_by_department", "hrm\DesignationsController@Get_designations_by_department");
    Route::post("designations/delete/by_selection", "hrm\DesignationsController@delete_by_selection");

    //------------------------------- office_shift ------------------\\
    //----------------------------------------------------------------\\

    Route::resource('office_shift', 'hrm\OfficeShiftController');
    Route::post("office_shift/delete/by_selection", "hrm\OfficeShiftController@delete_by_selection");

    //------------------------------- Attendances ------------------------\\
    //--------------------------------------------------------------------\\
    Route::resource('attendances', 'hrm\AttendancesController');
    // [removed dead route: method not implemented] Route::get("daily_attendance", "hrm\AttendancesController@daily_attendance")->name('daily_attendance');
    // Disabled: references hrm\EmployeeSessionController@attendance_by_employee, which does not exist anywhere in the codebase (dead route, always non-functional). Broke `route:list`.
    // Route::post('attendance_by_employee/{id}', 'hrm\EmployeeSessionController@attendance_by_employee')->name('attendance_by_employee.post');
    Route::post("attendances/delete/by_selection", "hrm\AttendancesController@delete_by_selection");


    
    //------------------------------- Request leave  -----------------------\\
    //----------------------------------------------------------------\\

    Route::resource('leave', 'hrm\LeaveController');
    Route::resource('leave_type', 'hrm\LeaveTypeController')->only(['index','store','show','update','destroy']);
    Route::post("leave/delete/by_selection", "hrm\LeaveController@delete_by_selection");
    Route::post("leave_type/delete/by_selection", "hrm\LeaveTypeController@delete_by_selection");


     //------------------------------- holiday ----------------------\\
    //----------------------------------------------------------------\\

    Route::resource('holiday', 'hrm\HolidayController');
    Route::post("holiday/delete/by_selection", "hrm\HolidayController@delete_by_selection");

      //------------------------------- payroll ----------------------\\
    //----------------------------------------------------------------\\

    Route::resource('payroll', 'hrm\PayrollController');

    //------------------------------- core --------------------------\\
    //--------------------------------------------------------------------\\

    Route::prefix('core')->group(function () {

       Route::get("get_departments_by_company", "hrm\CoreController@Get_departments_by_company");
       Route::get("get_designations_by_department", "hrm\CoreController@Get_designations_by_department");
       Route::get("get_office_shift_by_company", "hrm\CoreController@Get_office_shift_by_company");
       Route::get("get_employees_by_company", "hrm\CoreController@Get_employees_by_company");

    });


    //------------------------------- CLIENTS --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('clients', 'ClientController')->only(['index','store','show','update','destroy']);
    Route::post('clients/import/csv', 'ClientController@import_clients');
    Route::get('get_clients_without_paginate', 'ClientController@Get_Clients_Without_Paginate');
    Route::post('clients/delete/by_selection', 'ClientController@delete_by_selection');
    Route::get('clients_pending_dues', 'ClientController@pending_dues');
    Route::get('clients_pending_sales/{id}', 'ClientController@pending_sales');
    Route::post('clients_pay_due', 'ClientController@clients_pay_due');
    Route::post('clients_pay_return_due', 'ClientController@pay_sale_return_due');
    Route::get('get_client_store_data/{id}', 'ClientController@get_client_store_data');


    
    //------------------------------- CLIENTS Ecommerce--------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('clients_without_ecommerce', 'ClientsEcommerceController')->only(['index','store','show','update','destroy']);

    //------------------------------- Providers --------------------------\\
    //--------------------------------------------------------------------\\

    Route::resource('providers', 'ProvidersController')->only(['index','store','show','update','destroy']);
    Route::post('providers/import/csv', 'ProvidersController@import_providers');
    Route::post('providers/delete/by_selection', 'ProvidersController@delete_by_selection');
    Route::get('providers_pending_dues', 'ProvidersController@pending_dues');

    // Shop Audit — gather current metrics, save/list/view/delete saved audits. prepare BEFORE {id}.
    Route::get('shop_audit', 'ShopAuditController@index');
    Route::get('shop_audit/prepare', 'ShopAuditController@prepare');
    Route::post('shop_audit', 'ShopAuditController@store');
    Route::get('shop_audit/{id}', 'ShopAuditController@show');
    Route::delete('shop_audit/{id}', 'ShopAuditController@destroy');
    Route::post('pay_supplier_due', 'ProvidersController@pay_supplier_due');
    Route::post('pay_purchase_return_due', 'ProvidersController@pay_purchase_return_due');

    //---------------------- POS (point of sales) ----------------------\\
    //------------------------------------------------------------------\\

    Route::post('pos/create_pos', 'PosController@CreatePOS');
    // Unified Return & Exchange: return items + sell replacement/additional items + settle the net,
    // all in one atomic action. Gated by the 'exchange' feature (config/features.php paths).
    Route::post('pos/exchange', 'ExchangeController@store');
    Route::get('pos/get_products_pos', 'PosController@GetProductsByParametre');
    Route::get('pos/data_create_pos', 'PosController@GetELementPos');
    // Offline mode (Phase 1): idempotent batch sync of offline sales + tenant snapshot
    Route::post('pos/offline_sync', 'PosController@sync_offline_sales');
    Route::get('pos/offline_bootstrap', 'PosController@offline_bootstrap');
    // Offline invoice-number pre-allocation: reserve a block of real numbers for a device
    Route::post('pos/reserve_invoice_numbers', 'PosController@reserve_invoice_numbers');
    // Offline spool ticket: mint an APP_KEY-signed {company,user} token while online so the
    // device can post to the PUBLIC /pos/offline_spool safety net when the DB is down.
    Route::get('pos/offline_ticket', 'PosController@offline_ticket');
    // Offline stock-in: idempotent batch sync of offline purchases
    Route::post('pos/offline_sync_purchases', 'PurchasesController@sync_offline_purchases');
    // Generic offline replay: one endpoint for ALL offline transaction types (returns,
    // quotations, adjustments, transfers, expenses, deposits, payments). Idempotent via
    // offline_op_log; dispatches each op to its existing store() (see OfflineEntities).
    Route::post('offline/sync_ops', 'OfflineSyncController@sync_ops');

    // Desktop sync status + manual "Sync now" (role=cloud => zeros, UI hides the widget).
    Route::get('sync/status', 'SyncController@status');
    Route::post('sync/push_now', 'SyncController@pushNow');
    // Cloud serves a desktop install its company's master data (catalog/clients/etc.).
    Route::get('sync/pull', 'SyncController@pull');
    // Full offline READ snapshot: the whole tenant's operational data as one JSON payload,
    // cached on the device so every list/report screen can be shown while offline.
    Route::get('offline/full_snapshot', 'OfflineSnapshotController@full_snapshot');

    // Per-device license activation + periodic status check (desktop calls these with its sync
    // token; the cloud binds one key to one machine and reports blocked status).
    Route::post('license/activate', 'LicenseController@activate');
    Route::post('license/check',    'LicenseController@check');
    // Install-time precheck (Inno installer calls this BEFORE copying files to block a bad/offline key).
    Route::post('license/precheck', 'LicenseController@precheck');
    // Desktop-local: the shop's own SPA submits its activation key here (local server → cloud).
    Route::post('license/desktop-activate', 'LicenseController@desktopActivate');
    Route::get('license/desktop-status',    'LicenseController@desktopStatus');

    //----------------------Draft -------------------------------------\\
    //------------------------------------------------------------------\\
    Route::post('pos/create_draft', 'PosController@CreateDraft');
    Route::get('get_draft_sales', 'PosController@get_draft_sales');
    Route::delete('remove_draft_sale/{id}', 'PosController@remove_draft_sale');
    Route::get('pos/data_draft_convert_sale/{id}', 'PosController@data_draft_convert_sale');
    Route::post('pos/submit_sale_from_draft', 'PosController@submit_sale_from_draft');


       //------------------------------- Project -----------------------\\
            //----------------------------------------------------------------\\

            Route::resource('projects', 'ProjectController');

            // [removed dead route: method not implemented] Route::post("projects/delete/by_selection", "ProjectController@delete_by_selection");
            // [removed dead route: method not implemented] Route::post("project_discussions", "ProjectController@Create_project_discussions");
            // [removed dead route: method not implemented] Route::delete("project_discussions/{id}", "ProjectController@destroy_project_discussion");

            // [removed dead route: method not implemented] Route::post("project_issues", "ProjectController@Create_project_issues");
            // [removed dead route: method not implemented] Route::put("project_issues/{id}", "ProjectController@Update_project_issues");
            // [removed dead route: method not implemented] Route::delete("project_issues/{id}", "ProjectController@destroy_project_issues");

            // [removed dead route: method not implemented] Route::post("project_documents", "ProjectController@Create_project_documents");
            // [removed dead route: method not implemented] Route::delete("project_documents/{id}", "ProjectController@destroy_project_documents");

            //------------------------------- Task -----------------------\\
            //----------------------------------------------------------------\\

            Route::resource('tasks', 'TaskController');
            // [removed dead route: method not implemented] Route::put("update_task_status/{id}", "TaskController@update_task_status");

            // [removed dead route: method not implemented] Route::post("tasks/delete/by_selection", "TaskController@delete_by_selection");
            // [removed dead route: method not implemented] Route::get("tasks_kanban", "TaskController@tasks_kanban")->name('tasks_kanban');
            // [removed dead route: method not implemented] Route::post("task_change_status", "TaskController@task_change_status")->name('task_change_status');

            // [removed dead route: method not implemented] Route::post("task_discussions", "TaskController@Create_task_discussions");
            // [removed dead route: method not implemented] Route::delete("task_discussions/{id}", "TaskController@destroy_task_discussion");

            // [removed dead route: method not implemented] Route::post("task_documents", "TaskController@Create_task_documents");
            // [removed dead route: method not implemented] Route::delete("task_documents/{id}", "TaskController@destroy_task_documents");

            

    //------------------------------- PRODUCTS --------------------------\\
    //------------------------------------------------------------------\\

    // Recycle bin — MUST be before the resource route so "deleted" isn't read as an {id}.
    Route::get('products/deleted', 'ProductsController@deleted');
    Route::post('products/{id}/restore', 'ProductsController@restore');
    // Full product export → .xlsx (all fields + custom attributes). MUST be before the resource
    // route, else GET products/export is read as products/{product} show with id "export".
    Route::get('products/export', 'ProductsController@export_products');
    Route::resource('products', 'ProductsController');
    Route::post('products/import/csv', 'ProductsController@import_products');
    // Bulk Product Import wizard (CSV/Excel, create/update/upsert, variants, stock).
    Route::post('products/import/upload', 'ProductsController@import_upload');
    Route::post('products/import/preview', 'ProductsController@import_preview');
    Route::post('products/import/commit', 'ProductsController@import_commit');
    Route::post('products/grid/bulk', 'ProductsController@grid_bulk');   // Excel-like grid: array of rows → engine
    Route::get('products/grid/search', 'ProductsController@grid_search'); // grid: load existing products (search/type)
    Route::post('products/prices/preview', 'ProductsController@prices_preview');   // bulk price update: file → old-vs-new
    Route::post('products/prices/apply', 'ProductsController@prices_apply');       // bulk price update: apply matched rows
    Route::get('product-attributes', 'ProductsController@attr_list');   // custom spec attributes: shop's attribute names
    Route::post('product-attributes', 'ProductsController@attr_save');  // custom spec attributes: save the name list
    Route::get('products/import/{id}/errors', 'ProductsController@import_errors_csv');
    Route::get('get_Products_by_warehouse/{id}', 'ProductsController@Products_by_Warehouse');
    Route::get('get_product_detail/{id}', 'ProductsController@Get_Products_Details');
    Route::get('get_products_stock_alerts', 'ProductsController@Products_Alert');
    Route::get('barcode_create_page', 'ProductsController@Get_element_barcode');
    Route::post('products/delete/by_selection', 'ProductsController@delete_by_selection');
    Route::post('products/add_stock', 'ProductsController@add_stock');
    Route::post('products/set_stock', 'ProductsController@set_stock');
    Route::post('products/set_wholesale', 'ProductsController@set_wholesale');
    Route::post('products/quick_update/{id}', 'ProductsController@quick_update');
    Route::get('show_product_data/{id}/{variant_id}', 'ProductsController@show_product_data');
    Route::get('get_products_materiels', 'ProductsController@get_products_materiels')->name('get_products_materiels');


     //---- count stock ----------
     Route::get('count_stock', 'ProductsController@count_stock_list');
     Route::post('store_count_stock', 'ProductsController@store_count_stock');


    //------------------------------- Category --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('categories', 'CategorieController')->only(['index','store','show','update','destroy']);
    Route::post('categories/delete/by_selection', 'CategorieController@delete_by_selection');

    //------------------------------- Units --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('units', 'UnitsController')->only(['index','store','update','destroy']);
    Route::get('get_sub_units_by_base', 'UnitsController@Get_Units_SubBase');
    Route::get('get_units', 'UnitsController@Get_sales_units');

    //------------------------------- Brands--------------------------\\
    //------------------------------------------------------------------\\
    Route::resource('brands', 'BrandsController')->only(['index','store','show','update','destroy','create']);
    Route::post('brands/delete/by_selection', 'BrandsController@delete_by_selection');

    //------------------------------- Currencies --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('currencies', 'CurrencyController')->only(['index','store','show','update','destroy']);
    Route::post('currencies/delete/by_selection', 'CurrencyController@delete_by_selection');


    //------------------------------- WAREHOUSES --------------------------\\

    Route::resource('warehouses', 'WarehouseController')->only(['index','store','show','update','destroy']);
    Route::post('warehouses/delete/by_selection', 'WarehouseController@delete_by_selection');

    //------------------------------- PURCHASES --------------------------\\
    //------------------------------------------------------------------\\

    // Recycle bin — MUST be before the resource route so "deleted" isn't read as an {id}.
    Route::get('purchases/deleted', 'PurchasesController@deleted');
    Route::post('purchases/{id}/restore', 'PurchasesController@restore');

    Route::resource('purchases', 'PurchasesController');
    Route::get('get_payments_by_purchase/{id}', 'PurchasesController@Get_Payments');
    Route::post('purchase_send_email', 'PurchasesController@Send_Email');
    Route::post('purchase_send_sms', 'PurchasesController@Send_SMS');
    Route::post('purchases_delete_by_selection', 'PurchasesController@delete_by_selection');
    Route::get('get_Products_by_purchase/{id}', 'PurchasesController@get_Products_by_purchase');
    Route::post('purchase_send_whatsapp', 'PurchasesController@purchase_send_whatsapp');

    
    Route::get('get_import_purchases', 'PurchasesController@get_import_purchases');
    Route::post('store_import_purchases', 'PurchasesController@store_import_purchases');
    //------------------------------- Payments  Purchases --------------------------\\
    //------------------------------------------------------------------------------\\

    Route::resource('payment_purchase', 'PaymentPurchasesController')->only(['index','store','show','update','destroy']);
    Route::get('payment_purchase_get_number', 'PaymentPurchasesController@getNumberOrder');
    Route::post('payment_purchase_send_email', 'PaymentPurchasesController@SendEmail');
    Route::post('payment_purchase_send_sms', 'PaymentPurchasesController@Send_SMS');

    //-------------------------------  Daily Alerts (plane1) -----------\\
    //------------------------------------------------------------------\\

    Route::get('alerts/daily', 'AlertsController@daily');
    Route::get('alerts/stock-changes-count', 'AlertsController@stockChangesCount'); // bell badge: staff stock edits

    //-------------------------------  Cash Register (plane1) ----------\\
    Route::get('cash_register/current', 'CashRegisterController@current');
    Route::post('cash_register/open', 'CashRegisterController@open');
    Route::post('cash_register/close', 'CashRegisterController@close');
    Route::get('cash_register/history', 'CashRegisterController@index');

    //-------------------------------  Activity Log (plane1) -----------\\
    Route::get('activity_logs', 'ActivityLogController@index');

    //-------------------------------  Reorder suggestions (plane1) ----\\
    Route::get('reorder/suggestions', 'ReorderController@suggestions');
    Route::post('reorder/create_purchase', 'ReorderController@createPurchase');

    //-------------------------------  Stock count / mismatch (plane1) -\\
    Route::get('stock_count', 'StockCountController@index');
    Route::post('stock_count', 'StockCountController@store');

    //-------------------------------  Owner feature access ------------\\
    Route::get('my/features', 'MyFeatureController@features');
    Route::put('my/features', 'MyFeatureController@saveFeatures');

    //-------------------------------  Sales --------------------------\\
    //------------------------------------------------------------------\\

    // Credit (udhaar) history + proof images (credit sales + credit purchases).
    Route::get('credit/sales_history', 'CreditController@sales_history');
    Route::get('credit/purchases_history', 'CreditController@purchases_history');
    Route::post('credit/attachments', 'CreditController@upload');
    Route::post('credit/generate_invoice', 'CreditController@generate_invoice');
    Route::post('credit/generate_receipt', 'CreditController@generate_receipt');
    Route::post('credit/whatsapp', 'CreditController@whatsapp');
    Route::get('credit/attachments/{type}/{id}', 'CreditController@attachments');
    Route::delete('credit/attachments/{id}', 'CreditController@delete_attachment');

    // AI Bill Scanner — read a photographed bill/receipt and return structured line
    // items (no DB write). Gated per shop by the 'bill_scanner' feature flag.
    Route::post('bill_scanner/extract', 'BillScannerController@extract');
    // AI Voice Assistant (Phase 1, read-only) — transcribed voice → structured action → search/read.
    // Gated per shop by the 'voice_assistant' feature flag.
    Route::post('ai_assistant/command', 'AiAssistantController@command');
    // Keep-the-bill record-keeping: link a scanned bill to its saved record, list a record's
    // bills, and stream a kept bill file (auth + company-scoped = authorized users only).
    Route::post('bill_scanner/link', 'BillScannerController@link');
    Route::get('bill_scanner/for/{type}/{id}', 'BillScannerController@forRecord');
    Route::get('bill_scanner/file/{id}', 'BillScannerController@file');

    // Recycle bin — MUST be before the resource route so "deleted" isn't read as an {id}.
    Route::get('sales/deleted', 'SalesController@deleted');
    Route::post('sales/{id}/restore', 'SalesController@restore');

    Route::resource('sales', 'SalesController');
    // Mobile Sale approval (phone "Sell here" → cashier approves). Gated by the mobile_sale_approval
    // feature (config/features.php paths: 'mobile-sales').
    Route::get('mobile-sales', 'MobileSaleController@index');
    Route::get('mobile-sales/pending-count', 'MobileSaleController@pendingCount');
    Route::put('mobile-sales/{id}', 'MobileSaleController@update');           // cashier edits before approving
    Route::post('mobile-sales/{id}/approve', 'MobileSaleController@approve');
    Route::post('mobile-sales/{id}/reject', 'MobileSaleController@reject');
    Route::get('convert_to_sale_data/{id}', 'SalesController@Elemens_Change_To_Sale');
    Route::get('get_payments_by_sale/{id}', 'SalesController@Payments_Sale');
    Route::post('sales_send_email', 'SalesController@Send_Email');
    Route::post('sales_send_sms', 'SalesController@Send_SMS');
    Route::post('sales_delete_by_selection', 'SalesController@delete_by_selection');
    Route::get('get_Products_by_sale/{id}', 'SalesController@get_Products_by_sale');
    Route::post('sales_send_whatsapp', 'SalesController@sales_send_whatsapp');
    Route::get('get_today_sales', 'SalesController@get_today_sales');

    //-------------------------------  Shipments --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('shipments', 'ShipmentController')->only(['index','store','show','update','destroy']);


    //------------------------------- Payments  Sales --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('payment_sale', 'PaymentSalesController')->only(['index','store','show','update','destroy']);
    Route::get('payment_sale_get_number', 'PaymentSalesController@getNumberOrder');
    Route::post('payment_sale_send_email', 'PaymentSalesController@SendEmail');
    Route::post('payment_sale_send_sms', 'PaymentSalesController@Send_SMS');

    //------------------------------- Expenses --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('expenses', 'ExpensesController');
    Route::post('expenses_delete_by_selection', 'ExpensesController@delete_by_selection');


    //------------------------------- Expenses Category--------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('expenses_category', 'CategoryExpenseController')->only(['index','store','show','update','destroy']);
    Route::post('expenses_category_delete_by_selection', 'CategoryExpenseController@delete_by_selection');

     //------------------------------- Accounts --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('accounts', 'AccountController')->only(['index','store','show','update','destroy']);
    Route::post('accounts_delete_by_selection', 'AccountController@delete_by_selection');

      //------------------------------- TransferMoneyController --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('transfer_money', 'TransferMoneyController')->only(['index','store','show','update','destroy']);


    //------------------------------- Deposits --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('deposits', 'DepositsController');
    Route::post('deposits_delete_by_selection', 'DepositsController@delete_by_selection');


    //------------------------------- deposits Category--------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('deposits_category', 'CategoryDepositController')->only(['index','store','show','update','destroy']);
    Route::post('deposits_category_delete_by_selection', 'CategoryDepositController@delete_by_selection');


    //------------------------------- Quotations --------------------------\\
    //------------------------------------------------------------------\\
    Route::resource('quotations', 'QuotationsController');
    Route::post('quotations_send_email', 'QuotationsController@SendEmail');
    Route::post('quotations_send_sms', 'QuotationsController@Send_SMS');
    Route::post('quotations_delete_by_selection', 'QuotationsController@delete_by_selection');
    Route::post('quotation_send_whatsapp', 'QuotationsController@quotation_send_whatsapp');

    //------------------------------- Sales Return --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('returns/sale', 'SalesReturnController');
    // [removed dead route: method not implemented] Route::post('returns/sale/send/email', 'SalesReturnController@Send_Email');
    // [removed dead route: method not implemented] Route::post('returns/sale/send/sms', 'SalesReturnController@Send_SMS');
    Route::get('returns/sale/payment/{id}', 'SalesReturnController@Payment_Returns');
    Route::post('returns/sale/delete/by_selection', 'SalesReturnController@delete_by_selection');
    Route::get('returns/sale/create_sell_return/{id}', 'SalesReturnController@create_sell_return');
    Route::get('returns/sale/edit_sell_return/{id}/{sale_id}', 'SalesReturnController@edit_sell_return');

    //------------------------------- Purchases Return --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('returns/purchase', 'PurchasesReturnController');
    // [removed dead route: method not implemented] Route::post('returns/purchase/send/email', 'PurchasesReturnController@Send_Email');
    // [removed dead route: method not implemented] Route::post('returns/purchase/send/sms', 'PurchasesReturnController@Send_SMS');
    Route::get('returns/purchase/payment/{id}', 'PurchasesReturnController@Payment_Returns');
    Route::post('returns/purchase/delete/by_selection', 'PurchasesReturnController@delete_by_selection');
    Route::get('returns/purchase/create_purchase_return/{id}', 'PurchasesReturnController@create_purchase_return');
    Route::get('returns/purchase/edit_purchase_return/{id}/{purchase_id}', 'PurchasesReturnController@edit_purchase_return');
    
    //------------------------------- Payment Sale Returns --------------------------\\
    //--------------------------------------------------------------------------------\\

    Route::resource('payment/returns_sale', 'PaymentSaleReturnsController')->only(['index','store','show','update','destroy']);
    Route::get('payment/returns_sale/Number/order', 'PaymentSaleReturnsController@getNumberOrder');
    Route::post('payment/returns_sale/send/email', 'PaymentSaleReturnsController@SendEmail');
    Route::post('payment/returns_sale/send/sms', 'PaymentSaleReturnsController@Send_SMS');

    //------------------------------- Payments Purchase Returns --------------------------\\
    //---------------------------------------------------------------------------------------\\

    Route::resource('payment/returns_purchase', 'PaymentPurchaseReturnsController')->only(['index','store','show','update','destroy']);
    Route::get('payment/returns_purchase/Number/Order', 'PaymentPurchaseReturnsController@getNumberOrder');
    Route::post('payment/returns_purchase/send/email', 'PaymentPurchaseReturnsController@SendEmail');
    Route::post('payment/returns_purchase/send/sms', 'PaymentPurchaseReturnsController@Send_SMS');

    //------------------------------- Adjustments --------------------------\\
    //------------------------------------------------------------------\\

    Route::resource('adjustments', 'AdjustmentController');
    Route::get('adjustments/detail/{id}', 'AdjustmentController@Adjustment_detail');
    // [removed dead route: method not implemented] Route::post('adjustments/delete/by_selection', 'AdjustmentController@delete_by_selection');

    //------------------------------- Transfers --------------------------\\
    //--------------------------------------------------------------------\\
    Route::resource('transfers', 'TransferController');
    Route::post('transfers/delete/by_selection', 'TransferController@delete_by_selection');

    //------------------------------- Users --------------------------\\
    //------------------------------------------------------------------\\

    Route::get('get_user_auth', 'UserController@GetUserAuth');
    // Shop-side manual backup: admin downloads a .sql backup of their own shop to their computer.
    Route::get('shop-backup/download', 'ShopBackupController@download');
    Route::resource('users', 'UserController')->only(['index','store','show','update','edit']);
    Route::get('users/{id}/access', 'UserController@access');
    Route::put('users/{id}/access', 'UserController@saveAccess');
    Route::put('users_switch_activated/{id}', 'UserController@IsActivated');
    Route::get('Get_user_profile', 'UserController@GetInfoProfile');
    Route::put('update_user_profile/{id}', 'UserController@updateProfile');

    //------------------------------- Permission Groups user -----------\\
    //------------------------------------------------------------------\\

    Route::resource('roles', 'PermissionsController')->only(['index','store','show','update','destroy','edit']);
    // [removed] broken resource -> all Check_Create_Page@* methods are unimplemented (dead 500s).
    Route::post('roles/delete/by_selection', 'PermissionsController@delete_by_selection');

    
    //------------------------------- Settings ------------------------\\
    //------------------------------------------------------------------\\    
    // Only `update` exists on SettingsController; the other resource verbs
    // (index/show/store/create/edit/destroy) were never implemented (dead 500s).
    Route::resource('settings', 'SettingsController')->only(['update']);
    Route::get('get_Settings_data', 'SettingsController@getSettings');
    Route::put('pos_settings/{id}', 'SettingsController@update_pos_settings');
    Route::get('get_pos_Settings', 'SettingsController@get_pos_Settings');

    //------------------------- Quick Sale shortcuts -----------------------\\
    // Resolution (config -> company -> user) + per-scope management.
    // company_id / user_id are always derived server-side (never trusted from
    // the request); company scope is gated by `quick_sale_shortcuts_company`.
    Route::get('quick_sale/shortcuts',                'QuickSaleShortcutController@resolved');
    Route::get('quick_sale/shortcuts/company',        'QuickSaleShortcutController@companyIndex');
    Route::post('quick_sale/shortcuts/company',       'QuickSaleShortcutController@companySave');
    Route::post('quick_sale/shortcuts/company/reset', 'QuickSaleShortcutController@companyReset');
    Route::get('quick_sale/shortcuts/user',           'QuickSaleShortcutController@userIndex');
    Route::post('quick_sale/shortcuts/user',          'QuickSaleShortcutController@userSave');
    Route::post('quick_sale/shortcuts/user/reset',    'QuickSaleShortcutController@userReset');

    //------------------------------- Mail Settings ------------------------\\

    Route::put('update_config_mail/{id}', 'MailSettingsController@update_config_mail');
    Route::get('get_config_mail', 'MailSettingsController@get_config_mail');

    //------------------------------- SMS Settings ------------------------\\

    Route::get('get_sms_config', 'Sms_SettingsController@get_sms_config');
    Route::post('update_twilio_config', 'Sms_SettingsController@update_twilio_config');
    Route::post('update_nexmo_config', 'Sms_SettingsController@update_nexmo_config');
    Route::post('update_infobip_config', 'Sms_SettingsController@update_infobip_config');

    Route::put('update_Default_SMS', 'Sms_SettingsController@update_Default_SMS');

    // notifications_template
    Route::get('get_sms_template', 'Notifications_Template@get_sms_template');
    Route::put('update_sms_body', 'Notifications_Template@update_sms_body');

    Route::get('get_emails_template', 'Notifications_Template@get_emails_template');
    Route::put('update_custom_email', 'Notifications_Template@update_custom_email');


    //------------------------------- Payment_gateway Settings ------------------------\\

    Route::post('payment_gateway', 'Payment_gateway_SettingsController@Update_payment_gateway');
    Route::get('get_payment_gateway', 'Payment_gateway_SettingsController@Get_payment_gateway');

    //------------------------------- Update Settings ------------------------\\

    Route::get('get_version_info', 'UpdateController@get_version_info');
    
    //------------------------------- Backup --------------------------\\
    //------------------------------------------------------------------\\
    // SECURITY: a backup dumps the ENTIRE shared multi-tenant database (all
    // companies). Restrict to the platform super-admin so one tenant can never
    // export/list/delete data belonging to every other tenant.
    Route::middleware('super_admin')->group(function () {
        Route::get("get_backup", "BackupController@Get_Backup");
        Route::get("generate_new_backup", "BackupController@Generate_Backup");
        Route::delete("delete_backup/{name}", "BackupController@Delete_Backup");
    });


    //------------------------------- Module Settings ------------------------\\

    Route::get('get_modules_info', 'ModuleSettingsController@get_modules_info');
    // SECURITY: uploading a module extracts and runs arbitrary PHP on the shared
    // host (RCE), and enabling/disabling a module is host-wide. Restrict these to
    // the platform super-admin so no tenant admin can compromise every tenant.
    Route::middleware('super_admin')->group(function () {
        Route::post('update_status_module', 'ModuleSettingsController@update_status_module');
        Route::post('upload_module', 'ModuleSettingsController@upload_module');
    });

});

    //-------------------------------  Print & PDF ------------------------\\
    //------------------------------------------------------------------\\
    // SECURITY: these were previously OUTSIDE any auth group (reachable with no
    // login). Now require authentication; each controller method also enforces
    // the matching view permission.
    Route::middleware(['auth:api', 'Is_Active'])->group(function () {
        Route::get('sale_pdf/{id}', 'SalesController@Sale_PDF');
        // Preview + store a private copy of the invoice PDF (for the Quick Sale "View invoice" modal),
        // and discard (delete) that stored copy.
        Route::get('sale_invoice_view/{id}', 'SalesController@sale_invoice_view');
        Route::delete('sale_invoice_discard/{id}', 'SalesController@sale_invoice_discard');
        Route::get('quote_pdf/{id}', 'QuotationsController@Quotation_pdf');
        Route::get('purchase_pdf/{id}', 'PurchasesController@Purchase_pdf');
        Route::get('return_sale_pdf/{id}', 'SalesReturnController@Return_pdf');
        Route::get('return_purchase_pdf/{id}', 'PurchasesReturnController@Return_pdf');
        Route::get('payment_purchase_pdf/{id}', 'PaymentPurchasesController@Payment_purchase_pdf');
        Route::get('payment_return_sale_pdf/{id}', 'PaymentSaleReturnsController@payment_return');
        Route::get('payment_return_purchase_pdf/{id}', 'PaymentPurchaseReturnsController@payment_return');
        Route::get('payment_sale_pdf/{id}', 'PaymentSalesController@payment_sale');
        Route::get('sales_print_invoice/{id}', 'SalesController@Print_Invoice_POS');
    });


    // Route::get('/available-modules', 'ModuleSettingsController@get_modules_enabled');


//---------------------------------------------------------------------\\
//  Multi-tenancy — Phase 2 (onboarding + super-admin) & Phase 5 (domains)
//  Called by the SPA under /api/ .
//---------------------------------------------------------------------\\

// Public self-signup: a prospective client creates their own company + owner.
Route::post('company/signup', 'CompanyOnboardingController@store');

// Desktop installer download — PUBLIC but signature-gated. The signed URL is
// minted only for authenticated super-admins by DesktopController@link.
// Shared Engine installer download (built once) — PUBLIC but signature-gated.
// Declared BEFORE the {company} wildcard so "engine" isn't captured as a company id.
Route::get('desktop/download/engine', 'SuperAdmin\DesktopController@downloadEngine')
    ->name('desktop.download.engine')
    ->middleware('signed:relative');

// Single-file (full) installer download — one .exe per site (engine + data). Declared with a
// distinct 'full/' prefix so it never collides with the {company} data-pack wildcard below.
Route::get('desktop/download/full/{company}', 'SuperAdmin\DesktopController@downloadFull')
    ->name('desktop.download.full')
    ->middleware('signed:relative')
    ->where('company', '[0-9]+');

Route::get('desktop/download/{company}', 'SuperAdmin\DesktopController@download')
    ->name('desktop.download')
    ->middleware('signed:relative')
    ->where('company', '[0-9]+');

// DESKTOP CODE SELF-UPDATER (Milestone 1) ------------------------------------------------------
// Signed release package download — PUBLIC but signature-gated (immutable per version).
Route::get('code/download/{version}', 'CodeUpdateController@download')
    ->name('code.download')
    ->middleware('signed:relative')
    ->where('version', '[0-9.]+');
// Signed manifest for the current release — token-auth (a desktop reads it with its sync token).
Route::get('code/manifest', 'CodeUpdateController@manifest')->middleware('auth:api');
// DESKTOP-side (SPA calls these on the LOCAL server): check for + trigger a code update.
Route::middleware('auth:api')->group(function () {
    Route::get('code/update-status',   'CodeUpdateController@updateStatus');
    Route::post('code/update-download', 'CodeUpdateController@triggerDownload');
});

// Platform super-admin panel (Passport auth + is_super_admin only).
Route::middleware(['auth:api', 'super_admin'])->prefix('super-admin')->group(function () {
    // Platform-wide AI (Bill Scanner) credential — set the Anthropic API key in .env.
    Route::get('ai-settings',                'SuperAdmin\AiSettingsController@show');
    Route::put('ai-settings',                'SuperAdmin\AiSettingsController@update');
    // Subscription Plans manager (DB-backed; drives Add-Site + Renew/change-plan).
    Route::get('plans',                      'SuperAdmin\PlanController@index');
    Route::post('plans',                     'SuperAdmin\PlanController@store');
    Route::put('plans/{id}',                 'SuperAdmin\PlanController@update');
    Route::delete('plans/{id}',              'SuperAdmin\PlanController@destroy');
    Route::get('companies',                  'SuperAdmin\CompanyController@index');
    Route::post('companies',                 'SuperAdmin\CompanyController@store');
    Route::get('companies/{id}/detail',      'SuperAdmin\CompanyController@show');
    Route::put('companies/{id}',             'SuperAdmin\CompanyController@update');
    Route::post('companies/{id}/suspend',    'SuperAdmin\CompanyController@suspend');
    Route::post('companies/{id}/activate',   'SuperAdmin\CompanyController@activate');
    Route::post('companies/{id}/offline',    'SuperAdmin\CompanyController@setOfflineEnabled');
    // Storage quota (SaaS command center, Phase 1): set per-shop limit + recompute usage snapshot.
    Route::post('companies/{id}/storage-limit',     'SuperAdmin\CompanyController@setStorageLimit');
    Route::post('companies/{id}/storage-recompute', 'SuperAdmin\CompanyController@recomputeStorage');
    // Subscription renew / extend / change-plan (SaaS command center, Phase 3).
    Route::post('companies/{id}/renew',             'SuperAdmin\CompanyController@renewSubscription');
    // Cancel a paid subscription: downgrade to Basic (free) + clear the renewal date (reversible).
    Route::post('companies/{id}/cancel-subscription', 'SuperAdmin\CompanyController@cancelSubscription');
    // Re-apply this shop's current plan feature gating on demand (fix drift / pre-gating shops).
    Route::post('companies/{id}/resync-features', 'SuperAdmin\CompanyController@resyncFeatures');
    // Admin Management — dedicated super-admin accounts (separate platform logins).
    Route::get('admins',                 'SuperAdmin\AdminController@index');
    Route::post('admins',                'SuperAdmin\AdminController@store');
    Route::post('admins/{id}/password',  'SuperAdmin\AdminController@resetPassword');
    Route::post('admins/{id}/active',    'SuperAdmin\AdminController@setActive');
    Route::delete('admins/{id}',         'SuperAdmin\AdminController@destroy');
    // Overview + Subscriptions dashboards (SaaS command center, Phase 4): computed KPIs + subscriber list.
    Route::get('metrics/overview',      'SuperAdmin\MetricsController@overview');
    Route::get('metrics/subscriptions', 'SuperAdmin\MetricsController@subscriptions');
    // Backup management (SaaS command center, Phase 2): health list + on-demand run + download + policy.
    Route::get('backups',                       'SuperAdmin\BackupController@index');
    Route::get('backups/download/{backupId}',   'SuperAdmin\BackupController@download');
    Route::get('backups/{id}/history',          'SuperAdmin\BackupController@history');
    Route::post('backups/{id}/run',             'SuperAdmin\BackupController@runNow');
    Route::post('backups/{id}/policy',          'SuperAdmin\BackupController@setPolicy');
    // OneDrive backup (additive): connection status/credentials/disconnect + per-shop encrypted upload.
    Route::get('onedrive/status',               'SuperAdmin\OneDriveAuthController@status');
    Route::post('onedrive/credentials',         'SuperAdmin\OneDriveAuthController@saveCredentials');
    Route::post('onedrive/disconnect',          'SuperAdmin\OneDriveAuthController@disconnect');
    Route::post('backups/{id}/onedrive',        'SuperAdmin\BackupController@runOneDrive');
    Route::get('companies/{id}/users',       'SuperAdmin\CompanyController@users');
    // Password resets — super-admin can reset any company user's password, and change their own.
    Route::post('companies/{id}/users/{userId}/reset-password', 'SuperAdmin\CompanyController@resetUserPassword');
    Route::post('reset-own-password',         'SuperAdmin\CompanyController@resetOwnPassword');
    // Per-site + per-device license keys (generate / list / block / unblock / delete + toggle).
    Route::post('companies/{id}/require-activation',          'SuperAdmin\CompanyController@setRequireActivation');
    Route::get('companies/{id}/license-keys',                 'SuperAdmin\CompanyController@licenseKeys');
    Route::post('companies/{id}/license-keys',                'SuperAdmin\CompanyController@generateLicenseKey');
    Route::post('companies/{id}/license-keys/{keyId}/block',  'SuperAdmin\CompanyController@blockLicenseKey');
    Route::post('companies/{id}/license-keys/{keyId}/unblock','SuperAdmin\CompanyController@unblockLicenseKey');
    Route::delete('companies/{id}/license-keys/{keyId}',      'SuperAdmin\CompanyController@destroyLicenseKey');
    // Mobile companion (plan Phase 2): mint a pairing QR token, list + revoke paired phones.
    Route::post('companies/{id}/pairing-token',               'MobilePairController@pairingTokenForCompany');
    Route::get('companies/{id}/mobile-devices',               'MobilePairController@devices');
    Route::post('companies/{id}/mobile-devices/{deviceId}/revoke', 'MobilePairController@revoke');
    // Desktop (offline .exe) bundled-DB password — applied by the shop on its next sync.
    Route::get('companies/{id}/desktop-db-password',          'SuperAdmin\CompanyController@desktopDbPassword');
    Route::post('companies/{id}/desktop-db-password',         'SuperAdmin\CompanyController@setDesktopDbPassword');
    // Desktop code self-updater — publish a new signed code release (super-admin only).
    Route::get('code/publish-info',          'CodeUpdateController@publishInfo');
    Route::post('code/publish',              'CodeUpdateController@publish');
    // Custom-domain management (attach a customer's own domain to a company)
    Route::get('companies/{id}/domains',                    'SuperAdmin\CompanyController@domains');
    Route::post('companies/{id}/domains',                   'SuperAdmin\CompanyController@addDomain');
    Route::post('companies/{id}/domains/{domainId}/verify', 'SuperAdmin\CompanyController@verifyDomain');
    Route::post('companies/{id}/domains/{domainId}/force-verify', 'SuperAdmin\CompanyController@forceVerifyDomain');
    Route::delete('companies/{id}/domains/{domainId}',      'SuperAdmin\CompanyController@deleteDomain');
    // Per-company feature access control (enable/disable sidebar sections)
    Route::get('companies/{id}/features',    'SuperAdmin\CompanyController@features');
    Route::put('companies/{id}/features',    'SuperAdmin\CompanyController@saveFeatures');
    // Per-company selling currency ($ / PKR)
    Route::get('companies/{id}/currency',    'SuperAdmin\CompanyController@getCurrency');
    Route::put('companies/{id}/currency',    'SuperAdmin\CompanyController@setCurrency');
    // Platform branding — default avatar / app logo / favicon (super-admin ONLY)
    Route::get('branding',                   'SuperAdmin\BrandingController@get');
    Route::post('branding',                  'SuperAdmin\BrandingController@upload');
    // Impersonation audit trail (read-only)
    Route::get('impersonation-logs',          'SuperAdmin\CompanyController@impersonationLogs');
    // "View as company" data filter (super-admin stays super-admin; {id}=0 clears)
    Route::post('select-company/{id}',        'SuperAdmin\CompanyController@selectCompany');
    // Shared desktop Engine (built once) — status / signed link / background build.
    Route::get('desktop/engine/status',  'SuperAdmin\DesktopController@engineStatus');
    Route::get('desktop/engine/link',    'SuperAdmin\DesktopController@engineLink');
    Route::post('desktop/engine/build',  'SuperAdmin\DesktopController@buildEngine');
    // Per-site desktop Data pack — status / signed link / background build (seconds).
    Route::get('companies/{id}/desktop/status', 'SuperAdmin\DesktopController@status');
    Route::get('companies/{id}/desktop/link',   'SuperAdmin\DesktopController@link');
    Route::post('companies/{id}/desktop/build', 'SuperAdmin\DesktopController@build');
    // Per-site SINGLE-FILE installer — one download per site (engine + data in one .exe, ~12 min).
    Route::get('companies/{id}/desktop/full/status', 'SuperAdmin\DesktopController@fullStatus');
    Route::get('companies/{id}/desktop/full/link',   'SuperAdmin\DesktopController@fullLink');
    Route::post('companies/{id}/desktop/full/build', 'SuperAdmin\DesktopController@fullBuild');
    // NOTE: impersonate + stop-impersonate now live in routes/web.php so they run
    // through the full WEB middleware pipeline (consistent cookie encryption +
    // CreateFreshApiToken) — otherwise the session cookie came back unencrypted and
    // the SPA was bounced to /login. See routes/web.php.
    Route::delete('companies/{id}',          'SuperAdmin\CompanyController@destroy');
});

// stop-impersonate moved to routes/web.php (web pipeline) — see note above.

// A company manages its own custom domains (Passport auth).
// NOTE: path is "company-domains" (NOT "company/domains") to avoid being shadowed
// by the hrm `Route::resource('company', ...)` wildcard `company/{company}`.
Route::middleware(['auth:api'])->group(function () {
    Route::get('company-domains',                  'CompanyDomainController@index');
    Route::post('company-domains',                 'CompanyDomainController@add');
    Route::post('company-domains/{id}/verify',     'CompanyDomainController@verify');
    Route::post('company-domains/{id}/force-verify','CompanyDomainController@forceVerify'); // dev only
});
