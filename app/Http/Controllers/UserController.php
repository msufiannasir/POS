<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\role_user;
use App\Models\product_warehouse;
use App\Models\Warehouse;
use App\Models\UserWarehouse;
use App\utils\helpers;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Config;
use File;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Intervention\Image\ImageManagerStatic as Image;
use \Nwidart\Modules\Facades\Module;

class UserController extends BaseController
{

    //------------- GET ALL USERS---------\\

    public function index(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'view', User::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = \App\Support\Sort::field($request->SortField);
        $dir = \App\Support\Sort::dir($request->SortType);
        $helpers = new helpers();
        // Filter fields With Params to retrieve
        $columns = array(0 => 'username', 1 => 'statut', 2 => 'phone', 3 => 'email');
        $param = array(0 => 'like', 1 => '=', 2 => 'like', 3 => 'like');
        $data = array();

        $Role = Auth::user()->roles()->first();
        $ShowRecord = Role::findOrFail($Role->id)->inRole('record_view');

        $users = User::where(function ($query) use ($ShowRecord) {
            if (!$ShowRecord) {
                return $query->where('id', '=', Auth::user()->id);
            }
        });

        //Multiple Filter
        $Filtred = $helpers->filter($users, $columns, $param, $request)
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('username', 'LIKE', "%{$request->search}%")
                        ->orWhere('firstname', 'LIKE', "%{$request->search}%")
                        ->orWhere('lastname', 'LIKE', "%{$request->search}%")
                        ->orWhere('email', 'LIKE', "%{$request->search}%")
                        ->orWhere('phone', 'LIKE', "%{$request->search}%");
                });
            });
        $totalRows = $Filtred->count();
        if($perPage == "-1"){
            $perPage = $totalRows;
        }
        $users = $Filtred->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        // Only THIS shop's own roles in the picker — the Role model's global scope also
        // includes the shared NULL-company "template" roles (Owner / Simple customer) for
        // resolution, which would otherwise show as duplicates/confusing options here.
        $roles = Role::where('deleted_at', null)->whereNotNull('company_id')
            ->where('is_user_role', 0)   // hide per-user custom access sets from the picker
            ->get(['id', 'name']);
        $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);

        return response()->json([
            'users' => $users,
            'roles' => $roles,
            'warehouses' => $warehouses,
            'totalRows' => $totalRows,
        ]);
    }

    //------------- Per-user access: module map (each module = a bundle of permissions) -------------\\
    private function accessModules()
    {
        return [
            'dashboard'        => ['label' => 'Dashboard', 'perms' => ['dashboard']],
            'pos'              => ['label' => 'POS', 'perms' => ['Pos_view']],
            'sales'            => ['label' => 'Sales', 'perms' => ['Sales_view', 'Sales_add', 'Sales_edit', 'Sales_delete', 'payment_sales_view', 'payment_sales_add', 'payment_sales_edit', 'payment_sales_delete', 'pay_due', 'edit_product_sale', 'edit_tax_discount_shipping_sale']],
            'sale_returns'     => ['label' => 'Sales Returns', 'perms' => ['Sale_Returns_view', 'Sale_Returns_add', 'Sale_Returns_edit', 'Sale_Returns_delete', 'pay_sale_return_due', 'payment_returns_view', 'payment_returns_add', 'payment_returns_edit', 'payment_returns_delete']],
            'purchases'        => ['label' => 'Purchases', 'perms' => ['Purchases_view', 'Purchases_add', 'Purchases_edit', 'Purchases_delete', 'payment_purchases_view', 'payment_purchases_add', 'payment_purchases_edit', 'payment_purchases_delete', 'pay_supplier_due', 'edit_product_purchase', 'edit_tax_discount_shipping_purchase']],
            'purchase_returns' => ['label' => 'Purchase Returns', 'perms' => ['Purchase_Returns_view', 'Purchase_Returns_add', 'Purchase_Returns_edit', 'Purchase_Returns_delete', 'pay_purchase_return_due']],
            'quotations'       => ['label' => 'Quotations', 'perms' => ['Quotations_view', 'Quotations_add', 'Quotations_edit', 'Quotations_delete', 'edit_product_quotation', 'edit_tax_discount_shipping_quotation']],
            'products'         => ['label' => 'Products', 'perms' => ['products_view', 'products_add', 'products_edit', 'products_delete', 'barcode_view', 'product_import', 'brand', 'category', 'unit', 'count_stock']],
            'adjustments'      => ['label' => 'Stock Adjustments', 'perms' => ['adjustment_view', 'adjustment_add', 'adjustment_edit', 'adjustment_delete']],
            'transfers'        => ['label' => 'Stock Transfers', 'perms' => ['transfer_view', 'transfer_add', 'transfer_edit', 'transfer_delete', 'transfer_money']],
            'customers'        => ['label' => 'Customers', 'perms' => ['Customers_view', 'Customers_add', 'Customers_edit', 'Customers_delete', 'customers_import']],
            'suppliers'        => ['label' => 'Suppliers', 'perms' => ['Suppliers_view', 'Suppliers_add', 'Suppliers_edit', 'Suppliers_delete', 'Suppliers_import']],
            'accounting'       => ['label' => 'Accounting', 'perms' => ['account', 'expense_view', 'expense_add', 'expense_edit', 'expense_delete', 'deposit_view', 'deposit_add', 'deposit_edit', 'deposit_delete']],
            'reports'          => ['label' => 'Reports', 'perms' => ['Reports_sales', 'Reports_purchase', 'Reports_profit', 'Reports_customers', 'Reports_suppliers', 'Reports_quantity_alerts', 'Reports_payments_Sales', 'Reports_payments_Purchases', 'Reports_payments_Sale_Returns', 'Reports_payments_purchase_Return', 'stock_report', 'product_report', 'product_sales_report', 'product_purchases_report', 'Warehouse_report', 'inventory_valuation', 'expenses_report', 'deposits_report', 'Top_customers', 'Top_products', 'users_report']],
            'hrm'              => ['label' => 'HR / Employees', 'perms' => ['add_employee', 'edit_employee', 'delete_employee', 'view_employee', 'attendance', 'department', 'designation', 'holiday', 'leave', 'office_shift', 'payroll', 'projects', 'tasks']],
            'users'            => ['label' => 'Users & Roles', 'perms' => ['users_view', 'users_add', 'users_edit', 'users_delete', 'permissions_view', 'permissions_add', 'permissions_edit', 'permissions_delete']],
            'settings'         => ['label' => 'Settings', 'perms' => ['setting_system', 'sms_settings', 'mail_settings', 'pos_settings', 'module_settings', 'currency', 'warehouse', 'backup', 'company', 'notification_template', 'quick_sale_shortcuts_company', 'payment_gateway']],
            'all_records'      => ['label' => 'See everyone\'s records (not just their own)', 'perms' => ['record_view']],
        ];
    }

    //------------- GET a user's access (module checklist) -------------\\
    public function access(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', User::class);

        $user = User::findOrFail($id);
        $role = $user->roles()->first();
        $has  = $role ? \App\Models\Role::findOrFail($role->id)->permissions()->pluck('name')->all() : [];

        $modules = [];
        foreach ($this->accessModules() as $key => $m) {
            // A module is "on" when the user currently has its first (primary) permission.
            $modules[] = [
                'key'     => $key,
                'label'   => $m['label'],
                'enabled' => in_array($m['perms'][0], $has, true),
            ];
        }

        return response()->json([
            'user'    => ['id' => $user->id, 'name' => trim(($user->firstname ?? '') . ' ' . ($user->lastname ?? '')) ?: $user->username, 'username' => $user->username],
            'role'    => $role ? $role->name : null,
            'modules' => $modules,
        ]);
    }

    //------------- SAVE a user's access (as a per-user custom role) -------------\\
    public function saveAccess(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', User::class);

        $user = User::findOrFail($id);
        if ($user->id === Auth::id()) {
            return response()->json(['success' => false, 'message' => 'You cannot change your own access.'], 422);
        }

        $map     = $this->accessModules();
        $enabled = collect($request->input('modules', []))->filter(fn ($k) => isset($map[$k]))->values();

        // Union of permission slugs for the enabled modules.
        $slugs = $enabled->flatMap(fn ($k) => $map[$k]['perms'])->unique()->values();

        \DB::transaction(function () use ($user, $slugs) {
            $role = $user->roles()->first();
            $roleModel = $role ? \App\Models\Role::find($role->id) : null;

            // Give the user their OWN role if they're on a shared/standard one.
            if (!$roleModel || !$roleModel->is_user_role) {
                $roleModel = new \App\Models\Role();
                $roleModel->company_id   = \App\Support\Tenant::id();
                $roleModel->name         = $user->username . ' (custom access)';
                $roleModel->label        = $roleModel->name;
                $roleModel->is_user_role = 1;
                $roleModel->status       = 0;
                $roleModel->description  = 'Custom per-user access.';
                $roleModel->save();
                $user->roles()->sync([$roleModel->id]);
            }

            // Sync that role's permissions to exactly the chosen set.
            $permIds = $slugs->map(fn ($s) => \App\Models\Permission::firstOrCreate(['name' => $s])->id)->all();
            $roleModel->permissions()->sync($permIds);
        }, 10);

        return response()->json(['success' => true, 'message' => 'Access updated.']);
    }

    //------------- GET USER Auth ---------\\

    public function GetUserAuth(Request $request)
    {
        $helpers = new helpers();
        // fall back to the default avatar so users without one (e.g. super-admin,
        // newly-onboarded company owners) don't show a broken image in the header.
        $user['avatar'] = Auth::user()->avatar ?: 'no_avatar.png';
        // Expose the user id so the SPA can scope per-user local drafts (Quick Sale bills,
        // quotation/sale drafts). Without it every draft key fell back to a shared "x",
        // leaking one user's in-progress cart into another's session on a shared browser.
        $user['id'] = Auth::user()->id;
        $user['username'] = Auth::user()->username;
        // Multi-tenancy: expose tenant context so the SPA can guard the super-admin UI.
        $user['is_super_admin'] = (int) Auth::user()->is_super_admin;
        $user['company_id'] = Auth::user()->company_id;
        // Super-admin "view as company" filter (from the elite_view_company cookie).
        $viewingId = Auth::user()->is_super_admin ? $request->cookie('elite_view_company') : null;
        $user['viewing_company_id'] = !empty($viewingId) ? (int) $viewingId : null;
        $user['viewing_company_name'] = $user['viewing_company_id']
            ? optional(\App\Models\Company::find($user['viewing_company_id']))->name
            : null;
        // Per-company feature access: which sidebar sections this user may see.
        // Super-admin always has the full catalog (full access, requirement 9).
        $featureCatalog = array_keys(config('features', []));
        if (Auth::user()->is_super_admin) {
            $user['enabled_features'] = $featureCatalog;
        } else {
            $company = Auth::user()->company_id
                ? \App\Models\Company::find(Auth::user()->company_id)
                : null;
            $user['enabled_features'] = $company ? $company->enabledFeatures() : $featureCatalog;
        }
        // Per-company offline-mode toggle (super-admin controlled). Missing column / NULL
        // is treated as ENABLED so nothing breaks before the migration runs. Super-admin
        // always allowed.
        if (Auth::user()->is_super_admin) {
            $user['offline_enabled'] = 1;
        } else {
            $company = Auth::user()->company_id ? \App\Models\Company::find(Auth::user()->company_id) : null;
            $user['offline_enabled'] = ($company && isset($company->offline_enabled)) ? (int) $company->offline_enabled : 1;
        }
        // Subscription / trial countdown for the navbar pill. Super-admin shows nothing; a shop
        // shows "trial" or "active" days-left, flipping to "expired" past the end date. All fields
        // are null-safe so this works before the plan migration has run.
        $user['subscription'] = ['status' => 'none', 'plan' => null, 'ends_at' => null, 'days_left' => null,
            'warn_days' => (int) config('plans.warn_days', 30), 'support_whatsapp' => (string) config('plans.support_whatsapp', '')];
        try {
            if (!Auth::user()->is_super_admin) {
                $c = isset($company) && $company ? $company : (Auth::user()->company_id ? \App\Models\Company::find(Auth::user()->company_id) : null);
                if ($c) {
                    $trialEnds = isset($c->trial_ends_at) ? $c->trial_ends_at : null;
                    $subEnds   = isset($c->subscription_ends_at) ? $c->subscription_ends_at : null;
                    $isTrial   = isset($c->is_trial) ? (bool) $c->is_trial : false;
                    $endRaw = ($isTrial && $trialEnds) ? $trialEnds : $subEnds;
                    if ($endRaw) {
                        $end  = \Carbon\Carbon::parse($endRaw)->endOfDay();
                        $days = (int) ceil(now()->floatDiffInDays($end, false));
                        $user['subscription'] = [
                            'status'           => $days < 0 ? 'expired' : ($isTrial && $trialEnds ? 'trial' : 'active'),
                            'plan'             => isset($c->plan) ? $c->plan : null,
                            'ends_at'          => \Carbon\Carbon::parse($endRaw)->toDateString(),
                            'days_left'        => $days,
                            'warn_days'        => (int) config('plans.warn_days', 30),
                            'support_whatsapp' => (string) config('plans.support_whatsapp', ''),
                        ];
                    } elseif (isset($c->plan) && $c->plan) {
                        $user['subscription']['plan'] = $c->plan;
                    }
                }
            }
        } catch (\Throwable $e) { /* columns not migrated yet — leave status 'none' */ }
        // Storage usage snapshot for the "storage almost full" banner (shop only; super-admin shows
        // nothing). Null-safe + guarded so it never breaks auth before the storage migration ran.
        $user['storage'] = null;
        try {
            if (!Auth::user()->is_super_admin) {
                $c = isset($company) && $company ? $company : (Auth::user()->company_id ? \App\Models\Company::find(Auth::user()->company_id) : null);
                if ($c) {
                    $user['storage'] = \App\Support\StorageMeter::summary($c);
                }
            }
        } catch (\Throwable $e) { /* storage columns not migrated yet — leave null */ }
        // Quick Sale keyboard shortcuts, resolved config -> company -> user.
        // Lets the SPA apply the right bindings on load with no extra request.
        $user['quick_sale_shortcuts'] = \App\Services\ShortcutService::resolve(Auth::user());
        $user['currency'] = $helpers->Get_Currency();
        $user['logo'] = Setting::first()->logo;
        $user['default_language'] = Setting::first()->default_language;
        $user['show_language'] = Setting::first()->show_language;
        $user['footer'] = Setting::first()->footer;
        $user['developed_by'] = Setting::first()->developed_by;
        // Company identity for invoices/estimates — each tenant's own name/phone/address
        // (so a printed invoice shows THIS company's branding, not a hard-coded one).
        $user['company_name'] = Setting::first()->CompanyName;
        $user['company_phone'] = Setting::first()->CompanyPhone;
        $user['company_address'] = Setting::first()->CompanyAdress;
        $user['role_name'] = Auth::user()->roles()->first()->name; // Add role name
        $permissions = Auth::user()->roles()->first()->permissions->pluck('name');
        $products_alerts = product_warehouse::join('products', 'product_warehouse.product_id', '=', 'products.id')
            ->whereRaw('qte <= stock_alert')
            ->where('product_warehouse.deleted_at', null)
            ->count();


        $allEnabledModules = Module::allEnabled();
        $ModulesEnabled = [];
        foreach($allEnabledModules as $module) {
            $name = $module->getName();
            $lowercaseName = strtolower($name);
            $module_name = config($lowercaseName . '.name');
            $url = config($lowercaseName . '.url');
            $icon = config($lowercaseName . '.icon');
            $permission = config($lowercaseName . '.permission');
            $ModulesEnabled[] = [
                'name' => $module_name,
                'url' => $url,
                'icon' => $icon,
                'permission' => $permission,
            ];
        }
    

        return response()->json([
            'success' => true,
            'user' => $user,
            'notifs' => $products_alerts,
            'permissions' => $permissions,
            'ModulesEnabled' => $ModulesEnabled, 
        ]);
    }

    //------------- GET USER ROLES ---------\\

    public function GetUserRole(Request $request)
    {

        $roles = Auth::user()->roles()->with('permissions')->first();

        $data = [];
        if ($roles) {
            foreach ($roles->permissions as $permission) {
                $data[] = $permission->name;

            }
            return response()->json(['success' => true, 'data' => $data]);
        }

    }

    //------------- STORE NEW USER ---------\\

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', User::class);
        $companyId = $request->user('api')->company_id;

        // ---- Plan seat limit (hard block) ----------------------------------------------------
        // A shop cannot have more users than its plan allows (Basic 1 / Max 3 / Pro 10 — read live
        // from the plan, so it auto-follows an upgrade/downgrade). Grandfather-safe: a shop already
        // over the limit keeps its users; this only blocks ADDING a new one. No limit for the
        // platform super-admin (company_id null).
        if ($companyId) {
            $company = \App\Models\Company::withoutGlobalScopes()->find($companyId);
            if ($company && !$company->canAddUser()) {
                $limit = $company->seatLimit();
                return response()->json([
                    'success' => false,
                    'message' => 'Your ' . ucfirst($company->plan ?: 'basic') . ' plan allows '
                        . $limit . ' user' . ($limit == 1 ? '' : 's')
                        . '. Upgrade your plan to add more staff.',
                ], 422);
            }
        }

        $this->validate($request, [
            'email' => ['required', 'email', Rule::unique('users', 'email')->where('company_id', $companyId)],
        ], [
            'email.unique' => 'This Email already taken.',
        ]);
        \DB::transaction(function () use ($request) {
            if ($request->hasFile('avatar')) {

                $image = $request->file('avatar');
                abort_unless($image->isValid() && in_array(strtolower($image->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true), 422, 'Invalid image file.');
                $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());

                $image_resize = Image::make($image->getRealPath());
                $image_resize->resize(128, 128);
                $image_resize->save(public_path('/images/avatar/' . $filename));

            } else {
                $filename = 'no_avatar.png';
            }

            if($request['is_all_warehouses'] == '1' || $request['is_all_warehouses'] == 'true'){
                $is_all_warehouses = 1;
            }else{
                $is_all_warehouses = 0;
            }

            $User = new User;
            $User->firstname = $request['firstname'];
            $User->lastname  = $request['lastname'];
            $User->username  = $request['username'];
            $User->email     = $request['email'];
            $User->phone     = $request['phone'];
            $User->password  = Hash::make($request['password']);
            $User->avatar    = $filename;
            $User->role_id   = $request['role'];
            $User->is_all_warehouses   = $is_all_warehouses;
            $User->save();

            $role_user = new role_user;
            $role_user->user_id = $User->id;
            $role_user->role_id = $request['role'];
            $role_user->save();

            if(!$User->is_all_warehouses){
                $User->assignedWarehouses()->sync($request['assigned_to']);
            }
    
        }, 10);

        return response()->json(['success' => true]);
    }

    //------------ function show -----------\\

    public function show($id){
        //
        
    }

    public function edit(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', User::class);

        $assigned_warehouses = UserWarehouse::where('user_id', $id)->pluck('warehouse_id')->toArray();
        $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $assigned_warehouses)->pluck('id')->toArray();

        return response()->json([
            'assigned_warehouses' => $warehouses,
        ]);
    }

    //------------- UPDATE  USER ---------\\

    public function update(Request $request, $id)
    {        
        $this->authorizeForUser($request->user('api'), 'update', User::class);
        $companyId = $request->user('api')->company_id;
        $this->validate($request, [
            'email' => ['required', 'email', Rule::unique('users', 'email')->where('company_id', $companyId)->ignore($id)],
        ], [
            'email.unique' => 'This Email already taken.',
        ]);

        \DB::transaction(function () use ($id ,$request) {
            $user = User::findOrFail($id);
            $current = $user->password;

            if ($request->NewPassword != 'null') {
                if ($request->NewPassword != $current) {
                    $pass = Hash::make($request->NewPassword);
                } else {
                    $pass = $user->password;
                }

            } else {
                $pass = $user->password;
            }

            $currentAvatar = $user->avatar;
            if ($request->avatar != $currentAvatar) {

                $image = $request->file('avatar');
                abort_unless($image->isValid() && in_array(strtolower($image->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true), 422, 'Invalid image file.');
                $path = public_path() . '/images/avatar';
                $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());

                $image_resize = Image::make($image->getRealPath());
                $image_resize->resize(128, 128);
                $image_resize->save(public_path('/images/avatar/' . $filename));

                $userPhoto = $path . '/' . $currentAvatar;
                if (file_exists($userPhoto)) {
                    if ($user->avatar != 'no_avatar.png') {
                        @unlink($userPhoto);
                    }
                }
            } else {
                $filename = $currentAvatar;
            }

            if($request['is_all_warehouses'] == '1' || $request['is_all_warehouses'] == 'true'){
                $is_all_warehouses = 1;
            }else{
                $is_all_warehouses = 0;
            }

            User::whereId($id)->update([
                'firstname' => $request['firstname'],
                'lastname' => $request['lastname'],
                'username' => $request['username'],
                'email' => $request['email'],
                'phone' => $request['phone'],
                'password' => $pass,
                'avatar' => $filename,
                'statut' => $request['statut'],
                'is_all_warehouses' => $is_all_warehouses,
                'role_id' => $request['role'],

            ]);

            role_user::where('user_id' , $id)->update([
                'user_id' => $id,
                'role_id' => $request['role'],
            ]);

            $user_saved = User::where('deleted_at', '=', null)->findOrFail($id);
            $user_saved->assignedWarehouses()->sync($request['assigned_to']);

        }, 10);
        
        return response()->json(['success' => true]);

    }


    //------------- UPDATE PROFILE ---------\\

    public function updateProfile(Request $request)
    {
        $id = Auth::user()->id;
        $user = User::findOrFail($id);
        $current = $user->password;

        if ($request->NewPassword != 'undefined') {
            if ($request->NewPassword != $current) {
                $pass = Hash::make($request->NewPassword);
            } else {
                $pass = $user->password;
            }

        } else {
            $pass = $user->password;
        }

        $currentAvatar = $user->avatar;
        if ($request->avatar != $currentAvatar) {

            $image = $request->file('avatar');
            $path = public_path() . '/images/avatar';
            $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());

            $image_resize = Image::make($image->getRealPath());
            $image_resize->resize(128, 128);
            $image_resize->save(public_path('/images/avatar/' . $filename));

            $userPhoto = $path . '/' . $currentAvatar;

            if (file_exists($userPhoto)) {
                if ($user->avatar != 'no_avatar.png') {
                    @unlink($userPhoto);
                }
            }
        } else {
            $filename = $currentAvatar;
        }

        User::whereId($id)->update([
            'firstname' => $request['firstname'],
            'lastname' => $request['lastname'],
            'username' => $request['username'],
            'email' => $request['email'],
            'phone' => $request['phone'],
            'password' => $pass,
            'avatar' => $filename,

        ]);

        return response()->json(['avatar' => $filename, 'user' => $request['username']]);

    }

    //----------- IsActivated (Update Statut User) -------\\

    public function IsActivated(request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'update', User::class);

        $user = Auth::user();
        if ($request['id'] !== $user->id) {
            User::whereId($id)->update([
                'statut' => $request['statut'],
            ]);
            return response()->json([
                'success' => true,
            ]);
        } else {
            return response()->json([
                'success' => false,
            ]);
        }
    }

    public function GetPermissions()
    {
        $roles = Auth::user()->roles()->with('permissions')->first();
        $data = [];
        if ($roles) {
            foreach ($roles->permissions as $permission) {
                $item[$permission->name]['slug'] = $permission->name;
                $item[$permission->name]['id'] = $permission->id;

            }
            $data[] = $item;
        }
        return $data[0];

    }

    //------------- GET USER Auth ---------\\

    public function GetInfoProfile(Request $request)
    {
        $data = Auth::user();
        return response()->json(['success' => true, 'user' => $data]);
    }

}
