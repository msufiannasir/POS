<?php

namespace App\Http\Controllers;
use Twilio\Rest\Client as Client_Twilio;
use GuzzleHttp\Client as Client_guzzle;
use App\Models\SMSMessage;
use Infobip\Api\SendSmsApi;
use Infobip\Configuration;
use Infobip\Model\SmsAdvancedTextualRequest;
use Infobip\Model\SmsDestination;
use Infobip\Model\SmsTextualMessage;
use Illuminate\Support\Str;
use App\Models\EmailMessage;
use App\Mail\CustomEmail;
use App\Models\Account;

use App\Mail\SaleMail;
use App\Models\Client;
use App\Models\Unit;
use App\Models\PaymentSale;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\sms_gateway;
use App\Models\Role;
use App\Models\SaleReturn;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\Setting;
use App\Models\PosSetting;
use App\Models\User;
use App\Models\UserWarehouse;
use App\Models\Warehouse;
use App\utils\helpers;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Stripe;
use App\Models\PaymentWithCreditCard;
use DB;
use PDF;
use ArPHP\I18N\Arabic;

class SalesController extends BaseController
{

    //------------- GET ALL SALES -----------\\

    public function index(request $request)
    {
        // dd($request);
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);

        // Retention: delete stored invoice PDF copies older than 30 days (once/day — the Hostinger
        // cron is empty, so the scheduled invoices:purge wouldn't fire on its own). The invoice
        // always re-generates from the sale, so nothing is lost and the server's disk stays flat.
        \App\Support\SaleInvoicePurge::runOncePerDay();

        $role = Auth::user()->roles()->first();
        $view_records = Role::findOrFail($role->id)->inRole('record_view');
        // How many items do you want to display.
        $perPage = $request->limit;

        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = \App\Support\Sort::field($request->SortField);
        $dir = \App\Support\Sort::dir($request->SortType);
        $helpers = new helpers();
        // Filter fields With Params to retrieve
        $param = array(
            0 => 'like',
            1 => 'like',
            2 => '=',
            3 => 'like',
            4 => '=',
            5 => '=',
            6 => 'like',
            7 => '=',  // Extreme Performance
        );
        $columns = array(
            0 => 'Ref',
            1 => 'statut',
            2 => 'client_id',
            3 => 'payment_statut',
            4 => 'warehouse_id',
            5 => 'date',
            6 => 'shipping_status',
            7 => 'customer_phone',   // Extreme Performance
        );
        $data = array();

        // Check If User Has Permission View  All Records
        $Sales = Sale::with(['facture', 'client', 'warehouse',
                // "Added by" is attribution for a sale the caller can already see. Load the
                // creator WITHOUT the company scope so sales created by the platform
                // super-admin (company_id = NULL) still resolve their name instead of coming
                // back null — a null here used to 500 the whole list ("No data for table").
                'user' => function ($q) { $q->withoutGlobalScope('company'); }])
            ->where('deleted_at', '=', null)
            ->where(function ($query) use ($view_records) {
                if (!$view_records) {
                    return $query->where(function($q) {
                        $q->where('user_id', '=', Auth::user()->id)
                          ->orWhere('is_public', '=', true);   // Extreme Performance
                    });
                }
            });
        //Multiple Filter
        $Filtred = $helpers->filter($Sales, $columns, $param, $request)
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")          // invoice number
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('GrandTotal', $request->search)
                        ->orWhere('payment_statut', 'like', "%{$request->search}%")
                        ->orWhere('shipping_status', 'like', "%{$request->search}%")
                        ->orWhere('customer_name', 'LIKE', "%{$request->search}%")       // name typed on the sale
                        ->orWhere('customer_phone', 'LIKE', "%{$request->search}%")      // phone typed on the sale
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('client', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%")        // linked customer name
                                  ->orWhere('phone', 'LIKE', "%{$request->search}%")     // linked customer mobile
                                  ->orWhere('code', 'LIKE', "%{$request->search}%");     // linked customer code
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $Filtred->count();
        if($perPage == "-1"){
            $perPage = $totalRows;
        }
        
         // Extreme Performance
        // If you want to show sales in a random order, use inRandomOrder() instead of orderBy
        
        $Sales = $Filtred->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            // ->inRandomOrder()
            ->get();
            
             // Extreme Performance

        foreach ($Sales as $Sale) {
            
            $item['id'] = $Sale['id'];
            $item['date'] = $Sale['date'];
            $item['Ref'] = $Sale['Ref'];
            // Null-safe: a missing/scoped-out relation must never 500 the whole list.
            $item['created_by'] = optional($Sale->user)->username;
            $item['sold_by_label'] = $Sale['sold_by_label'] ?: '';   // e.g. "📱 Hamza" for a mobile sale
            $item['statut'] = $Sale['statut'];
            $item['shipping_status'] =  $Sale['shipping_status'];
            $item['discount'] = $Sale['discount'];
            $item['shipping'] = $Sale['shipping'];
            $item['customer_phone'] = $Sale['customer_phone'];   // Extreme Performance
            $item['customer_name'] = $Sale['customer_name'];
            $item['warehouse_name'] = optional($Sale->warehouse)->name;
            $item['client_id'] = optional($Sale->client)->id;
            $item['client_name'] = optional($Sale->client)->name;
            $item['client_email'] = optional($Sale->client)->email;
            $item['client_tele'] = optional($Sale->client)->phone;
            $item['client_code'] = optional($Sale->client)->code;
            $item['client_adr'] = optional($Sale->client)->adresse;
            $item['GrandTotal'] = number_format($Sale['GrandTotal'], 2, '.', '');
            $item['paid_amount'] = number_format($Sale['paid_amount'], 2, '.', '');
            $item['due'] = number_format($item['GrandTotal'] - $item['paid_amount'], 2, '.', '');
            $item['payment_status'] = $Sale['payment_statut'];

            if (SaleReturn::where('sale_id', $Sale['id'])->where('deleted_at', '=', null)->exists()) {
                $sellReturn = SaleReturn::where('sale_id', $Sale['id'])->where('deleted_at', '=', null)->first();
                $item['salereturn_id'] = $sellReturn->id;
                $item['sale_has_return'] = 'yes';
            }else{
                $item['sale_has_return'] = 'no';
            }
            
            $data[] = $item;
        }
        
        $stripe_key = config('app.STRIPE_KEY');
        $customers = client::where('deleted_at', '=', null)->get(['id', 'name']);
        $accounts = Account::where('deleted_at', '=', null)->orderBy('id', 'desc')->get(['id','account_name']);

       //get warehouses assigned to user
       $user_auth = auth()->user();
       if($user_auth->is_all_warehouses){
           $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
       }else{
           $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
           $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
       }

        return response()->json([
            'stripe_key' => $stripe_key,
            'totalRows' => $totalRows,
            'sales' => $data,
            'customers' => $customers,
            'warehouses' => $warehouses,
            'accounts' => $accounts,
        ]);
    }

    //------------- STORE NEW SALE-----------\\

    public function store(Request $request)
    {
        // dd($request);

        $this->authorizeForUser($request->user('api'), 'create', Sale::class);

        request()->validate([
            'client_id' => 'required',
            'warehouse_id' => 'required',
            'description_of_work' => 'nullable|string',  // Extreme Performance
        ]);

        \DB::transaction(function () use ($request) {
            // Derive the tenant from the warehouse when the super-admin has no site
            // selected, so the sale header AND its line items get a real company_id
            // (otherwise the tenant scope hides them once a site is selected). No-op
            // for normal tenant users.
            \App\Support\Tenant::ensureBoundFromWarehouse($request->warehouse_id);
            // Shop setting: when ON, a sale may exceed stock (stock goes negative). Default OFF.
            $allowNegativeStock = (bool) \App\Models\PosSetting::current()->allow_negative_stock;

            $helpers = new helpers();
            $order = new Sale;

            $order->is_pos = 0;
            $order->date = $request->date;
            $order->Ref = $this->getNumberOrder();
            $order->client_id = $request->client_id;
            // Extreme Performance
            $order->customer_name = $request->customer_name;
            $order->customer_phone = $request->customer_phone;
            $order->note = $request->note;
            $order->customer_address = $request->customer_address;
            $order->engine_no = $request->engine_no;
            $order->kilometer = $request->kilometer;
            $order->color = $request->color;
            $order->chasis_vin = $request->chasis_vin;
            $order->discount_percentage = $request->discount_percentage;
            // Extreme Performance
            $order->GrandTotal = $request->GrandTotal;
            $order->warehouse_id = $request->warehouse_id;
            $order->tax_rate = $request->tax_rate;
            $order->TaxNet = $request->TaxNet;
            $order->discount = $request->discount;
            $order->shipping = $request->shipping;
            $order->statut = $request->statut;
            $order->payment_statut = 'unpaid';
            $order->notes = $request->notes;
            $order->user_id = Auth::user()->id;
            // Extreme Performance
            $order->reg_no = $request->reg_no;
            $order->make_model = $request->make_model;
            $order->is_public = $request->has('is_public') ? $request->is_public : 0;  // Extreme Performance
        //    dd($order);
            $order->save();
            // dd($order->id);
            $data = $request['details'];
            // dd($data);
            // SECURITY/INTEGRITY: recompute every line total server-side so a buggy
            // or tampered client cannot store an arbitrary amount. $serverLineSum is
            // the authoritative pre-order-discount subtotal used to validate GrandTotal.
            $serverLineSum = 0;
            foreach ($data as $key => $value) {
                $unit = Unit::where('id', $value['sale_unit_id'])
                    ->first();
                // SECURITY: a sale line's product MUST belong to the selling company —
                // blocks a cross-tenant sale from a leaked/crafted cart.
                $prodCompany = \App\Models\Product::withoutGlobalScopes()->where('id', $value['product_id'])->value('company_id');
                if ($prodCompany !== null && (int) $prodCompany !== (int) $order->company_id) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'product' => 'A product in this sale does not belong to your company and cannot be sold.',
                    ]);
                }
                $lineTotal = $this->recomputeLineTotal($value);
                $serverLineSum += $lineTotal;
                $orderDetails[] = [
                    // Bulk insert() bypasses BelongsToCompany's auto-stamp — set company_id
                    // from the parent sale so the tenant scope keeps these line items.
                    'company_id'   => $order->company_id,
                    'date'         => $request->date,
                    'sale_id'      => $order->id,
                    'sale_unit_id' => $value['sale_unit_id']?$value['sale_unit_id']:NULL,
                    'quantity'     => $value['quantity'],
                    'price'        => $value['Unit_price'],
                    'TaxNet'       => $value['tax_percent'],
                    'tax_method'   => $value['tax_method'],
                    'discount'     => $value['discount'],
                    'discount_method'    => $value['discount_Method'],
                    'product_id'         => $value['product_id'],
                    'product_variant_id' => $value['product_variant_id']?$value['product_variant_id']:NULL,
                    'total'              => $lineTotal,
                    'imei_number'        => $value['imei_number'],
                // 'description_of_work'  => $value['description_of_work'],   // Extreme Performance
                    'description_of_work' => $value['description_of_work'] ?? ''
                ];


                if ($order->statut == "completed") {
                    // Lock the stock row inside this transaction so two concurrent
                    // sales of the same product can't both read the old qty and lose
                    // a decrement (race). Variant-aware.
                    $pw_query = product_warehouse::where('deleted_at', '=', null)
                        ->where('warehouse_id', $order->warehouse_id)
                        ->where('product_id', $value['product_id']);
                    if ($value['product_variant_id'] !== null) {
                        $pw_query->where('product_variant_id', $value['product_variant_id']);
                    }
                    $product_warehouse = $pw_query->lockForUpdate()->first();

                    if ($unit && $product_warehouse) {
                        $qte_change = ($unit->operator == '/')
                            ? $value['quantity'] / $unit->operator_value
                            : $value['quantity'] * $unit->operator_value;

                        // Oversell guard: never let a completed sale drive stock negative —
                        // UNLESS the shop enabled "Allow Negative Stock / Sales" (then stock may
                        // go negative). Default behaviour (OFF) is unchanged.
                        if (!$allowNegativeStock && ($qte_change - $product_warehouse->qte > 1e-6)) {
                            $prod = \App\Models\Product::find($value['product_id']);
                            $pname = $prod ? $prod->name : ('#' . $value['product_id']);
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'stock' => 'Not enough stock for "' . $pname . '" (available ' . $product_warehouse->qte . ').',
                            ]);
                        }

                        $product_warehouse->qte -= $qte_change;
                        $product_warehouse->save();
                    }
                }
            }
            SaleDetail::insert($orderDetails);

            // INTEGRITY: validate the client GrandTotal against a server recompute.
            // orderDiscount = fixed amount + percentage of the line subtotal (both
            // supported; screens use one or the other or both). Tolerance covers the
            // POS Math.ceil round-up plus float rounding. On mismatch we reject rather
            // than silently persist a wrong total.
            $discPct  = min(max((float) $request->discount_percentage, 0), 100);
            $discAmt  = max((float) $request->discount, 0) + ($serverLineSum * $discPct / 100);
            $afterDisc = max($serverLineSum - $discAmt, 0);
            $serverTaxNet = $afterDisc * ((float) $request->tax_rate) / 100;
            $serverGrand  = $afterDisc + $serverTaxNet + (float) $request->shipping;
            $clientGrand  = (float) $request->GrandTotal;
            if ($clientGrand < 0 || abs($clientGrand - $serverGrand) > 2.0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'GrandTotal' => 'Total mismatch: expected ' . round($serverGrand, 2) . ' but received ' . round($clientGrand, 2) . '.',
                ]);
            }

            $role = Auth::user()->roles()->first();
            $view_records = Role::findOrFail($role->id)->inRole('record_view');

            if ($request->payment['status'] != 'pending') {
                $sale = Sale::findOrFail($order->id);
                // Check If User Has Permission view All Records
                if (!$view_records) {
                    // Check If User->id === sale->id
                    $this->authorizeForUser($request->user('api'), 'check_record', $sale);
                }


                try {

                    $total_paid = $sale->paid_amount + $request['amount'];
                    $due = $sale->GrandTotal - $total_paid;
                    
                    if ($due === 0.0 || $due < 0.0) {
                        $payment_statut = 'paid';
                    } else if ($due != $sale->GrandTotal) {
                        $payment_statut = 'partial';
                    } else if ($due == $sale->GrandTotal) {
                        $payment_statut = 'unpaid';
                    }
                    
                    if($request['amount'] > 0 && $request->payment['status'] != 'pending'){
                        if ($request->payment['Reglement'] == 'credit card') {
                            $Client = Client::whereId($request->client_id)->first();
                            Stripe\Stripe::setApiKey(config('app.STRIPE_SECRET'));
    
                            // Check if the payment record exists
                            $PaymentWithCreditCard = PaymentWithCreditCard::where('customer_id', $request->client_id)->first();
                            if (!$PaymentWithCreditCard) {
    
                                // Create a new customer and charge the customer with a new credit card
                                $customer = \Stripe\Customer::create([
                                    'source' => $request->token,
                                    'email'  => $Client->email,
                                    'name'   => $Client->name,
                                ]);
    
                                // Charge the Customer instead of the card:
                                $charge = \Stripe\Charge::create([
                                    'amount'   => $request['amount'] * 100,
                                    'currency' => 'usd',
                                    'customer' => $customer->id,
                                ]);
                                $PaymentCard['customer_stripe_id'] = $customer->id;
    
                            // Check if the payment record not exists
                            } else {
    
                                 // Retrieve the customer ID and card ID
                                $customer_id = $PaymentWithCreditCard->customer_stripe_id;
                                $card_id = $request->card_id;
    
                                // Charge the customer with the new credit card or the selected card
                                if ($request->is_new_credit_card || $request->is_new_credit_card == 'true' || $request->is_new_credit_card === 1) {
                                    // Retrieve the customer
                                    $customer = \Stripe\Customer::retrieve($customer_id);
    
                                    // Create New Source
                                    $card = \Stripe\Customer::createSource(
                                        $customer_id,
                                        [
                                          'source' => $request->token,
                                        ]
                                      );
    
                                    $charge = \Stripe\Charge::create([
                                        'amount'   => $request['amount'] * 100,
                                        'currency' => 'usd',
                                        'customer' => $customer_id,
                                        'source'   => $card->id,
                                    ]);
                                    $PaymentCard['customer_stripe_id'] = $customer_id;
    
                                } else {
                                    $charge = \Stripe\Charge::create([
                                        'amount'   => $request['amount'] * 100,
                                        'currency' => 'usd',
                                        'customer' => $customer_id,
                                        'source'   => $card_id,
                                    ]);
                                    $PaymentCard['customer_stripe_id'] = $customer_id;
                                }
                            }
    
                            $PaymentSale            = new PaymentSale();
                            $PaymentSale->sale_id   = $order->id;
                            $PaymentSale->Ref       = app('App\Http\Controllers\PaymentSalesController')->getNumberOrder();
                            $PaymentSale->date      = Carbon::now();
                            $PaymentSale->Reglement = $request->payment['Reglement'];
                            $PaymentSale->montant   = $request['amount'];
                            $PaymentSale->change    = $request['change'];
                            $PaymentSale->notes     = NULL;
                            $PaymentSale->user_id   = Auth::user()->id;
                            $PaymentSale->account_id   = $request->payment['account_id']?$request->payment['account_id']:NULL;
                            $PaymentSale->save();

                            $account = Account::where('id', $request->payment['account_id'])->exists();

                            if ($account) {
                                // Account exists, perform the update
                                $account = Account::find($request->payment['account_id']);
                                $account->update([
                                    'balance' => $account->balance + $request['amount'],
                                ]);
                            }
    
                            $sale->update([
                                'paid_amount'    => $total_paid,
                                'payment_statut' => $payment_statut,
                            ]);
    
                            $PaymentCard['customer_id'] = $request->client_id;
                            $PaymentCard['payment_id']  = $PaymentSale->id;
                            $PaymentCard['charge_id']   = $charge->id;
                            PaymentWithCreditCard::create($PaymentCard);
    
                            // Paying Method Cash
                        } else {
    
                            PaymentSale::create([
                                'sale_id' => $order->id,
                                'Ref' => app('App\Http\Controllers\PaymentSalesController')->getNumberOrder(),
                                'date' => Carbon::now(),
                                'account_id' => $request->payment['account_id']?$request->payment['account_id']:NULL,
                                'Reglement' => $request->payment['Reglement'],
                                'montant' => $request['amount'],
                                'change' => $request['change'],
                                'notes' => NULL,
                                'user_id' => Auth::user()->id,
                            ]);

                            $account = Account::where('id', $request->payment['account_id'])->exists();

                            if ($account) {
                                // Account exists, perform the update
                                $account = Account::find($request->payment['account_id']);
                                $account->update([
                                    'balance' => $account->balance + $request['amount'],
                                ]);
                            }
    
                            $sale->update([
                                'paid_amount' => $total_paid,
                                'payment_statut' => $payment_statut,
                            ]);
                        }
    
                    }
                } catch (Exception $e) {
                    return response()->json(['message' => $e->getMessage()], 500);
                }
                
            }

        }, 10);

        return response()->json(['success' => true]);
    }


    //------------- UPDATE SALE -----------

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Sale::class);

        request()->validate([
            'warehouse_id' => 'required',
            'client_id' => 'required',
        ]);

        \DB::transaction(function () use ($request, $id) {

            $role = Auth::user()->roles()->first();
            $view_records = Role::findOrFail($role->id)->inRole('record_view');
            $current_Sale = Sale::findOrFail($id);
            
            if (SaleReturn::where('sale_id', $id)->where('deleted_at', '=', null)->exists()) {
                return response()->json(['success' => false , 'Return exist for the Transaction' => false], 403);
            }else{
                // Check If User Has Permission view All Records
                if (!$view_records) {
                    // Check If User->id === Sale->id
                    $this->authorizeForUser($request->user('api'), 'check_record', $current_Sale);
                }
                $old_sale_details = SaleDetail::where('sale_id', $id)->get();
                $new_sale_details = $request['details'];
                $length = sizeof($new_sale_details);

                // Get Ids for new Details
                $new_products_id = [];
                foreach ($new_sale_details as $new_detail) {
                    $new_products_id[] = $new_detail['id'];
                }

                // Init Data with old Parametre
                $old_products_id = [];
                foreach ($old_sale_details as $key => $value) {
                    $old_products_id[] = $value->id;
                    
                    //check if detail has sale_unit_id Or Null
                    if($value['sale_unit_id'] !== null){
                        $old_unit = Unit::where('id', $value['sale_unit_id'])->first();
                    }else{
                        $product_unit_sale_id = Product::with('unitSale')
                        ->where('id', $value['product_id'])
                        ->first();

                        if($product_unit_sale_id['unitSale']){
                            $old_unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                        } else {
                            $old_unit = NULL;
                        }
                    }

                    if ($current_Sale->statut == "completed") {

                        if ($value['product_variant_id'] !== null) {
                            $product_warehouse = product_warehouse::where('deleted_at', '=', null)
                                ->where('warehouse_id', $current_Sale->warehouse_id)
                                ->where('product_id', $value['product_id'])
                                ->where('product_variant_id', $value['product_variant_id'])
                                ->first();

                            if ($product_warehouse && $old_unit) {
                                if ($old_unit->operator == '/') {
                                    $product_warehouse->qte += $value['quantity'] / $old_unit->operator_value;
                                } else {
                                    $product_warehouse->qte += $value['quantity'] * $old_unit->operator_value;
                                }
                                $product_warehouse->save();
                            }

                        } else {
                            $product_warehouse = product_warehouse::where('deleted_at', '=', null)
                                ->where('warehouse_id', $current_Sale->warehouse_id)
                                ->where('product_id', $value['product_id'])
                                ->first();
                            if ($product_warehouse && $old_unit) {
                                if ($old_unit->operator == '/') {
                                    $product_warehouse->qte += $value['quantity'] / $old_unit->operator_value;
                                } else {
                                    $product_warehouse->qte += $value['quantity'] * $old_unit->operator_value;
                                }
                                $product_warehouse->save();
                            }
                        }
                    }
                    // Delete Detail
                    if (!in_array($old_products_id[$key], $new_products_id)) {
                        $SaleDetail = SaleDetail::findOrFail($value->id);
                        $SaleDetail->delete();
                    }
                }


                // Update Data with New request
                foreach ($new_sale_details as $prd => $prod_detail) {

                    $get_type_product = Product::where('id', $prod_detail['product_id'])->first()->type;

                    $unit_prod = null;
                    
                    // Get unit if sale_unit_id is provided
                    if($prod_detail['sale_unit_id'] !== null){
                        $unit_prod = Unit::where('id', $prod_detail['sale_unit_id'])->first();
                    }

                    // Update warehouse quantity only if we have a valid unit and status is completed
                    if(($prod_detail['sale_unit_id'] !== null || $get_type_product == 'is_service') && $request['statut'] == "completed"){

                        if ($prod_detail['product_variant_id'] !== null) {
                            $product_warehouse = product_warehouse::where('deleted_at', '=', null)
                                ->where('warehouse_id', $request->warehouse_id)
                                ->where('product_id', $prod_detail['product_id'])
                                ->where('product_variant_id', $prod_detail['product_variant_id'])
                                ->first();

                            if ($product_warehouse && $unit_prod) {
                                if ($unit_prod->operator == '/') {
                                    $product_warehouse->qte -= $prod_detail['quantity'] / $unit_prod->operator_value;
                                } else {
                                    $product_warehouse->qte -= $prod_detail['quantity'] * $unit_prod->operator_value;
                                }
                                $product_warehouse->save();
                            }

                        } else {
                            $product_warehouse = product_warehouse::where('deleted_at', '=', null)
                                ->where('warehouse_id', $request->warehouse_id)
                                ->where('product_id', $prod_detail['product_id'])
                                ->first();

                            if ($product_warehouse && $unit_prod) {
                                if ($unit_prod->operator == '/') {
                                    $product_warehouse->qte -= $prod_detail['quantity'] / $unit_prod->operator_value;
                                } else {
                                    $product_warehouse->qte -= $prod_detail['quantity'] * $unit_prod->operator_value;
                                }
                                $product_warehouse->save();
                            }
                        }
                    }

                    // Always save product details regardless of unit availability
                    $orderDetails['sale_id']      = $id;
                    $orderDetails['date']         = $request['date'];
                    $orderDetails['price']        = $prod_detail['Unit_price'];
                    $orderDetails['sale_unit_id'] = $prod_detail['sale_unit_id'];
                    $orderDetails['TaxNet']       = $prod_detail['tax_percent'];
                    $orderDetails['tax_method']   = $prod_detail['tax_method'];
                    $orderDetails['discount']     = $prod_detail['discount'];
                    $orderDetails['discount_method'] = $prod_detail['discount_Method'];
                    $orderDetails['quantity']        = $prod_detail['quantity'];
                    $orderDetails['product_id']      = $prod_detail['product_id'];
                    $orderDetails['product_variant_id'] = $prod_detail['product_variant_id'];
                    $orderDetails['total']              = $prod_detail['subtotal'];
                    $orderDetails['imei_number']        = $prod_detail['imei_number'];
                    $orderDetails['description_of_work']        = isset($prod_detail['description_of_work']) ? $prod_detail['description_of_work'] : null;  // Extreme Performance

                    if (!in_array($prod_detail['id'], $old_products_id)) {
                        $orderDetails['date'] = $request['date'];
                        $orderDetails['sale_unit_id'] = $unit_prod ? $unit_prod->id : Null;
                        SaleDetail::Create($orderDetails);
                    } else {
                        SaleDetail::where('id', $prod_detail['id'])->update($orderDetails);
                    }
                }

                $due = $request['GrandTotal'] - $current_Sale->paid_amount;
                if ($due === 0.0 || $due < 0.0) {
                    $payment_statut = 'paid';
                } else if ($due != $request['GrandTotal']) {
                    $payment_statut = 'partial';
                } else if ($due == $request['GrandTotal']) {
                    $payment_statut = 'unpaid';
                }

                $current_Sale->update([
                    'date'         => $request['date'],
                    'client_id'    => $request['client_id'],
                    'warehouse_id' => $request['warehouse_id'],
                    // Extreme Performance
                    'customer_name'  => $request['customer_name'],
                    'customer_address' => $request['customer_address'],
                    'customer_phone' => $request['customer_phone'],  
                    'note' => $request['note'],
                    'reg_no'        => $request['reg_no'],
                    'make_model'   => $request['make_model'],
                    'chasis_vin'   => $request['chasis_vin'],
                    'color'        => $request['color'],
                    'kilometer'    => $request['kilometer'],
                    'engine_no'    => $request['engine_no'],
                    'discount_percentage' => $request['discount_percentage'],
                    // Extreme Performance
                    'notes'        => $request['notes'],
                    'statut'       => $request['statut'],
                    'tax_rate'     => $request['tax_rate'],
                    'TaxNet'       => $request['TaxNet'],
                    'discount'     => $request['discount'],
                    'shipping'     => $request['shipping'],
                    'GrandTotal'   => $request['GrandTotal'],
                    'payment_statut' => $payment_statut,
                    'is_public'    => $request->has('is_public') ? $request['is_public'] : $current_Sale->is_public,  // Extreme Performance
                ]);
            }

        }, 10);

        return response()->json(['success' => true]);
    }

    //------------- Remove SALE BY ID -----------\\

     public function destroy(Request $request, $id)
     {
         $this->authorizeForUser($request->user('api'), 'delete', Sale::class);
 
         \DB::transaction(function () use ($id, $request) {
             $role = Auth::user()->roles()->first();
             $view_records = Role::findOrFail($role->id)->inRole('record_view');
             $current_Sale = Sale::findOrFail($id);
             $old_sale_details = SaleDetail::where('sale_id', $id)->get();
             $shipment_data =  Shipment::where('sale_id', $id)->first();

             if (SaleReturn::where('sale_id', $id)->where('deleted_at', '=', null)->exists()) {
                return response()->json(['success' => false , 'Return exist for the Transaction' => false], 403);
            }else{
                
                // Check If User Has Permission view All Records
                if (!$view_records) {
                    // Check If User->id === Sale->id
                    $this->authorizeForUser($request->user('api'), 'check_record', $current_Sale);
                }
                foreach ($old_sale_details as $key => $value) {
                    
                    //check if detail has sale_unit_id Or Null
                    if($value['sale_unit_id'] !== null){
                        $old_unit = Unit::where('id', $value['sale_unit_id'])->first();
                    }else{
                        $product_unit_sale_id = Product::with('unitSale')
                        ->where('id', $value['product_id'])
                        ->first();
                        if($product_unit_sale_id['unitSale']){
                            $old_unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                        } else {
                            $old_unit = NULL;
                        }
                    }

                    if ($current_Sale->statut == "completed") {

                        if ($value['product_variant_id'] !== null) {
                            $product_warehouse = product_warehouse::where('deleted_at', '=', null)
                                ->where('warehouse_id', $current_Sale->warehouse_id)
                                ->where('product_id', $value['product_id'])
                                ->where('product_variant_id', $value['product_variant_id'])
                                ->first();

                            if ($product_warehouse && $old_unit) {
                                if ($old_unit->operator == '/') {
                                    $product_warehouse->qte += $value['quantity'] / $old_unit->operator_value;
                                } else {
                                    $product_warehouse->qte += $value['quantity'] * $old_unit->operator_value;
                                }
                                $product_warehouse->save();
                            }

                        } else {
                            $product_warehouse = product_warehouse::where('deleted_at', '=', null)
                                ->where('warehouse_id', $current_Sale->warehouse_id)
                                ->where('product_id', $value['product_id'])
                                ->first();
                            if ($product_warehouse && $old_unit) {
                                if ($old_unit->operator == '/') {
                                    $product_warehouse->qte += $value['quantity'] / $old_unit->operator_value;
                                } else {
                                    $product_warehouse->qte += $value['quantity'] * $old_unit->operator_value;
                                }
                                $product_warehouse->save();
                            }
                        }
                    }
                    
                }

                if($shipment_data){
                    $shipment_data->delete();
                }

                // RESTORE SNAPSHOT: sale_details are hard-deleted below, so capture the line
                // items now. Saved on the sale so it can be rebuilt by sales/{id}/restore.
                $snapshot = $old_sale_details->map(function ($d) {
                    return [
                        'product_id'         => $d->product_id,
                        'product_variant_id' => $d->product_variant_id,
                        'sale_unit_id'       => $d->sale_unit_id,
                        'quantity'           => $d->quantity,
                        'price'              => $d->price,
                        'total'              => $d->total,
                        'TaxNet'             => $d->TaxNet,
                        'tax_method'         => $d->tax_method,
                        'discount'           => $d->discount,
                        'discount_method'    => $d->discount_method,
                        'imei_number'        => $d->imei_number ?? null,
                        'keep_stock'         => $d->keep_stock ?? 0,
                        'date'               => (string) $d->date,
                    ];
                })->values()->all();

                $current_Sale->details()->delete();
                $current_Sale->update([
                    'deleted_at'      => Carbon::now(),
                    'shipping_status' => NULL,
                    'restore_data'    => json_encode($snapshot),
                ]);


                $Payment_Sale_data = PaymentSale::where('sale_id', $id)->get();
                foreach($Payment_Sale_data as $Payment_Sale){
                    if($Payment_Sale->Reglement == 'credit card') {
                        $PaymentWithCreditCard = PaymentWithCreditCard::where('payment_id', $Payment_Sale->id)->first();
                        if($PaymentWithCreditCard){
                            $PaymentWithCreditCard->delete();
                        }
                    }

                    $account = Account::find($Payment_Sale->account_id);
 
                    if ($account) {
                        $account->update([
                            'balance' => $account->balance - $Payment_Sale->montant,
                        ]);
                    }

                    $Payment_Sale->delete();
                }
            }
 
         }, 10);

        // DESKTOP→CLOUD: if this sale is now actually soft-deleted, queue the delete so the cloud
        // voids its copy too (found via the create's remote_id; cloud reverses stock from its own
        // rows). Guard on deleted_at so the "return exists" 403 path above doesn't capture.
        if (\App\Models\Sale::withoutGlobalScopes()->where('id', $id)->whereNotNull('deleted_at')->exists()) {
            \App\Models\SyncOutbox::captureTxnOp('sale', 'delete', $id);

            // AUDIT: deleting a sale is a sensitive action (there is no true "void"
            // yet) — record who did it for the activity log / staff-activity alert.
            $voided = \App\Models\Sale::withoutGlobalScopes()->where('id', $id)->first();
            \App\Models\ActivityLog::record(
                'sale.delete',
                'Deleted sale ' . ($voided->Ref ?? ('#' . $id)) . ' — ' . round($voided->GrandTotal ?? 0, 2),
                'sale', $id, true,
                ['ref' => $voided->Ref ?? null, 'amount' => $voided->GrandTotal ?? null]
            );
        }

         return response()->json(['success' => true]);
     }

    //-------------- Deleted sales (last 30 days) — recycle bin ---------------\\
    public function deleted(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Sale::class);

        $since = Carbon::now()->subDays(30)->toDateString();

        $rows = Sale::whereNotNull('sales.deleted_at')
            ->whereDate('sales.deleted_at', '>=', $since)
            ->leftJoin('clients', 'clients.id', '=', 'sales.client_id')
            ->leftJoin('users', 'users.id', '=', 'sales.user_id')
            ->orderBy('sales.deleted_at', 'desc')
            ->limit(200)
            ->get([
                'sales.id', 'sales.Ref', 'sales.GrandTotal', 'sales.date', 'sales.deleted_at', 'sales.statut',
                DB::raw('CASE WHEN sales.restore_data IS NOT NULL THEN 1 ELSE 0 END as restorable'),
                'clients.name as client', 'users.username as cashier',
                DB::raw('(SELECT u2.username FROM activity_logs al JOIN users u2 ON u2.id = al.user_id WHERE al.action = "sale.delete" AND al.entity_id = sales.id AND al.company_id = sales.company_id ORDER BY al.id DESC LIMIT 1) as deleted_by'),
            ]);

        return response()->json(['success' => true, 'sales' => $rows]);
    }

    //-------------- Restore a deleted sale ---------------\\
    public function restore(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Sale::class);

        $sale = Sale::where('sales.id', $id)->whereNotNull('sales.deleted_at')->first();
        if (!$sale) {
            return response()->json(['success' => false, 'message' => 'Deleted sale not found.'], 404);
        }
        if (empty($sale->restore_data)) {
            return response()->json(['success' => false, 'message' => 'This sale was deleted before restore was available, so its items can no longer be recovered.'], 422);
        }
        if (SaleDetail::where('sale_id', $id)->exists()) {
            return response()->json(['success' => false, 'message' => 'This sale is not deleted.'], 422);
        }

        $details = json_decode($sale->restore_data, true) ?: [];

        \DB::transaction(function () use ($sale, $details, $id) {
            foreach ($details as $d) {
                SaleDetail::insert([
                    'company_id'         => $sale->company_id,
                    'sale_id'            => $sale->id,
                    'date'               => !empty($d['date']) ? $d['date'] : Carbon::now(),
                    'product_id'         => $d['product_id'],
                    'product_variant_id' => $d['product_variant_id'] ?? null,
                    'sale_unit_id'       => $d['sale_unit_id'] ?? null,
                    'quantity'           => $d['quantity'],
                    'price'              => $d['price'],
                    'total'              => $d['total'],
                    'TaxNet'             => $d['TaxNet'] ?? 0,
                    'tax_method'         => $d['tax_method'] ?? '1',
                    'discount'           => $d['discount'] ?? 0,
                    'discount_method'    => $d['discount_method'] ?? '2',
                    'imei_number'        => $d['imei_number'] ?? null,
                    'keep_stock'         => $d['keep_stock'] ?? 0,
                ]);

                // Re-decrement stock (deleting had added it back). Mirror the POS unit math.
                if ($sale->statut == 'completed' && empty($d['keep_stock'])) {
                    $unit = !empty($d['sale_unit_id']) ? Unit::find($d['sale_unit_id']) : null;
                    $pw = product_warehouse::where('warehouse_id', $sale->warehouse_id)
                        ->where('product_id', $d['product_id'])
                        ->where('product_variant_id', $d['product_variant_id'] ?? null)
                        ->lockForUpdate()->first();
                    if ($pw) {
                        if ($unit && $unit->operator == '/') {
                            $change = $d['quantity'] / $unit->operator_value;
                        } elseif ($unit) {
                            $change = $d['quantity'] * $unit->operator_value;
                        } else {
                            $change = $d['quantity'];
                        }
                        $pw->qte = max(0, $pw->qte - $change);   // floor at 0, never negative
                        $pw->save();
                    }
                }
            }

            // Bring the sale back.
            $sale->deleted_at = null;
            $sale->restore_data = null;
            $sale->save();

            // Restore its payments (soft-deleted) + re-credit the accounts.
            $payments = PaymentSale::onlyTrashed()->where('sale_id', $id)->get();
            foreach ($payments as $p) {
                $p->restore();
                if ($p->account_id) {
                    $acc = Account::find($p->account_id);
                    if ($acc) {
                        $acc->update(['balance' => $acc->balance + $p->montant]);
                    }
                }
            }
        }, 10);

        \App\Models\ActivityLog::record('sale.restore', 'Restored sale ' . $sale->Ref . ' — ' . round($sale->GrandTotal, 2), 'sale', $id, true, ['ref' => $sale->Ref, 'amount' => $sale->GrandTotal]);

        return response()->json(['success' => true]);
    }

    //-------------- Delete by selection  ---------------\\

    public function delete_by_selection(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'delete', Sale::class);

        \DB::transaction(function () use ($request) {
            $role = Auth::user()->roles()->first();
            $view_records = Role::findOrFail($role->id)->inRole('record_view');
            $selectedIds = $request->selectedIds;
            foreach ($selectedIds as $sale_id) {

                if (SaleReturn::where('sale_id', $sale_id)->where('deleted_at', '=', null)->exists()) {
                    return response()->json(['success' => false , 'Return exist for the Transaction' => false], 403);
                }else{
                    $current_Sale = Sale::findOrFail($sale_id);
                    $old_sale_details = SaleDetail::where('sale_id', $sale_id)->get();
                    $shipment_data =  Shipment::where('sale_id', $sale_id)->first();

                    // Check If User Has Permission view All Records
                    if (!$view_records) {
                        // Check If User->id === current_Sale->id
                        $this->authorizeForUser($request->user('api'), 'check_record', $current_Sale);
                    }
                    foreach ($old_sale_details as $key => $value) {
                    
                         //check if detail has sale_unit_id Or Null
                        if($value['sale_unit_id'] !== null){
                            $old_unit = Unit::where('id', $value['sale_unit_id'])->first();
                        }else{
                            $product_unit_sale_id = Product::with('unitSale')
                            ->where('id', $value['product_id'])
                            ->first();
                            if($product_unit_sale_id['unitSale']){
                                $old_unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                            } else {
                                $old_unit = NULL;
                            }
                        }

                        if ($current_Sale->statut == "completed") {
        
                            if ($value['product_variant_id'] !== null) {
                                $product_warehouse = product_warehouse::where('deleted_at', '=', null)
                                    ->where('warehouse_id', $current_Sale->warehouse_id)
                                    ->where('product_id', $value['product_id'])
                                    ->where('product_variant_id', $value['product_variant_id'])
                                    ->first();
        
                                if ($product_warehouse && $old_unit) {
                                    if ($old_unit->operator == '/') {
                                        $product_warehouse->qte += $value['quantity'] / $old_unit->operator_value;
                                    } else {
                                        $product_warehouse->qte += $value['quantity'] * $old_unit->operator_value;
                                    }
                                    $product_warehouse->save();
                                }
        
                            } else {
                                $product_warehouse = product_warehouse::where('deleted_at', '=', null)
                                    ->where('warehouse_id', $current_Sale->warehouse_id)
                                    ->where('product_id', $value['product_id'])
                                    ->first();
                                if ($product_warehouse && $old_unit) {
                                    if ($old_unit->operator == '/') {
                                        $product_warehouse->qte += $value['quantity'] / $old_unit->operator_value;
                                    } else {
                                        $product_warehouse->qte += $value['quantity'] * $old_unit->operator_value;
                                    }
                                    $product_warehouse->save();
                                }
                            }
                        }
                        
                    }

                    if($shipment_data){
                        $shipment_data->delete();
                    }
                    
                    // RESTORE SNAPSHOT: capture the line items BEFORE they are hard-deleted,
                    // so a BULK-deleted bill is restorable too (matches single delete / destroy()).
                    $snapshot = $old_sale_details->map(function ($d) {
                        return [
                            'product_id'         => $d->product_id,
                            'product_variant_id' => $d->product_variant_id,
                            'sale_unit_id'       => $d->sale_unit_id,
                            'quantity'           => $d->quantity,
                            'price'              => $d->price,
                            'total'              => $d->total,
                            'TaxNet'             => $d->TaxNet,
                            'tax_method'         => $d->tax_method,
                            'discount'           => $d->discount,
                            'discount_method'    => $d->discount_method,
                            'imei_number'        => $d->imei_number ?? null,
                            'keep_stock'         => $d->keep_stock ?? 0,
                            'date'               => (string) $d->date,
                        ];
                    })->values()->all();

                    $current_Sale->details()->delete();
                    $current_Sale->update([
                        'deleted_at' => Carbon::now(),
                        'shipping_status' => NULL,
                        'restore_data'    => json_encode($snapshot),
                    ]);

                    // AUDIT: bulk-deleting a sale is as sensitive as a single delete — record WHO did
                    // it (this path was previously unlogged, so bulk deletes never reached the log).
                    \App\Models\ActivityLog::record(
                        'sale.delete',
                        'Deleted sale ' . ($current_Sale->Ref ?? ('#' . $sale_id)) . ' — ' . round($current_Sale->GrandTotal ?? 0, 2),
                        'sale', $sale_id, true,
                        ['ref' => $current_Sale->Ref ?? null, 'amount' => $current_Sale->GrandTotal ?? null, 'bulk' => true]
                    );


                    $Payment_Sale_data = PaymentSale::where('sale_id', $sale_id)->get();
                    foreach($Payment_Sale_data as $Payment_Sale){
                        if($Payment_Sale->Reglement == 'credit card') {
                            $PaymentWithCreditCard = PaymentWithCreditCard::where('payment_id', $Payment_Sale->id)->first();
                            if($PaymentWithCreditCard){
                                $PaymentWithCreditCard->delete();
                            }
                        }

                        $account = Account::find($Payment_Sale->account_id);
 
                        if ($account) {
                            $account->update([
                                'balance' => $account->balance - $Payment_Sale->montant,
                            ]);
                        }

                        $Payment_Sale->delete();
                    }
                }
            }

        }, 10);

        return response()->json(['success' => true]);
    }

   
    //---------------- Get Details Sale-----------------\\

    public function show(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'view', Sale::class);
        $role = Auth::user()->roles()->first();
        $view_records = Role::findOrFail($role->id)->inRole('record_view');
        $sale_data = Sale::with('details.product.unitSale')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);

        $details = array();

        // Check If User Has Permission view All Records
        if (!$view_records) {
            // Check If User->id === sale->id
            $this->authorizeForUser($request->user('api'), 'check_record', $sale_data);
        }

        $sale_details['Ref'] = $sale_data->Ref;
        // Extreme Performance
        $sale_details['customer_name'] = $sale_data->customer_name;
        $sale_details['customer_phone'] = $sale_data->customer_phone;
        $sale_details['note'] = $sale_data->note;
        $sale_details['customer_address'] = $sale_data->customer_address;
        $sale_details['reg_no'] = $sale_data->reg_no;
        $sale_details['make_model'] = $sale_data->make_model;
        $sale_details['chasis_vin'] = $sale_data->chasis_vin;
        $sale_details['color'] = $sale_data->color;
        $sale_details['kilometer'] = $sale_data->kilometer;
        $sale_details['engine_no'] = $sale_data->engine_no;
        $sale_details['discount_percentage'] = $sale_data->discount_percentage;
        // Extreme Performance
        $sale_details['date'] = $sale_data->date;
        // `notes` is the "Rupees In Words" column; `note` (above) is the customer note.
        $sale_details['notes'] = $sale_data->notes;
        $sale_details['statut'] = $sale_data->statut;
        $sale_details['warehouse'] = data_get($sale_data, 'warehouse.name', '');
        $sale_details['discount'] = $sale_data->discount;
        $sale_details['shipping'] = $sale_data->shipping;
        $sale_details['tax_rate'] = $sale_data->tax_rate;
        $sale_details['TaxNet'] = $sale_data->TaxNet;
        $sale_details['client_name'] = data_get($sale_data, 'client.name', '');
        $sale_details['client_phone'] = $sale_data['client']->phone;   // Extreme Performance
        $sale_details['client_adr'] = $sale_data['client']->adresse;
        $sale_details['client_email'] = $sale_data['client']->email;
        $sale_details['client_tax'] = $sale_data['client']->tax_number;
        $sale_details['GrandTotal'] = number_format($sale_data->GrandTotal, 2, '.', '');
        $sale_details['paid_amount'] = number_format($sale_data->paid_amount, 2, '.', '');
        $sale_details['due'] = number_format($sale_details['GrandTotal'] - $sale_details['paid_amount'], 2, '.', '');
        $sale_details['payment_status'] = $sale_data->payment_statut;
        $sale_details['sold_by_label'] = $sale_data->sold_by_label ?: '';   // "📱 Hamza" for a mobile sale

        if (SaleReturn::where('sale_id', $id)->where('deleted_at', '=', null)->exists()) {
            $sellReturn = SaleReturn::where('sale_id', $id)->where('deleted_at', '=', null)->first();
            $sale_details['salereturn_id'] = $sellReturn->id;
            $sale_details['sale_has_return'] = 'yes';
        }else{
            $sale_details['sale_has_return'] = 'no';
        }

        foreach ($sale_data['details'] as $detail) {

             //check if detail has sale_unit_id Or Null
             if($detail->sale_unit_id !== null){
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            }else{
                $product_unit_sale_id = Product::with('unitSale')
                ->where('id', $detail->product_id)
                ->first();

                if($product_unit_sale_id['unitSale']){
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }{
                    $unit = NULL;
                }
            }

            if ($detail->product_variant_id) {

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name .']'. $detail['product']['name'];
 
            } else {
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];
            }

            $data['quantity'] = $detail->quantity;
            $data['total'] = $detail->total;
            $data['price'] = $detail->price;
            $data['unit_sale'] = $unit?$unit->ShortName:'';

            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = $detail->discount;
            } else {
                $data['DiscountNet'] = $detail->price * $detail->discount / 100;
            }

            $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
            $data['Unit_price'] = $detail->price;
            $data['discount'] = $detail->discount;
            $data['discount_method'] = $detail->discount_method;

            if ($detail->tax_method == '1') {
                $data['Net_price'] = $detail->price - $data['DiscountNet'];
                $data['taxe'] = $tax_price;
            } else {
                $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                $data['taxe'] = $detail->price - $data['Net_price'] - $data['DiscountNet'];
            }

            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;
            $data['description_of_work'] = $detail->description_of_work;   // Extreme Performance
            $data['product_type'] = $detail['product']['type'];   // Product type (is_service or is_single)

            $details[] = $data;
        }

        $company = Setting::where('deleted_at', '=', null)->first();

        return response()->json([
            'details' => $details,
            'sale' => $sale_details,
            'company' => $company,
        ]);

    }

    //-------------- Print Invoice ---------------\\

    public function Print_Invoice_POS(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);
        $helpers = new helpers();
        $details = array();

        $sale = Sale::with('details.product.unitSale')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);

        $item['id'] = $sale->id;
        $item['Ref'] = $sale->Ref;
        $item['date'] = $sale->date;
        $item['sold_by_label'] = $sale->sold_by_label ?: '';
        // Extreme Performance
        $item['customer_name'] = $sale->customer_name;
        $item['customer_phone'] = $sale->customer_phone;
        $item['customer_address'] = $sale->customer_address;
        $item['reg_no'] = $sale->reg_no;
        $item['color'] = $sale->color;
        $item['kilometer'] = $sale->kilometer;
        $item['engine_no'] = $sale->engine_no;
        $item['notes'] = $sale->notes;
        $item['note'] = $sale->note;
        $item['make_model'] = $sale->make_model;
        $item['chasis_vin'] = $sale->chasis_vin;
        $item['discount_percentage'] = $sale->discount_percentage;
        // Extreme Performance
        $item['discount'] = number_format($sale->discount, 2, '.', '');
        $item['shipping'] = number_format($sale->shipping, 2, '.', '');
        $item['taxe'] =     number_format($sale->TaxNet, 2, '.', '');
        $item['tax_rate'] = $sale->tax_rate;
        $item['client_name'] = data_get($sale, 'client.name', '');
        $item['warehouse_name'] = data_get($sale, 'warehouse.name', '');
        $item['GrandTotal'] = number_format($sale->GrandTotal, 2, '.', '');
        $item['paid_amount'] = number_format($sale->paid_amount, 2, '.', '');

        foreach ($sale['details'] as $detail) {

             //check if detail has sale_unit_id Or Null
             if($detail->sale_unit_id !== null){
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            }else{
                $product_unit_sale_id = Product::with('unitSale')
                ->where('id', $detail->product_id)
                ->first();
                if($product_unit_sale_id['unitSale']){
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }{
                    $unit = NULL;
                }

            }

            if ($detail->product_variant_id) {

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                    $data['code'] = $productsVariants->code;
                    $data['name'] = '['.$productsVariants->name . ']' . $detail['product']['name'];
                    
                } else {
                    $data['code'] = $detail['product']['code'];
                    $data['name'] = $detail['product']['name'];
                }
                
           
            $data['quantity'] = number_format($detail->quantity, 2, '.', '');
            $data['total'] = number_format($detail->total, 2, '.', '');
            $data['price'] = number_format($detail->price, 2, '.', '');
            $data['discount'] = $detail->discount;
            $data['discount_method'] = $detail->discount_method;
            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = number_format($detail->discount, 2, '.', '');
            } else {
                $data['DiscountNet'] = number_format($detail->price * $detail->discount / 100, 2, '.', '');
            }
            $data['unit_sale'] = $unit?$unit->ShortName:'';

            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;
            $data['description_of_work'] = $detail->description_of_work;   // Extreme Performance
            $data['product_type'] = $detail['product']['type'];   // Extreme Performance

            $details[] = $data;
        }

        $payments = PaymentSale::with('sale')
            ->where('sale_id', $id)
            ->orderBy('id', 'DESC')
            ->get();

        $settings = Setting::where('deleted_at', '=', null)->first();
        $pos_settings = PosSetting::current();
        $symbol = $helpers->Get_Currency_Code();

        // Payment-proof photos attached to this sale → public URLs so the on-screen/print invoice shows them (images only).
        $item['proofs'] = \App\Models\CreditAttachment::where('type', 'sale')->where('ref_id', $id)
            ->orderBy('id')->pluck('file_path')
            ->filter(fn ($f) => preg_match('/\.(jpe?g|png|gif|webp|bmp)$/i', (string) $f))
            ->map(fn ($f) => url('images/credit_proofs/' . $f))->values()->all();

        return response()->json([
            'symbol' => $symbol,
            'payments' => $payments,
            'setting' => $settings,
            'pos_settings' => $pos_settings,
            'sale' => $item,
            'details' => $details,
        ]);

    }

    //------------- GET PAYMENTS SALE -----------\\

    public function Payments_Sale(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'view', PaymentSale::class);
        $role = Auth::user()->roles()->first();
        $view_records = Role::findOrFail($role->id)->inRole('record_view');
        $Sale = Sale::findOrFail($id);

        // Check If User Has Permission view All Records
        if (!$view_records) {
            // Check If User->id === Sale->id
            $this->authorizeForUser($request->user('api'), 'check_record', $Sale);
        }

        $payments = PaymentSale::with('sale')
            ->where('sale_id', $id)
            ->where(function ($query) use ($view_records) {
                if (!$view_records) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })->orderBy('id', 'DESC')->get();

        $due = $Sale->GrandTotal - $Sale->paid_amount;

        return response()->json(['payments' => $payments, 'due' => $due]);

    }

    //------------- Reference Number Order SALE -----------\\

    //------ Authoritative per-line total (server-side) -----------------------
    // Recomputes a single sale line's total from the trusted inputs (unit price,
    // qty, per-line discount, tax percent + method) using the same math as the
    // sale screens: line = qty * (price - disc) for tax-INCLUSIVE, and
    // qty * (price - disc) * (1 + tax%) for tax-EXCLUSIVE. Prevents a tampered or
    // buggy client from persisting an arbitrary line amount.
    private function recomputeLineTotal($value)
    {
        $price      = (float) ($value['Unit_price'] ?? $value['price'] ?? 0);
        $qty        = (float) ($value['quantity'] ?? 0);
        $taxPct     = (float) ($value['tax_percent'] ?? 0);
        $taxMethod  = (string) ($value['tax_method'] ?? '1');
        $disc       = (float) ($value['discount'] ?? 0);
        $discMethod = (string) ($value['discount_Method'] ?? ($value['discount_method'] ?? '2'));

        // Per-unit discount: method "1" = percent of unit price, "2" = fixed amount.
        $discPerUnit = ($discMethod === '1') ? ($price * $disc / 100) : $disc;
        if ($discPerUnit < 0) $discPerUnit = 0;
        if ($discPerUnit > $price) $discPerUnit = $price;

        $base = $price - $discPerUnit;                 // pre-tax, post-discount unit price
        if ($taxMethod === '2') {                       // inclusive: tax already inside
            $lineTotal = $qty * $base;
        } else {                                        // exclusive: tax added on top
            $lineTotal = $qty * $base * (1 + $taxPct / 100);
        }
        return round($lineTotal, 2);
    }

    public function getNumberOrder()
    {

        // $last = DB::table('sales')->tenant()->latest('id')->first();

        // if ($last) {
        //     $item = $last->Ref;
        //     $nwMsg = explode("_", $item);
        //     $inMsg = $nwMsg[1] + 1;
        //     $code = $nwMsg[0] . '_' . $inMsg;
        // } else {
        //     $code = \App\Support\Tenant::refPrefix('SL') . '1111';
        // }
         // Extreme Performance
        // Generate a random, unique sales reference number — prefix is per-company
        // (Phase 4 branding), uniqueness checked within the company via ->tenant().
        $prefix = \App\Support\Tenant::refPrefix('SL');
        do {
            $randomNumber = rand(10000000, 99999999); // 8 digits — large space for high volume + reservations
            $code = $prefix . $randomNumber;
        } while (
            \DB::table('sales')->tenant()->where('Ref', $code)->exists()
            // Also skip any number already reserved for an offline device, so an online
            // sale can never collide with a device's pre-allocated invoice number.
            || \DB::table('invoice_number_reservations')->tenant()->where('Ref', $code)->where('status', 'reserved')->exists()
        );
        // Extreme Performance
        return $code;
    }

    //------------- SALE PDF -----------\\

    public function Sale_PDF(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);

        return $this->renderSalePdf($id)->download('sale.pdf');
    }

    /**
     * PUBLIC, SIGNED invoice download — the link we put in the WhatsApp message. The customer taps
     * it on their phone and the branded invoice is generated ON THE FLY and streamed as a download;
     * NOTHING is written to the server's disk (keeps storage flat). No login required — the 'signed'
     * middleware validates the HMAC signature, so the link authorises exactly this one sale and
     * other invoices can't be guessed/enumerated. The tenant is bound from the sale's own company so
     * the invoice carries that shop's branding / currency / settings.
     */
    public function public_invoice(Request $request, $id)
    {
        // Public request → no tenant bound. Load the sale across all companies (the signed URL is
        // the authorisation), then bind its company so renderSalePdf()'s settings/currency/proof
        // lookups resolve for the right shop.
        $sale = Sale::allCompanies()->whereNull('deleted_at')->findOrFail($id);
        if (!empty($sale->company_id)) {
            $co = \App\Models\Company::find($sale->company_id);
            if ($co) {
                app()->instance('currentCompany', $co);
            }
        }

        $name = 'Invoice-' . (preg_replace('/[^A-Za-z0-9_-]+/', '', (string) $sale->Ref) ?: $id) . '.pdf';
        // download() => Content-Disposition: attachment, so the phone saves the file.
        return $this->renderSalePdf($id)->download($name);
    }

    // Build the branded invoice PDF (dompdf) for a sale and return the PDF object. Shared by the
    // download endpoint (Sale_PDF), the on-screen preview, and the stored-copy writer so the exact
    // same invoice is produced everywhere.
    private function renderSalePdf($id)
    {
        $details = array();
        $helpers = new helpers();
        $sale_data = Sale::with('details.product.unitSale')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);

        $sale['customer_name'] = $sale_data['customer_name'];
        $sale['client_name'] = data_get($sale_data, 'client.name', '');
        $sale['client_phone'] = $sale_data['client']->phone;
        $sale['client_adr'] = $sale_data['client']->adresse;
        $sale['client_email'] = $sale_data['client']->email;
        $sale['client_tax'] = $sale_data['client']->tax_number;
        $sale['TaxNet'] = number_format($sale_data->TaxNet, 2, '.', '');
        $sale['discount'] = number_format($sale_data->discount, 2, '.', '');
        $sale['shipping'] = number_format($sale_data->shipping, 2, '.', '');
        $sale['statut'] = $sale_data->statut;
        $sale['Ref'] = $sale_data->Ref;
        $sale['note'] = $sale_data->note;
        // Walk-in invoice details (shown on the branded invoice, same as the on-screen POS invoice).
        $sale['customer_phone'] = $sale_data->customer_phone ?: $sale['client_phone'];
        $sale['customer_address'] = $sale_data->customer_address ?: $sale['client_adr'];
        // Order-level discount %, tax rate — for the totals box (matches InvoicePOS).
        $sale['discount_percentage'] = number_format($sale_data->discount_percentage ?? 0, 2, '.', '');
        $sale['tax_rate'] = number_format($sale_data->tax_rate ?? 0, 2, '.', '');
        $sale['date'] = $sale_data->date;
        $sale['GrandTotal'] = number_format($sale_data->GrandTotal, 2, '.', '');
        $sale['paid_amount'] = number_format($sale_data->paid_amount, 2, '.', '');
        $sale['due'] = number_format($sale['GrandTotal'] - $sale['paid_amount'], 2, '.', '');
        $sale['payment_status'] = $sale_data->payment_statut;

        $detail_id = 0;
        foreach ($sale_data['details'] as $detail) {

            //check if detail has sale_unit_id Or Null
            if($detail->sale_unit_id !== null){
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            }else{
                $product_unit_sale_id = Product::with('unitSale')
                ->where('id', $detail->product_id)
                ->first();

                if($product_unit_sale_id['unitSale']){
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }{
                    $unit = NULL;
                }

            }

            if ($detail->product_variant_id) {

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name . ']' . $detail['product']['name'];
            } else {
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];
            }

                $data['detail_id'] = $detail_id += 1;
                $data['quantity'] = number_format($detail->quantity, 2, '.', '');
                $data['total'] = number_format($detail->total, 2, '.', '');
                $data['unitSale'] = $unit?$unit->ShortName:'';
                $data['price'] = number_format($detail->price, 2, '.', '');

            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = number_format($detail->discount, 2, '.', '');
            } else {
                $data['DiscountNet'] = number_format($detail->price * $detail->discount / 100, 2, '.', '');
            }

            $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
            $data['Unit_price'] = number_format($detail->price, 2, '.', '');
            $data['discount'] = number_format($detail->discount, 2, '.', '');

            if ($detail->tax_method == '1') {
                $data['Net_price'] = $detail->price - $data['DiscountNet'];
                $data['taxe'] = number_format($tax_price, 2, '.', '');
            } else {
                $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                $data['taxe'] = number_format($detail->price - $data['Net_price'] - $data['DiscountNet'], 2, '.', '');
            }

            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;
            $data['product_type'] = $detail['product']['type'];   // Extreme Performance

            $details[] = $data;
        }
        $settings = Setting::where('deleted_at', '=', null)->first();
        $symbol = $helpers->Get_Currency_Code();

        // Payment-proof photos attached to this sale → absolute file paths so dompdf can embed them.
        // Images only (dompdf can't embed a PDF as an <img>).
        $proofs = \App\Models\CreditAttachment::where('type', 'sale')->where('ref_id', $id)
            ->orderBy('id')->get(['file_path'])
            ->map(function ($a) {
                if (!preg_match('/\.(jpe?g|png|gif|webp|bmp)$/i', (string) $a->file_path)) return null;
                $p = public_path('images/credit_proofs/' . $a->file_path);
                return is_file($p) ? $p : null;
            })->filter()->values()->all();

        $Html = view('pdf.sale_pdf', [
            'symbol' => $symbol,
            'setting' => $settings,
            'sale' => $sale,
            'details' => $details,
            'proofs' => $proofs,
        ])->render();

        $arabic = new Arabic();
        $p = $arabic->arIdentify($Html);

        for ($i = count($p)-1; $i >= 0; $i-=2) {
            $utf8ar = $arabic->utf8Glyphs(substr($Html, $p[$i-1], $p[$i] - $p[$i-1]));
            $Html = substr_replace($Html, $utf8ar, $p[$i-1], $p[$i] - $p[$i-1]);
        }

        $pdf = PDF::loadHTML($Html);
        return $pdf;

    }

    // Absolute path where a sale's stored invoice copy lives (private, under storage/app — NOT public).
    // Company-scoped folder so one shop can never reach another shop's saved invoice.
    private function saleInvoicePath($sale)
    {
        $dir = storage_path('app/sale_invoices/' . (int) $sale->company_id);
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        return $dir . '/sale-' . (int) $sale->id . '.pdf';
    }

    // Preview / store the invoice PDF for a sale. Renders the branded invoice, SAVES a private copy
    // on the server (so it can later be re-opened or discarded), and streams it inline so the POS can
    // show it on screen. The cashier can then download/share it or Discard the saved copy.
    public function sale_invoice_view(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);

        // Tenant global scope on Sale makes this 404 for another company's sale.
        $sale = Sale::where('deleted_at', '=', null)->findOrFail($id);

        $pdf   = $this->renderSalePdf($id);
        $bytes = $pdf->output();

        // Save a private copy (overwrite any previous copy for this sale).
        @file_put_contents($this->saleInvoicePath($sale), $bytes);

        return response($bytes, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Sale-' . (int) $id . '.pdf"',
            'Cache-Control'       => 'private, max-age=0, no-store',
        ]);
    }

    // Discard (delete) the server-stored invoice copy for a sale. The invoice can always be
    // re-generated on demand from the sale, so this only removes the saved file — it never
    // touches the sale itself.
    public function sale_invoice_discard(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);

        $sale = Sale::where('deleted_at', '=', null)->findOrFail($id);
        $path = $this->saleInvoicePath($sale);
        $existed = is_file($path);
        if ($existed) { @unlink($path); }

        return response()->json(['deleted' => true, 'had_copy' => $existed]);
    }

    //----------------Show Form Create Sale ---------------\\

    public function create(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'create', Sale::class);

       //get warehouses assigned to user
       $user_auth = auth()->user();
       if($user_auth->is_all_warehouses){
           $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
       }else{
           $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
           $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
       }

        $clients = Client::where('deleted_at', '=', null)->get(['id', 'name', 'customer_type']);
        $accounts = Account::where('deleted_at', '=', null)->get(['id', 'account_name']);

        $stripe_key = config('app.STRIPE_KEY');

        return response()->json([
            'stripe_key' => $stripe_key,
            'clients' => $clients,
            'warehouses' => $warehouses,
            'defaultWarehouse' => $this->default_warehouse($warehouses),
            'accounts' => $accounts,
        ]);

    }

      //------------- Show Form Edit Sale -----------\\

      public function edit(Request $request, $id)
      {
        if (SaleReturn::where('sale_id', $id)->where('deleted_at', '=', null)->exists()) {
            return response()->json(['success' => false , 'Return exist for the Transaction' => false], 403);
        }else{
          $this->authorizeForUser($request->user('api'), 'update', Sale::class);
          $role = Auth::user()->roles()->first();
          $view_records = Role::findOrFail($role->id)->inRole('record_view');
          $Sale_data = Sale::with('details.product.unitSale')
              ->where('deleted_at', '=', null)
              ->findOrFail($id);
          $details = array();
          // Check If User Has Permission view All Records
          if (!$view_records) {
              // Check If User->id === sale->id
              $this->authorizeForUser($request->user('api'), 'check_record', $Sale_data);
          }
  
          if ($Sale_data->client_id) {
              if (Client::where('id', $Sale_data->client_id)
                  ->where('deleted_at', '=', null)
                  ->first()) {
                  $sale['client_id'] = $Sale_data->client_id;
              } else {
                  $sale['client_id'] = '';
              }
          } else {
              $sale['client_id'] = '';
          }
  
          if ($Sale_data->warehouse_id) {
              if (Warehouse::where('id', $Sale_data->warehouse_id)
                  ->where('deleted_at', '=', null)
                  ->first()) {
                  $sale['warehouse_id'] = $Sale_data->warehouse_id;
              } else {
                  $sale['warehouse_id'] = '';
              }
          } else {
              $sale['warehouse_id'] = '';
          }
  
          $sale['date'] = $Sale_data->date;
          $sale['tax_rate'] = $Sale_data->tax_rate;
          $sale['TaxNet'] = $Sale_data->TaxNet;
          $sale['discount'] = $Sale_data->discount;
          $sale['shipping'] = $Sale_data->shipping;
          $sale['statut'] = $Sale_data->statut;
          $sale['notes'] = $Sale_data->notes;
          // Extreme Performance
          $sale['customer_phone'] = $Sale_data->customer_phone;
          $sale['note'] = $Sale_data->note;
          $sale['customer_address'] = $Sale_data->customer_address;
          $sale['customer_name'] = $Sale_data->customer_name;
          $sale['reg_no'] = $Sale_data->reg_no;
          $sale['make_model'] = $Sale_data->make_model;
          $sale['chasis_vin'] = $Sale_data->chasis_vin;
          $sale['color'] = $Sale_data->color;
          $sale['kilometer'] = $Sale_data->kilometer;
          $sale['engine_no'] = $Sale_data->engine_no;
          $sale['discount_percentage'] = $Sale_data->discount_percentage;
          // Extreme Performance
          $sale['is_public'] = $Sale_data->is_public ? 1 : 0; // Extreme Performance
  
          $detail_id = 0;
          foreach ($Sale_data['details'] as $detail) {

                //check if detail has sale_unit_id Or Null
                if($detail->sale_unit_id !== null){
                    $unit = Unit::where('id', $detail->sale_unit_id)->first();
                    $data['no_unit'] = 1;
                }else{
                    $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                    if($product_unit_sale_id['unitSale']){
                        $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                    }{
                        $unit = NULL;
                    }
    
                    $data['no_unit'] = 0;
                }

        
              if ($detail->product_variant_id) {
                  $item_product = product_warehouse::where('product_id', $detail->product_id)
                      ->where('deleted_at', '=', null)
                      ->where('product_variant_id', $detail->product_variant_id)
                      ->where('warehouse_id', $Sale_data->warehouse_id)
                      ->first();
  
                  $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                      ->where('id', $detail->product_variant_id)->first();
  
                  $item_product ? $data['del'] = 0 : $data['del'] = 1;
                  $data['product_variant_id'] = $detail->product_variant_id;
                  $data['code'] = $productsVariants->code;
                  $data['name'] = '['.$productsVariants->name . ']' . $detail['product']['name'];
                 
                  if ($unit && $unit->operator == '/') {
                    $stock = $item_product ? $item_product->qte * $unit->operator_value : 0;
                  } else if ($unit && $unit->operator == '*') {
                    $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                  } else {
                    $stock = 0;
                  }
  
              } else {
                  $item_product = product_warehouse::where('product_id', $detail->product_id)
                      ->where('deleted_at', '=', null)->where('warehouse_id', $Sale_data->warehouse_id)
                      ->where('product_variant_id', '=', null)->first();
  
                  $item_product ? $data['del'] = 0 : $data['del'] = 1;
                  $data['product_variant_id'] = null;
                  $data['code'] = $detail['product']['code'];
                  $data['name'] = $detail['product']['name'];

                  if ($unit && $unit->operator == '/') {
                        $stock= $item_product ? $item_product->qte * $unit->operator_value : 0;
                    } else if ($unit && $unit->operator == '*') {
                    $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                  } else {
                    $stock = 0;
                  }
  
                }
                
                $data['id'] = $detail->id;
                $data['stock'] = $detail['product']['type'] !='is_service'?$stock:'---';
                $data['product_type'] = $detail['product']['type'];
                $data['detail_id'] = $detail_id += 1;
                $data['product_id'] = $detail->product_id;
                $data['total'] = $detail->total;
                $data['quantity'] = $detail->quantity;
                $data['qte_copy'] = $detail->quantity;
                $data['etat'] = 'current';
                $data['unitSale'] = $unit?$unit->ShortName:'';
                $data['sale_unit_id'] = $unit?$unit->id:'';
                $data['is_imei'] = $detail['product']['is_imei'];
                $data['imei_number'] = $detail->imei_number;
                $data['description_of_work'] = $detail->description_of_work ?? '';

                if ($detail->discount_method == '2') {
                    $data['DiscountNet'] = $detail->discount;
                } else {
                    $data['DiscountNet'] = $detail->price * $detail->discount / 100;
                }

                $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
                $data['Unit_price'] = $detail->price;
                
                $data['tax_percent'] = $detail->TaxNet;
                $data['tax_method'] = $detail->tax_method;
                $data['discount'] = $detail->discount;
                $data['discount_Method'] = $detail->discount_method;

                if ($detail->tax_method == '1') {
                    $data['Net_price'] = $detail->price - $data['DiscountNet'];
                    $data['taxe'] = $tax_price;
                    $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
                } else {
                    $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                    $data['taxe'] = $detail->price - $data['Net_price'] - $data['DiscountNet'];
                    $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
                }


               $details[] = $data;
          }
        
         //get warehouses assigned to user
        $user_auth = auth()->user();
        if($user_auth->is_all_warehouses){
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        }else{
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

          $clients = Client::where('deleted_at', '=', null)->get(['id', 'name', 'customer_type']);
  
          return response()->json([
              'details' => $details,
              'sale' => $sale,
              'clients' => $clients,
              'warehouses' => $warehouses,
          ]);
        }
  
      }



    //------------- Show Form Convert To Sale -----------\\

    public function Elemens_Change_To_Sale(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'update', Quotation::class);
        $role = Auth::user()->roles()->first();
        $view_records = Role::findOrFail($role->id)->inRole('record_view');
        $Quotation = Quotation::with('details.product.unitSale')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);
        $details = array();
        // Check If User Has Permission view All Records
        if (!$view_records) {
            // Check If User->id === Quotation->id
            $this->authorizeForUser($request->user('api'), 'check_record', $Quotation);
        }

        if ($Quotation->client_id) {
            if (Client::where('id', $Quotation->client_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $sale['client_id'] = $Quotation->client_id;
            } else {
                $sale['client_id'] = '';
            }
        } else {
            $sale['client_id'] = '';
        }

        if ($Quotation->warehouse_id) {
            if (Warehouse::where('id', $Quotation->warehouse_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $sale['warehouse_id'] = $Quotation->warehouse_id;
            } else {
                $sale['warehouse_id'] = '';
            }
        } else {
            $sale['warehouse_id'] = '';
        }

        $sale['date'] = $Quotation->date;
        $sale['TaxNet'] = $Quotation->TaxNet;
        $sale['tax_rate'] = $Quotation->tax_rate;
        $sale['discount'] = $Quotation->discount;
        $sale['shipping'] = $Quotation->shipping;
        $sale['statut'] = 'completed';
        $sale['notes'] = $Quotation->notes;

        $detail_id = 0;
        foreach ($Quotation['details'] as $detail) {
           
                //check if detail has sale_unit_id Or Null
                if($detail->sale_unit_id !== null || $detail['product']['type'] == 'is_service'){
                    $unit = Unit::where('id', $detail->sale_unit_id)->first();

                if ($detail->product_variant_id) {
                    $item_product = product_warehouse::where('product_id', $detail->product_id)
                        ->where('product_variant_id', $detail->product_variant_id)
                        ->where('warehouse_id', $Quotation->warehouse_id)
                        ->where('deleted_at', '=', null)
                        ->first();
                    $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                        ->where('id', $detail->product_variant_id)->where('deleted_at', null)->first();

                    $item_product ? $data['del'] = 0 : $data['del'] = 1;
                    $data['product_variant_id'] = $detail->product_variant_id;
                    $data['code'] = $productsVariants->code;
                    $data['name'] = '['.$productsVariants->name . ']' . $detail['product']['name'];

                    if ($unit && $unit->operator == '/') {
                        $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                    } else if ($unit && $unit->operator == '*') {
                        $stock = $item_product ? $item_product->qte * $unit->operator_value : 0;
                    } else {
                        $stock = 0;
                    }

                } else {
                    $item_product = product_warehouse::where('product_id', $detail->product_id)
                        ->where('warehouse_id', $Quotation->warehouse_id)
                        ->where('product_variant_id', '=', null)
                        ->where('deleted_at', '=', null)
                        ->first();

                    $item_product ? $data['del'] = 0 : $data['del'] = 1;
                    $data['product_variant_id'] = null;
                    $data['code'] = $detail['product']['code'];
                    $data['name'] = $detail['product']['name'];

                    if ($unit && $unit->operator == '/') {
                        $stock = $item_product ? $item_product->qte * $unit->operator_value : 0;
                    } else if ($unit && $unit->operator == '*') {
                        $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                    } else {
                        $stock = 0;
                    }
                }
                
                $data['id'] = $id;
                $data['stock'] = $detail['product']['type'] !='is_service'?$stock:'---';
                $data['product_type'] = $detail['product']['type'];
                $data['detail_id'] = $detail_id += 1;
                $data['quantity'] = $detail->quantity;
                $data['product_id'] = $detail->product_id;
                $data['total'] = $detail->total;
                $data['etat'] = 'current';
                $data['qte_copy'] = $detail->quantity;
                $data['unitSale'] = $unit?$unit->ShortName:'';
                $data['sale_unit_id'] = $unit?$unit->id:'';

                $data['is_imei'] = $detail['product']['is_imei'];
                $data['imei_number'] = $detail->imei_number;

                if ($detail->discount_method == '2') {
                    $data['DiscountNet'] = $detail->discount;
                } else {
                    $data['DiscountNet'] = $detail->price * $detail->discount / 100;
                }
                $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
                $data['Unit_price'] = $detail->price;
                $data['tax_percent'] = $detail->TaxNet;
                $data['tax_method'] = $detail->tax_method;
                $data['discount'] = $detail->discount;
                $data['discount_Method'] = $detail->discount_method;

                if ($detail->tax_method == '1') {
                    $data['Net_price'] = $detail->price - $data['DiscountNet'];
                    $data['taxe'] = $tax_price;
                    $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
                } else {
                    $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                    $data['taxe'] = $detail->price - $data['Net_price'] - $data['DiscountNet'];
                    $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
                }

                $details[] = $data;
            }
        }

       //get warehouses assigned to user
       $user_auth = auth()->user();
       if($user_auth->is_all_warehouses){
           $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
       }else{
           $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
           $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
       }
         
        $clients = Client::where('deleted_at', '=', null)->get(['id', 'name', 'customer_type']);

        return response()->json([
            'details' => $details,
            'sale' => $sale,
            'clients' => $clients,
            'warehouses' => $warehouses,
        ]);

    }

    
    //------------------- get_Products_by_sale -----------------\\

    public function get_Products_by_sale(Request $request , $id)
    {

        $this->authorizeForUser($request->user('api'), 'create', SaleReturn::class);
        $role = Auth::user()->roles()->first();
        $view_records = Role::findOrFail($role->id)->inRole('record_view');
        $SaleReturn = Sale::with('details.product.unitSale')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);

        $details = array();

        // Check If User Has Permission view All Records
        if (!$view_records) {
            // Check If User->id === SaleReturn->id
            $this->authorizeForUser($request->user('api'), 'check_record', $SaleReturn);
        }

        $Return_detail['client_id'] = $SaleReturn->client_id;
        $Return_detail['warehouse_id'] = $SaleReturn->warehouse_id;
        $Return_detail['sale_id'] = $SaleReturn->id;
        $Return_detail['tax_rate'] = 0;
        $Return_detail['TaxNet'] = 0;
        $Return_detail['discount'] = 0;
        $Return_detail['shipping'] = 0;
        $Return_detail['statut'] = "received";
        $Return_detail['notes'] = "";

        $detail_id = 0;
        foreach ($SaleReturn['details'] as $detail) {

            //check if detail has sale_unit_id Or Null
            if($detail->sale_unit_id !== null){
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
                $data['no_unit'] = 1;
            }else{
                $product_unit_sale_id = Product::with('unitSale')
                ->where('id', $detail->product_id)
                ->first();

                if($product_unit_sale_id['unitSale']){
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }{
                    $unit = NULL;
                }

                $data['no_unit'] = 0;
            }

            if ($detail->product_variant_id) {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('product_variant_id', $detail->product_variant_id)
                    ->where('deleted_at', '=', null)
                    ->where('warehouse_id', $SaleReturn->warehouse_id)
                    ->first();

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = $detail->product_variant_id;
                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name . ']' . $detail['product']['name'];

                if ($unit && $unit->operator == '/') {
                    $stock = $item_product ? $item_product->qte * $unit->operator_value : 0;
                } else if ($unit && $unit->operator == '*') {
                    $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                } else {
                    $stock = 0;
                }

            } else {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('warehouse_id', $SaleReturn->warehouse_id)
                    ->where('deleted_at', '=', null)->where('product_variant_id', '=', null)
                    ->first();

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = null;
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];

                if ($unit && $unit->operator == '/') {
                    $stock = $item_product ? $item_product->qte * $unit->operator_value : 0;
                } else if ($unit && $unit->operator == '*') {
                    $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                } else {
                    $stock = 0;
                }

            }

            $data['id'] = $detail->id;
            $data['stock'] = $detail['product']['type'] !='is_service'?$stock:'---';
            $data['detail_id'] = $detail_id += 1;
            $data['quantity'] = $detail->quantity;
            $data['sale_quantity'] = $detail->quantity;
            $data['product_id'] = $detail->product_id;
            $data['unitSale'] = $unit->ShortName;
            $data['sale_unit_id'] = $unit->id;
            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;

            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = $detail->discount;
            } else {
                $data['DiscountNet'] = $detail->price * $detail->discount / 100;
            }

            $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
            $data['Unit_price'] = $detail->price;
            $data['tax_percent'] = $detail->TaxNet;
            $data['tax_method'] = $detail->tax_method;
            $data['discount'] = $detail->discount;
            $data['discount_Method'] = $detail->discount_method;

            if ($detail->tax_method == '1') {

                $data['Net_price'] = $detail->price - $data['DiscountNet'];
                $data['taxe'] = $tax_price;
                $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
            } else {
                $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                $data['taxe'] = $detail->price - $data['Net_price'] - $data['DiscountNet'];
                $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
            }

            $details[] = $data;
        }


        return response()->json([
            'details' => $details,
            'sale_return' => $Return_detail,
        ]);

    }



     //------------- Send sale on Email -----------\\

     public function Send_Email(Request $request)
     {
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);

          //sale
          $sale = Sale::with('client')->where('deleted_at', '=', null)->findOrFail($request->id);
 
          $helpers = new helpers();
          $currency = $helpers->Get_Currency();
 
          //settings
          $settings = Setting::where('deleted_at', '=', null)->first();
      
          //the custom msg of sale
          $emailMessage  = EmailMessage::where('name', 'sale')->first();
  
          if($emailMessage){
              $message_body = $emailMessage->body;
              $message_subject = $emailMessage->subject;
          }else{
              $message_body = '';
              $message_subject = '';
          }
  
          //Tags
          $random_number = Str::random(10);
          $invoice_url = \Illuminate\Support\Facades\URL::signedRoute('public.sale_invoice', ['sale' => $sale->id]); // permanent public link; PDF generated on the fly, nothing stored
          $invoice_number = $sale->Ref;
  
          $total_amount = $currency .' '.number_format($sale->GrandTotal, 2, '.', ',');
          $paid_amount  = $currency .' '.number_format($sale->paid_amount, 2, '.', ',');
          $due_amount   = $currency .' '.number_format($sale->GrandTotal - $sale->paid_amount, 2, '.', ',');
  
          $contact_name = data_get($sale, 'client.name', '');
          $business_name = $settings->CompanyName;
  
          //receiver email
          $receiver_email = $sale['client']->email;
  
          //replace the text with tags
          $message_body = str_replace('{contact_name}', $contact_name, $message_body);
          $message_body = str_replace('{business_name}', $business_name, $message_body);
          $message_body = str_replace('{invoice_url}', $invoice_url, $message_body);
          $message_body = str_replace('{invoice_number}', $invoice_number, $message_body);
  
          $message_body = str_replace('{total_amount}', $total_amount, $message_body);
          $message_body = str_replace('{paid_amount}', $paid_amount, $message_body);
          $message_body = str_replace('{due_amount}', $due_amount, $message_body);
 
         $email['subject'] = $message_subject;
         $email['body'] = $message_body;
         $email['company_name'] = $business_name;
 
         $this->Set_config_mail(); 
 
         $mail = Mail::to($receiver_email)->send(new CustomEmail($email));
 
         return $mail;
     }
 
 

     //-------------------Sms Notifications -----------------\\
 
     public function Send_SMS(Request $request)
     {
        $this->authorizeForUser($request->user('api'), 'view', Sale::class);

         //sale
         $sale = Sale::with('client')->where('deleted_at', '=', null)->findOrFail($request->id);
 
         $helpers = new helpers();
         $currency = $helpers->Get_Currency();
         
         //settings
         $settings = Setting::where('deleted_at', '=', null)->first();
     
         $default_sms_gateway = sms_gateway::where('id' , $settings->sms_gateway)
         ->where('deleted_at', '=', null)->first();

         //the custom msg of sale
         $smsMessage  = SMSMessage::where('name', 'sale')->first();
 
         if($smsMessage){
             $message_text = $smsMessage->text;
         }else{
             $message_text = '';
         }
 
         //Tags
         $random_number = Str::random(10);
         $invoice_url = \Illuminate\Support\Facades\URL::signedRoute('public.sale_invoice', ['sale' => $sale->id]); // permanent public link; PDF generated on the fly, nothing stored
         $invoice_number = $sale->Ref;
 
         $total_amount = $currency.' '.number_format($sale->GrandTotal, 2, '.', ',');
         $paid_amount  = $currency.' '.number_format($sale->paid_amount, 2, '.', ',');
         $due_amount   = $currency.' '.number_format($sale->GrandTotal - $sale->paid_amount, 2, '.', ',');
 
         $contact_name = data_get($sale, 'client.name', '');
         $business_name = $settings->CompanyName;
 
         //receiver Number
         $receiverNumber = $sale['client']->phone;
 
         //replace the text with tags
         $message_text = str_replace('{contact_name}', $contact_name, $message_text);
         $message_text = str_replace('{business_name}', $business_name, $message_text);
         $message_text = str_replace('{invoice_url}', $invoice_url, $message_text);
         $message_text = str_replace('{invoice_number}', $invoice_number, $message_text);
 
         $message_text = str_replace('{total_amount}', $total_amount, $message_text);
         $message_text = str_replace('{paid_amount}', $paid_amount, $message_text);
         $message_text = str_replace('{due_amount}', $due_amount, $message_text);
 
         //twilio
         if($default_sms_gateway->title == "twilio"){
             try {
     
                 $account_sid = config('sms.twilio.sid');
                 $auth_token = config('sms.twilio.token');
                 $twilio_number = config('sms.twilio.from');
     
                 $client = new Client_Twilio($account_sid, $auth_token);
                 $client->messages->create($receiverNumber, [
                     'from' => $twilio_number, 
                     'body' => $message_text]);
         
             } catch (Exception $e) {
                 return response()->json(['message' => $e->getMessage()], 500);
             }
         //nexmo
         }
        //  elseif($default_sms_gateway->title == "nexmo"){
        //      try {
 
        //          $basic  = new \Nexmo\Client\Credentials\Basic(env("NEXMO_KEY"), env("NEXMO_SECRET"));
        //          $client = new \Nexmo\Client($basic);
        //          $nexmo_from = env("NEXMO_FROM");
         
        //          $message = $client->message()->send([
        //              'to' => $receiverNumber,
        //              'from' => $nexmo_from,
        //              'text' => $message_text
        //          ]);
                         
        //      } catch (Exception $e) {
        //          return response()->json(['message' => $e->getMessage()], 500);
        //      }
 
        //  //---- infobip
        //  }
         elseif($default_sms_gateway->title == "infobip"){
 
             $BASE_URL = config('sms.infobip.base_url');
             $API_KEY = config('sms.infobip.api_key');
             $SENDER = config('sms.infobip.sender_from');
 
             $configuration = (new Configuration())
                 ->setHost($BASE_URL)
                 ->setApiKeyPrefix('Authorization', 'App')
                 ->setApiKey('Authorization', $API_KEY);
             
             $client = new Client_guzzle();
             
             $sendSmsApi = new SendSMSApi($client, $configuration);
             $destination = (new SmsDestination())->setTo($receiverNumber);
             $message = (new SmsTextualMessage())
                 ->setFrom($SENDER)
                 ->setText($message_text)
                 ->setDestinations([$destination]);
                 
             $request = (new SmsAdvancedTextualRequest())->setMessages([$message]);
             
             try {
                 $smsResponse = $sendSmsApi->sendSmsMessage($request);
                 echo ("Response body: " . $smsResponse);
             } catch (Throwable $apiException) {
                 echo("HTTP Code: " . $apiException->getCode() . "\n");
             }
             
         }
 
         return response()->json(['success' => true]);
 
         
     }


      // sales_send_whatsapp
    public function sales_send_whatsapp(Request $request)
    {

         //sale
         $sale = Sale::with('client')->where('deleted_at', '=', null)->findOrFail($request->id);
 
         $helpers = new helpers();
         $currency = $helpers->Get_Currency();
         
         //settings
         $settings = Setting::where('deleted_at', '=', null)->first();

         //the custom msg of sale
         $smsMessage  = SMSMessage::where('name', 'sale')->first();

         // Use the shop's configured 'sale' template when it has one; otherwise fall back to a
         // proper default greeting (so the WhatsApp message is never just the attached-invoice
         // line). Placeholders below fill in the customer name, invoice number and shop name.
         if($smsMessage && trim($smsMessage->text) !== ''){
             $message_text = $smsMessage->text;
         }else{
             $message_text = "Dear {contact_name},\n"
                 . "Thank you for your purchase! Your invoice number is {invoice_number}.\n"
                 . "If you have any questions or concerns, please don't hesitate to reach out to us. We are here to help!\n"
                 . "Best regards,\n"
                 . "{business_name}";
         }
 
         //Tags
         $random_number = Str::random(10);
         $invoice_url = \Illuminate\Support\Facades\URL::signedRoute('public.sale_invoice', ['sale' => $sale->id]); // permanent public link; PDF generated on the fly, nothing stored
         $invoice_number = $sale->Ref;
 
         $total_amount = $currency.' '.number_format($sale->GrandTotal, 2, '.', ',');
         $paid_amount  = $currency.' '.number_format($sale->paid_amount, 2, '.', ',');
         $due_amount   = $currency.' '.number_format($sale->GrandTotal - $sale->paid_amount, 2, '.', ',');
 
         $contact_name = $sale->customer_name ?: data_get($sale, 'client.name', '');
         $business_name = $settings->CompanyName;

         //receiver Number: a number TYPED by the cashier for this send wins; else the phone typed on
         // THIS invoice; else the customer's saved phone.
         $typedPhone = trim((string) $request->input('phone', ''));
         $receiverNumber = $typedPhone !== '' ? $typedPhone : ($sale->customer_phone ?: optional($sale->client)->phone);

          // Check if the phone number is empty or null
        if (empty($receiverNumber) || $receiverNumber == null || $receiverNumber == 'null' || $receiverNumber == '') {
            return response()->json(['error' => 'No phone number on this sale or its customer'], 400);
        }
 
 
         //replace the text with tags
         $message_text = str_replace('{contact_name}', $contact_name, $message_text);
         $message_text = str_replace('{business_name}', $business_name, $message_text);
         $message_text = str_replace('{invoice_url}', $invoice_url, $message_text);
         $message_text = str_replace('{invoice_number}', $invoice_number, $message_text);
 
         $message_text = str_replace('{total_amount}', $total_amount, $message_text);
         $message_text = str_replace('{paid_amount}', $paid_amount, $message_text);
         $message_text = str_replace('{due_amount}', $due_amount, $message_text);

         // Append the PUBLIC signed download link so the customer can tap it and get the invoice
         // PDF generated ON THE FLY on their phone — nothing is stored on the server. (Supersedes
         // the Nov 2 text-only policy: this is a runtime-generated, no-storage link, not a stored
         // PDF.) Skip appending if the shop's template already placed {invoice_url}.
         $message_text = trim($message_text);
         if (strpos($message_text, $invoice_url) === false) {
             $message_text .= "\n\nDownload your invoice: " . $invoice_url;
         }

        return response()->json(['message' => $message_text , 'phone' => $receiverNumber , 'invoice_url' => $invoice_url ]);


    }


    // get_today_sales
    public function get_today_sales(Request $request){

        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
        $today = Carbon::today()->toDateString();

        $data['today'] = $today;

        $data['total_sales_amount'] = Sale::where('deleted_at', '=', null)
        ->whereDate('date', $today)
        ->sum('GrandTotal');

        $data['total_amount_paid'] = Sale::where('deleted_at', '=', null)
        ->whereDate('date', $today)
        ->sum('paid_amount');

        $data['total_cash'] = PaymentSale::where('deleted_at', '=', null)
        ->whereDate('date', $today)
        ->where('Reglement', 'Cash')
        ->sum('montant');

        $data['total_credit_card'] = PaymentSale::where('deleted_at', '=', null)
        ->whereDate('date', $today)
        ->where('Reglement', 'credit card')
        ->sum('montant');

        $data['total_cheque'] = PaymentSale::where('deleted_at', '=', null)
        ->whereDate('date', $today)
        ->where('Reglement', 'cheque')
        ->sum('montant');

        return response()->json($data);


    }
    
}
