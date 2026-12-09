<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\EcommerceClient;
use App\Models\Setting;
use App\Models\Account;
use App\utils\helpers;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use App\Models\SaleReturn;
use App\Models\PaymentSaleReturns;
use App\Models\Sale;
use App\Models\PaymentSale;
use DB;
use Illuminate\Http\Request;

class ClientController extends BaseController
{

    //------------- Get ALL Customers -------------\\

    public function index(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Client::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = \App\Support\Sort::field($request->SortField);
        $dir = \App\Support\Sort::dir($request->SortType);
        $helpers = new helpers();
        // Filter fields With Params to retrieve
        $columns = array(0 => 'name', 1 => 'code', 2 => 'phone', 3 => 'email');
        $param = array(0 => 'like', 1 => 'like', 2 => 'like', 3 => 'like');
        $data = array();
        $clients = Client::where('deleted_at', '=', null);

        //Multiple Filter
        $Filtred = $helpers->filter($clients, $columns, $param, $request)
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('name', 'LIKE', "%{$request->search}%")
                        ->orWhere('code', 'LIKE', "%{$request->search}%")
                        ->orWhere('phone', 'LIKE', "%{$request->search}%")
                        ->orWhere('email', 'LIKE', "%{$request->search}%");
                });
            });
        $totalRows = $Filtred->count();
        if($perPage == "-1"){
            $perPage = $totalRows;
        }
        $clients = $Filtred->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        foreach ($clients as $client) {

            $client_exist = EcommerceClient::where('client_id', $client->id)->exists();

            if($client_exist){
                $item['client_ecommerce'] = 'yes';
            }else{
                $item['client_ecommerce'] = 'no';
            }

            $item['total_amount'] = DB::table('sales')->tenant()
                ->where('deleted_at', '=', null)
                ->where('statut', 'completed')
                ->where('client_id', $client->id)
                ->sum('GrandTotal');

            $item['total_paid'] = DB::table('sales')->tenant()
                ->where('deleted_at', '=', null)
                ->where('statut', 'completed')
                ->where('client_id', $client->id)
                ->sum('paid_amount');

            $item['due'] = $item['total_amount'] - $item['total_paid'];

            $item['total_amount_return'] = DB::table('sale_returns')->tenant()
                ->where('deleted_at', '=', null)
                ->where('client_id', $client->id)
                ->sum('GrandTotal');

            $item['total_paid_return'] = DB::table('sale_returns')->tenant()
                ->where('sale_returns.deleted_at', '=', null)
                ->where('sale_returns.client_id', $client->id)
                ->sum('paid_amount');

            $item['return_Due'] = $item['total_amount_return'] - $item['total_paid_return'];

            $item['id'] = $client->id;
            $item['name'] = $client->name;
            $item['customer_type'] = $client->customer_type ?: 'retail';
            $item['phone'] = $client->phone;
            $item['tax_number'] = $client->tax_number;
            $item['code'] = $client->code;
            $item['email'] = $client->email;
            $item['country'] = $client->country;
            $item['city'] = $client->city;
            $item['adresse'] = $client->adresse;
            $data[] = $item;
        }

        $company_info = Setting::where('deleted_at', '=', null)->first();
        $accounts = Account::where('deleted_at', '=', null)->orderBy('id', 'desc')->get(['id','account_name']);

        $clientsWithoutEcommerce = \App\Models\Client::whereNotIn('id', function($query){
            $query->select('client_id')->from('ecommerce_clients');
        })->count();

        $module_name = config('store.name');
        
        return response()->json([
            'clients' => $data,
            'company_info' => $company_info,
            'totalRows' => $totalRows,
            'clients_without_ecommerce' => $clientsWithoutEcommerce,
            'module_name' => $module_name,
            'accounts' => $accounts,
        ]);
    }

    //------------- Store new Customer -------------\\

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Client::class);

        $this->validate($request, [
            'name' => 'required',
            ]
        );

        // Preserve a provided code (desktop→cloud replay) so the row keeps its stable natural
        // key across systems; otherwise mint a fresh one as before.
        $client = Client::create([
            'name' => $request['name'],
            'customer_type' => $request['customer_type'] === 'wholesale' ? 'wholesale' : 'retail',
            'code' => $request->filled('code') ? $request['code'] : $this->getNumberOrder(),
            'adresse' => $request['adresse'],
            'phone' => $request['phone'],
            'email' => $request['email'],
            'country' => $request['country'],
            'city' => $request['city'],
            'tax_number' => $request['tax_number'],
        ]);

        // DESKTOP→CLOUD: queue this new client (offline/sync_ops → OfflineEntities 'client').
        if (\App\Models\SyncOutbox::captureEnabled()) {
            $payload = $request->all();
            $payload['code'] = $client->code;
            \App\Models\SyncOutbox::record('client', $payload, $client->company_id, $client->id, $client->code);
        }

        // Return the new client so callers (e.g. the Quick Sale "add customer" popup) can add it
        // to their dropdown and select it immediately, without a full reload.
        return response()->json([
            'success'       => true,
            'id'            => $client->id,
            'name'          => $client->name,
            'customer_type' => $client->customer_type ?: 'retail',
            'code'          => $client->code,
        ]);
    }

    //------------ function show -----------\\

    public function show($id){
        //
        
    }

    //------------- Update Customer -------------\\

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Client::class);
        
        $this->validate($request, [
            'name' => 'required',
            ]
        );

        Client::whereId($id)->update([
            'name' => $request['name'],
            'customer_type' => $request['customer_type'] === 'wholesale' ? 'wholesale' : 'retail',
            'adresse' => $request['adresse'],
            'phone' => $request['phone'],
            'email' => $request['email'],
            'country' => $request['country'],
            'city' => $request['city'],
            'tax_number' => $request['tax_number'],
        ]);

        // DESKTOP→CLOUD: queue this edit as an 'update' op; sync_ops resolves the target by code.
        if (\App\Models\SyncOutbox::captureEnabled()) {
            $payload = $request->all();
            $payload['code'] = \App\Models\Client::withoutGlobalScopes()->where('id', $id)->value('code');
            \App\Models\SyncOutbox::record('client', $payload, optional($request->user('api'))->company_id, $id, $payload['code'], 'update');
        }

        return response()->json(['success' => true]);

    }

    //------------- delete client -------------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Client::class);

        $name = Client::where('id', $id)->value('name');
        Client::whereId($id)->update([
            'deleted_at' => Carbon::now(),
        ]);
        \App\Models\SyncOutbox::captureDelete('client', $id); // DESKTOP→CLOUD soft-delete
        \App\Models\ActivityLog::record('customer.delete', 'Deleted customer ' . ($name ?: ('#' . $id)), 'client', $id, true);
        return response()->json(['success' => true]);
    }

    //-------------- Delete by selection  ---------------\\

    public function delete_by_selection(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Client::class);
        $selectedIds = $request->selectedIds;

        foreach ($selectedIds as $Client_id) {
            Client::whereId($Client_id)->update([
                'deleted_at' => Carbon::now(),
            ]);
        }
        return response()->json(['success' => true]);
    }


    //------------- get Number Order Customer -------------\\

    public function getNumberOrder()
    {
        $last = DB::table('clients')->tenant()->latest('id')->first();

        if ($last) {
            $code = $last->code + 1;
        } else {
            $code = 1;
        }
        return $code;
    }

    //------------- Get Clients Without Paginate -------------\\

    public function Get_Clients_Without_Paginate(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Client::class);
        $clients = Client::where('deleted_at', '=', null)->get(['id', 'name', 'customer_type']);
        return response()->json($clients);
    }

    //------------- Get Clients get_client_store_data Paginate -------------\\

    public function get_client_store_data(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', Client::class);
        $client = EcommerceClient::where('client_id', $id)->first();

        // Clean 404 instead of a 500 when this customer has no e-commerce record.
        if (!$client) {
            return response()->json(['message' => 'No e-commerce account for this customer.'], 404);
        }

        $data['id']        = $client->id;
        $data['client_id'] = $client->client_id;
        $item['name']      = $client->username;
        $data['email']     = $client->email;
        $data['NewPassword']     = NULL;

        return response()->json($data);
    }



     // import clients
     public function import_clients(Request $request)
     {
         $this->authorizeForUser($request->user('api'), 'create', Client::class);

         ini_set('max_execution_time', 600); //600 seconds = 10 minutes

         $file = $request->file('clients');
         $ext = pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION);
         if ($ext != 'csv') {
             return response()->json([
                 'msg' => 'must be in csv format',
                 'status' => false,
             ]);
         } else {
             $data = [];
             $rowcount = 0;
             if (($handle = fopen($file->getPathname(), "r")) !== false) {
                 $max_line_length = defined('MAX_LINE_LENGTH') ? MAX_LINE_LENGTH : 10000;
                 $header = fgetcsv($handle, $max_line_length, ';'); // Use semicolon as the delimiter
             
                 // Process the header row
                 $escapedHeader = [];
                 foreach ($header as $key => $value) {
                     $lheader = strtolower($value);
                     $escapedItem = preg_replace('/[^a-z]/', '', $lheader);
                     $escapedHeader[] = $escapedItem;
                 }
             
                 $header_colcount = count($header);
                 while (($row = fgetcsv($handle, $max_line_length, ';')) !== false) { // Use semicolon as the delimiter
                     $row_colcount = count($row);
                     if ($row_colcount == $header_colcount) {
                         // Replace empty values with null
                         $row = array_map(function($value) {
                             return $value === '' ? null : $value;
                         }, $row);
                         
                         $entry = array_combine($escapedHeader, $row);
                         $data[] = $entry;
                     } else {
                         return null;
                     }
                     $rowcount++;
                 }
                 fclose($handle);
             } else {
                 return null;
             }
             
 
             $cleanedData = [];
 
             foreach ($data as $row) {
                 $cleanedRow = [];
                 foreach ($row as $key => $value) {
                     $cleanedKey = trim($key);
                     $cleanedRow[$cleanedKey] = $value;
                 }
                 $cleanedData[] = $cleanedRow;
             }
         
            
             $rules = array('name' => 'required');
 
             //-- Create New Client
             foreach ($cleanedData as $key => $value) {
                 $input['name'] = $value['name'];
 
                 $validator = Validator::make($input, $rules);
                 if (!$validator->fails()) {
                     
                     Client::create([
                         'name' => $value['name'],
                         'code' => $this->getNumberOrder(),
                         'adresse' => $value['adresse'] == '' ? null : $value['adresse'],
                         'phone' => $value['phone'] == '' ? null : $value['phone'],
                         'email' => $value['email'] == '' ? null : $value['email'],
                         'country' => $value['country'] == '' ? null : $value['country'],
                         'city' => $value['city'] == '' ? null : $value['city'],
                         'tax_number' => $value['taxnumber'] == '' ? null : $value['taxnumber'],
                     ]);
 
                 }
                
 
             }
 
             return response()->json([
                 'status' => true,
             ], 200);
         }
 
     }
 


    //------------- Customers with pending credit (udhaar) -------------\\
    // One row per customer who still owes money on completed CREDIT sales
    // (payment_statut unpaid/partial). due = SUM(GrandTotal) - SUM(paid_amount) over
    // those sales. Powers the "Pending credit" popup on Quick Sale + the Sales list.
    // One grouped query (no N+1), tenant-scoped, biggest debtors first.
    public function pending_dues(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Client::class);

        $rows = DB::table('sales')->tenant()
            ->where('deleted_at', '=', null)
            ->where('statut', 'completed')
            ->whereIn('payment_statut', ['unpaid', 'partial'])
            ->groupBy('client_id')
            ->havingRaw('SUM(GrandTotal) - SUM(paid_amount) > 0.009')
            ->select(
                'client_id',
                DB::raw('SUM(GrandTotal) as total_amount'),
                DB::raw('SUM(paid_amount) as total_paid'),
                DB::raw('COUNT(*) as pending_count'),
                DB::raw('MAX(date) as last_sale')
            )
            ->get();

        // NOTE: Client has a `deleted_at` column but NO SoftDeletes global scope, so a
        // deleted customer is only hidden when we filter it out explicitly (the Customers
        // list does the same). Without this a deleted debtor would still show here.
        $clients = Client::whereIn('id', $rows->pluck('client_id')->all())
            ->where('deleted_at', '=', null)
            ->get(['id', 'name', 'phone', 'code'])->keyBy('id');

        // Invoice numbers of each customer's pending bills, so the page can also search by invoice #.
        $refRows = DB::table('sales')->tenant()
            ->where('deleted_at', '=', null)
            ->where('statut', 'completed')
            ->whereIn('payment_statut', ['unpaid', 'partial'])
            ->whereRaw('(GrandTotal - paid_amount) > 0.009')
            ->whereIn('client_id', $rows->pluck('client_id')->all())
            ->get(['client_id', 'Ref']);
        $refsByClient = [];
        foreach ($refRows as $rr) { $refsByClient[$rr->client_id][] = $rr->Ref; }

        $data = [];
        foreach ($rows as $r) {
            $client = $clients->get($r->client_id);
            if (!$client) continue;   // deleted/orphaned customer — skip
            $data[] = [
                'id'            => $r->client_id,
                'name'          => $client->name,
                'phone'         => $client->phone,
                'code'          => $client->code,
                'due'           => round($r->total_amount - $r->total_paid, 2),
                'pending_count' => (int) $r->pending_count,
                'last_sale'     => $r->last_sale,
                'invoices'      => $refsByClient[$r->client_id] ?? [],
            ];
        }

        // Biggest debtors first.
        usort($data, function ($a, $b) { return $b['due'] <=> $a['due']; });

        return response()->json([
            'success'   => true,
            'clients'   => $data,
            'count'     => count($data),
            'total_due' => round(array_sum(array_column($data, 'due')), 2),
        ]);
    }

    //------------- One customer's pending credit bills (the breakdown behind their due) -------------\\
    public function pending_sales(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', Client::class);

        $client = Client::where('id', $id)->where('deleted_at', '=', null)->first(['id', 'name', 'phone', 'code']);

        $sales = DB::table('sales')->tenant()
            ->where('deleted_at', '=', null)
            ->where('client_id', $id)
            ->where('statut', 'completed')
            ->whereIn('payment_statut', ['unpaid', 'partial'])
            ->whereRaw('(GrandTotal - paid_amount) > 0.009')
            ->orderBy('date', 'desc')
            ->get(['id', 'Ref', 'date', 'GrandTotal', 'paid_amount', 'payment_statut']);

        $rows = $sales->map(function ($s) {
            return [
                'id'     => $s->id,
                'Ref'    => $s->Ref,
                'date'   => $s->date,
                'total'  => round($s->GrandTotal, 2),
                'paid'   => round($s->paid_amount, 2),
                'due'    => round($s->GrandTotal - $s->paid_amount, 2),
                'status' => $s->payment_statut,
            ];
        })->values();

        return response()->json([
            'success'   => true,
            'client'    => $client,
            'rows'      => $rows,
            'total_due' => round($rows->sum('due'), 2),
        ]);
    }

     //------------- clients_pay_due -------------\\

     public function clients_pay_due(Request $request)
     {
         $this->authorizeForUser($request->user('api'), 'pay_due', Client::class);
        
         if($request['amount'] > 0){
            $client_sales_due = Sale::where('deleted_at', '=', null) 
            ->where('statut', 'completed')
            ->where([
                ['payment_statut', '!=', 'paid'],
                ['client_id', $request->client_id]
            ])->get();

            $paid_amount_total = $request->amount;
            $affectedSaleIds = [];

            foreach($client_sales_due as $key => $client_sale){
                if($paid_amount_total == 0)
                break;
                $due = $client_sale->GrandTotal  - $client_sale->paid_amount;

                if($paid_amount_total >= $due){
                    $amount = $due;
                    $payment_status = 'paid';
                }else{
                    $amount = $paid_amount_total;
                    $payment_status = 'partial';
                }

                $payment_sale = new PaymentSale();
                $payment_sale->sale_id = $client_sale->id;
                $payment_sale->account_id =  $request['account_id']?$request['account_id']:NULL;
                $payment_sale->Ref = app('App\Http\Controllers\PaymentSalesController')->getNumberOrder();
                $payment_sale->date = Carbon::now();
                $payment_sale->Reglement = $request['Reglement'];
                $payment_sale->montant = $amount;
                $payment_sale->change = 0;
                $payment_sale->notes = $request['notes'];
                $payment_sale->user_id = Auth::user()->id;
                $payment_sale->save();

                $account = Account::where('id', $request['account_id'])->exists();

                if ($account) {
                    // Account exists, perform the update
                    $account = Account::find($request['account_id']);
                    $account->update([
                        'balance' => $account->balance + $amount,
                    ]);
                }

                $client_sale->paid_amount += $amount;
                $client_sale->payment_statut = $payment_status;
                $client_sale->save();

                $affectedSaleIds[] = $client_sale->id;
                $paid_amount_total -= $amount;
            }

            // Keep each credit sale's auto-invoice proof in sync with the new paid/remaining
            // (only for sales that already have an auto invoice; manual photos are untouched).
            foreach (array_unique($affectedSaleIds) as $sid) {
                \App\Support\CreditInvoice::refreshIfExists('sale', (int) $sid, Auth::id());
            }
        }

         return response()->json(['success' => true]);

     }

    //------------- clients_pay_sale_return_due -------------\\

    public function pay_sale_return_due(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'pay_sale_return_due', Client::class);
        
        if($request['amount'] > 0){
            $client_sell_return_due = SaleReturn::where('deleted_at', '=', null)
            ->where([
                ['payment_statut', '!=', 'paid'],
                ['client_id', $request->client_id]
            ])->get();

            $paid_amount_total = $request->amount;

            foreach($client_sell_return_due as $key => $client_sale_return){
                if($paid_amount_total == 0)
                break;
                $due = $client_sale_return->GrandTotal  - $client_sale_return->paid_amount;

                if($paid_amount_total >= $due){
                    $amount = $due;
                    $payment_status = 'paid';
                }else{
                    $amount = $paid_amount_total;
                    $payment_status = 'partial';
                }

                $payment_sale_return = new PaymentSaleReturns();
                $payment_sale_return->sale_return_id = $client_sale_return->id;
                $payment_sale_return->account_id =  $request['account_id']?$request['account_id']:NULL;
                $payment_sale_return->Ref = app('App\Http\Controllers\PaymentSaleReturnsController')->getNumberOrder();
                $payment_sale_return->date = Carbon::now();
                $payment_sale_return->Reglement = $request['Reglement'];
                $payment_sale_return->montant = $amount;
                $payment_sale_return->change = 0;
                $payment_sale_return->notes = $request['notes'];
                $payment_sale_return->user_id = Auth::user()->id;
                $payment_sale_return->save();

                $account = Account::where('id', $request['account_id'])->exists();

                if ($account) {
                    // Account exists, perform the update
                    $account = Account::find($request['account_id']);
                    $account->update([
                        'balance' => $account->balance - $amount,
                    ]);
                }

                $client_sale_return->paid_amount += $amount;
                $client_sale_return->payment_statut = $payment_status;
                $client_sale_return->save();

                $paid_amount_total -= $amount;
            }
        }
        
        return response()->json(['success' => true]);

    }

}
