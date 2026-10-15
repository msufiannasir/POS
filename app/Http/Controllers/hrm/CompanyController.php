<?php

namespace App\Http\Controllers\hrm;
use App\Http\Controllers\Controller;

use Illuminate\Http\Request;
use App\Models\Department;
use App\Models\Company;
use Carbon\Carbon;
use DB;

/**
 * NOTE (multi-tenancy): `App\Models\Company` is the tenant-ROOT table. This HRM
 * screen must therefore be tenant-scoped — a normal tenant may only ever see and
 * edit its OWN company row. Creating/deleting company (tenant) rows here is a
 * platform operation, so it is restricted to the super-admin. Without these
 * guards a company admin with the `company` permission could list, rename and
 * soft-delete OTHER tenants.
 */
class CompanyController extends Controller
{
    /** True when the caller is the platform super-admin. */
    private function isSuper(Request $request): bool
    {
        return (bool) optional($request->user('api'))->is_super_admin;
    }

    //----------- GET ALL  company --------------\\

    public function index(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Company::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        // Whitelist the sort column/direction (no client-controlled raw identifiers).
        $order = in_array($request->SortField, ['id', 'name', 'phone', 'country', 'email'], true) ? $request->SortField : 'id';
        $dir   = strtolower((string) $request->SortType) === 'asc' ? 'asc' : 'desc';

        $me = $request->user('api');

        $companies = Company::where('deleted_at', '=', null)
            // Tenant isolation: a normal tenant only sees its own company.
            ->when(!$me->is_super_admin, fn ($q) => $q->where('id', $me->company_id))

        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('name', 'LIKE', "%{$request->search}%")
                        ->orWhere('phone', 'LIKE', "%{$request->search}%")
                        ->orWhere('country', 'LIKE', "%{$request->search}%")
                        ->orWhere('email', 'LIKE', "%{$request->search}%");
                });
            });
        $totalRows = $companies->count();
        if($perPage == "-1"){
            $perPage = $totalRows;
        }
        $companies = $companies->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        return response()->json([
            'companies' => $companies,
            'totalRows' => $totalRows,
        ]);
    }

    //----------- Store new Company --------------\\

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Company::class);
        // Creating a company row = provisioning a tenant — super-admin only.
        abort_unless($this->isSuper($request), 403, 'Only the platform administrator can create companies.');

        request()->validate([
            'name'      => 'required|string',
        ]);

        Company::create([
            'name'    => $request['name'],
            'email'   => $request['email'],
            'phone'   => $request['phone'],
            'country' => $request['country'],
        ]);

        return response()->json(['success' => true]);
    }

    //------------ function show -----------\\

    public function show($id){
        //

        }

    //-----------Update Company --------------\\

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Company::class);

        // Tenant isolation: a normal tenant may only update its OWN company.
        $me = $request->user('api');
        abort_unless($this->isSuper($request) || (int) $id === (int) $me->company_id, 403, 'You may only edit your own company.');

        request()->validate([
            'name'      => 'required|string',
        ]);

        Company::whereId($id)->update([
            'name'    => $request['name'],
            'email'   => $request['email'],
            'phone'   => $request['phone'],
            'country' => $request['country'],
        ]);

        return response()->json(['success' => true]);
    }

    //----------- Delete  company --------------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Company::class);
        // Deleting a tenant is a platform operation — super-admin only.
        abort_unless($this->isSuper($request), 403, 'Only the platform administrator can delete companies.');

        Company::whereId($id)->update([
            'deleted_at' => Carbon::now(),
        ]);


        return response()->json(['success' => true]);
    }

    //-------------- Delete by selection  ---------------\\

    public function delete_by_selection(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'delete', Company::class);
        abort_unless($this->isSuper($request), 403, 'Only the platform administrator can delete companies.');

        $selectedIds = $request->selectedIds;
        foreach ($selectedIds as $company_id) {
            Company::whereId($company_id)->update([
                'deleted_at' => Carbon::now(),
            ]);
        }

        return response()->json(['success' => true]);
    }

    //----------- GET ALL  Company --------------\\

    public function Get_all_Company(Request $request)
    {
        $me = $request->user('api');

        $companies = Company::where('deleted_at', '=', null)
        ->when($me && !$me->is_super_admin, fn ($q) => $q->where('id', $me->company_id))
        ->orderBy('id', 'desc')
        ->get(['id','name']);

        return response()->json($companies);
    }

}
