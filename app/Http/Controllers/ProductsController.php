<?php

namespace App\Http\Controllers;
use App\Models\User;
use App\Models\UserWarehouse;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CombinedProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Models\CountStock;
use App\utils\helpers;
use Carbon\Carbon;
use DB;
use Excel;
use Intervention\Image\ImageManagerStatic as Image;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use \Gumlet\ImageResize;
use App\Exports\StockExport;
use App\Imports\ProductsSheetImport;
use App\Models\ProductImport;
use App\Services\ProductImportService;
use Illuminate\Support\Facades\File;

class ProductsController extends BaseController
{

    //------------ Get ALL Products --------------\\

    public function index(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Product::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = \App\Support\Sort::field($request->SortField);
        $dir = \App\Support\Sort::dir($request->SortType);
        $helpers = new helpers();
        // Filter fields With Params to retrieve
        $columns = array(0 => 'name', 1 => 'category_id', 2 => 'brand_id', 3 => 'code');
        $param = array(0 => 'like', 1 => '=', 2 => '=', 3 => 'like');
        $data = array();

        $products = Product::with('unit', 'category', 'brand')
            ->where('deleted_at', '=', null);

        //Multiple Filter
        $Filtred = $helpers->filter($products, $columns, $param, $request)
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('products.name', 'LIKE', "%{$request->search}%")
                        ->orWhere('products.code', 'LIKE', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('category', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('brand', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });
        $totalRows = $Filtred->count();
        if($perPage == "-1"){
            $perPage = $totalRows;
        }
        $products = $Filtred->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        foreach ($products as $product) {
            $item['id'] = $product->id;
            $item['code'] = $product->code;
            $item['category'] = $product['category']->name;
            $item['brand'] = $product['brand'] ? $product['brand']->name : 'N/D';
           

            $firstimage = explode(',', $product->image);
            $item['image'] = $firstimage[0];


            if($product->type == 'is_single'){

                $item['type']  = 'Single';
                $item['name']  = $product->name;
                $item['cost']  = number_format($product->cost, 2, '.', ',');
                $item['price'] = number_format($product->price, 2, '.', ',');
                $item['unit']  = $product['unit']->ShortName;

              $product_warehouse_total_qty = product_warehouse::where('product_id', $product->id)
              ->where('deleted_at', '=', null)
              ->sum('qte');
             
              $item['quantity'] = $product_warehouse_total_qty .' '.$product['unit']->ShortName;

            }elseif($product->type == 'is_combo'){

                $item['type']  = 'Combo';
                $item['name']  = $product->name;
                $item['cost']  = number_format($product->cost, 2, '.', ',');
                $item['price'] = number_format($product->price, 2, '.', ',');
                $item['unit'] = $product['unit']->ShortName;

              $product_warehouse_total_qty = product_warehouse::where('product_id', $product->id)
              ->where('deleted_at', '=', null)
              ->sum('qte');
             
              $item['quantity'] = $product_warehouse_total_qty .' '.$product['unit']->ShortName;

              }elseif($product->type == 'is_variant'){


                  $item['type'] = 'Variable';
                  $product_variant_data = ProductVariant::where('product_id', $product->id)
                  ->where('deleted_at', '=', null)
                  ->get();

                  $item['cost'] = '';
                  $item['price'] = '';
                  $item['name'] = '';
                  $item['unit'] = $product['unit']->ShortName;

                  foreach ($product_variant_data as $product_variant) {
                      $item['cost']  .= number_format($product_variant->cost, 2, '.', ',');
                      $item['cost']  .= '<br>';
                      $item['price'] .= number_format($product_variant->price, 2, '.', ',');
                      $item['price'] .= '<br>';
                      $item['name']  .= $product_variant->name.'-'.$product->name;
                      $item['name']  .= '<br>';
                  }

                  $product_warehouse_total_qty = product_warehouse::where('product_id', $product->id)
                  ->where('deleted_at', '=', null)
                  ->sum('qte');
                 
                  $item['quantity'] = $product_warehouse_total_qty .' '.$product['unit']->ShortName;

              }else{
                  $item['type'] = 'Service';
                  $item['name'] = $product->name;
                  $item['cost'] = '----';
                  $item['quantity'] = '----';
                  $item['unit'] = '----';

                  $item['price'] = number_format($product->price, 2, '.', ',');
              }


            $data[] = $item;
        }

        //get warehouses assigned to user
        $user_auth = auth()->user();
        if($user_auth->is_all_warehouses){
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        }else{
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        $categories = Category::where('deleted_at', null)->get(['id', 'name']);
        $brands = Brand::where('deleted_at', null)
                    ->with('categories')
                    ->get(['id', 'name', 'category_id']);

        return response()->json([
            'warehouses' => $warehouses,
            'categories' => $categories,
            'brands' => $brands,
            'products' => $data,
            'totalRows' => $totalRows,
        ]);
    }

    /** Cost-from-price shops use the sale price as the cost when none is entered. Matched by NAME
     *  (ids differ between local & live), so resolve the company's name and compare. */
    private function costFromPriceEnabled($companyId): bool
    {
        if (!$companyId) return false;
        $names = array_map(fn($n) => strtolower(trim((string) $n)), (array) config('pricing.cost_from_price_companies', []));
        if (!$names) return false;
        $name = \App\Models\Company::withoutGlobalScopes()->where('id', $companyId)->value('name');
        return $name !== null && in_array(strtolower(trim($name)), $names, true);
    }

    /**
     * Audit a stock-quantity change so the owner/admin can see who changed what (set_stock / add_stock).
     * Writes a 'stock.change' activity (user auto-stamped) → surfaced on the Alerts page + the bell.
     */
    private function logStockChange($product, $warehouseId, $oldQty, $newQty, string $mode): void
    {
        try {
            $wh  = \App\Models\Warehouse::where('id', $warehouseId)->value('name');
            $fmt = fn($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
            \App\Models\ActivityLog::record(
                'stock.change',
                $product->name . ' stock ' . $fmt($oldQty) . ' → ' . $fmt($newQty) . ($wh ? ' (' . $wh . ')' : ''),
                'product', $product->id, false,
                ['old' => (float) $oldQty, 'new' => (float) $newQty, 'delta' => (float) $newQty - (float) $oldQty, 'warehouse_id' => $warehouseId, 'mode' => $mode]
            );
        } catch (\Throwable $e) { /* auditing must never break the stock change */ }
    }

    /** Clamp a discount: never negative, percent capped at 100, flat amount capped at the base price/cost. */
    private function clampDiscount($val, string $type, $base): float
    {
        $v = (float) $val;
        if ($v < 0) $v = 0.0;
        if ($type === 'amount') {
            if ($v > (float) $base) $v = (float) $base;
        } elseif ($v > 100) {
            $v = 100.0;
        }
        return $v;
    }

    //-------------- Store new  Product  ---------------\\

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Product::class);

        try {
           
            // The company this product will belong to. Product codes are unique PER COMPANY (each
            // admin/tenant owns its own catalog), so two totally separate admins may reuse the same
            // code, while one admin can never have it twice — online or offline. companyIdForWrite()
            // forces a tenant user to their own company (no cross-tenant injection) and uses the
            // selected site for a super-admin. Mirrors the DB-level UNIQUE(company_id, code) index.
            $writeCompanyId = \App\Support\Tenant::companyIdForWrite($request->company_id ?? null);

            // A product MUST belong to a company. A super-admin with no site selected resolves to a
            // NULL company here, which would create an orphaned product (invisible under every site).
            // Reject it with a clear message instead of silently corrupting the catalog — the client
            // guards this too, but this is the authoritative backstop (mirrors the offline path).
            if (empty($writeCompanyId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Select a site first (Select Site in the top bar) — a product must belong to a company.',
                ], 422);
            }

            // STORAGE LIMIT: block adding a product WITH a photo when the shop is out of storage (the
            // product row is tiny; the image is what fills space). Fail-open — only blocks on a real
            // over-limit measurement; the item can still be added without a photo.
            if ($request->hasFile('image') && \App\Support\StorageGuard::isFull($writeCompanyId)) {
                return response()->json([
                    'success' => false,
                    'message' => \App\Support\StorageGuard::message($writeCompanyId),
                ], 422);
            }

            // STRONG duplicate guard — stop the SAME product being added twice to this shop. A match is
            // either the exact code (barcode / SKU), or the same NAME (case-insensitive, trimmed, spaces
            // collapsed) in this company. Checked up front so the user gets a clear "already exists"
            // message (and the existing product's code) instead of creating a near-duplicate. Scoped
            // explicitly to the write company (withoutGlobalScopes) so it's correct for super-admins too.
            $incomingName = preg_replace('/\s+/u', ' ', trim((string) $request->input('name')));
            $incomingCode = trim((string) $request->input('code'));
            $dupBase = Product::withoutGlobalScopes()->where('company_id', $writeCompanyId)->whereNull('deleted_at');
            $dup = null;
            if ($incomingCode !== '') {
                $dup = (clone $dupBase)->where('code', $incomingCode)->first();
            }
            if (!$dup && $incomingName !== '') {
                $dup = (clone $dupBase)->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($incomingName)])->first();
            }
            if ($dup) {
                return response()->json([
                    'success'   => false,
                    'message'   => 'This product already exists in your shop: "' . $dup->name . '" (code ' . $dup->code . '). Edit that product instead of adding it again.',
                    'duplicate' => ['id' => $dup->id, 'name' => $dup->name, 'code' => $dup->code],
                ], 422);
            }

            // define validation rules for product
            $productRules = [
                'code'         => [
                    'required',
                    Rule::unique('products')->where(function ($query) use ($writeCompanyId) {
                        return $query->where('deleted_at', '=', null)
                                     ->where('company_id', $writeCompanyId);
                    }),

                    Rule::unique('product_variants')->where(function ($query) {
                        return $query->where('deleted_at', '=', null);
                    }),
                ],
                'name'         => 'required',
                'Type_barcode' => 'required',
                'category_id'  => 'required',
                'type'         => 'required',
                'tax_method'   => 'required',
                'unit_id'      => Rule::requiredIf($request->type != 'is_service'),
                'cost'         => Rule::requiredIf($request->type == 'is_single' || $request->type == 'is_combo'),
                'price'        => Rule::requiredIf($request->type != 'is_variant'),
                // Optional starting stock (non-variant products) — set at creation time.
                'opening_stock'        => 'nullable|numeric|min:0',
                'opening_warehouse_id' => 'nullable', // may arrive as "" from FormData; resolved in code
            ];


           // if type is not is_variant, add validation for variants array
            if ($request->type == 'is_variant') {
                $productRules['variants'] = [
                    'required',
                    function ($attribute, $value, $fail) use ($request) {
                        // check if array is not empty
                        if (empty($value)) {
                            $fail('The variants array is required.');
                            return;
                        }

                        // check for duplicate codes in variants array
                        $variants = json_decode($request->variants, true);

                        if($variants){
                            foreach ($variants as $variant) {
                                if (!array_key_exists('text', $variant) || empty($variant['text'])) {
                                    $fail('Variant Name cannot be empty.');
                                    return;
                                }else if(!array_key_exists('code', $variant) || empty($variant['code'])) {
                                    $fail('Variant code cannot be empty.');
                                    return;
                                }else if(!array_key_exists('cost', $variant) || empty($variant['cost'])) {
                                    $fail('Variant cost cannot be empty.');
                                    return;
                                }else if(!array_key_exists('price', $variant) || empty($variant['price'])) {
                                    $fail('Variant price cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('The variants data is invalid.');
                            return;
                        }

                       

                        //check if variant name empty
                        $names = array_column($variants, 'text');
                        if($names){
                            foreach ($names as $name) {
                                if (empty($name)) {
                                    $fail('Variant Name cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('Variant Name cannot be empty.');
                            return;
                        }

                        //check if variant cost empty
                        $all_cost = array_column($variants, 'cost');
                        if($all_cost){
                            foreach ($all_cost as $cost) {
                                if (empty($cost)) {
                                    $fail('Variant Cost cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('Variant Cost cannot be empty.');
                            return;
                        }

                        //check if variant price empty
                        $all_price = array_column($variants, 'price');
                        if($all_price){
                            foreach ($all_price as $price) {
                                if (empty($price)) {
                                    $fail('Variant Price cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('Variant Price cannot be empty.');
                            return;
                        }

                        //check if code empty
                        $codes = array_column($variants, 'code');
                        if($codes){
                            foreach ($codes as $code) {
                                if (empty($code)) {
                                    $fail('Variant code cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('Variant code cannot be empty.');
                            return;
                        }

                        //check if code Duplicate
                        if (count(array_unique($codes)) !== count($codes)) {
                            $fail('Duplicate codes found in variants array.');
                            return;
                        }

                        // check for duplicate codes in product_variants table
                        $duplicateCodes = DB::table('product_variants')->tenant()
                            ->whereIn('code', $codes)
                            ->whereNull('deleted_at')
                            ->pluck('code')
                            ->toArray();
                        if (!empty($duplicateCodes)) {
                            $fail('This code : '.implode(', ', $duplicateCodes).' already used');
                        }

                        // check for duplicate codes in products table
                        $duplicateCodes_products = DB::table('products')->tenant()
                            ->whereIn('code', $codes)
                            ->whereNull('deleted_at')
                            ->pluck('code')
                            ->toArray();
                        if (!empty($duplicateCodes_products)) {
                            $fail('This code : '.implode(', ', $duplicateCodes_products).' already used');
                        }
                    },
                ];
            }



            // validate the request data
            $validatedData = $request->validate($productRules, [
                'code.unique'   => 'Product code already used.',
                'code.required' => 'This field is required',
            ]);


            // NOTE: $writeCompanyId MUST be captured — it's used inside this closure (the elite
            // cost-from-price check, the SyncOutbox record and the opening-stock sync). Omitting it
            // throws "Undefined variable $writeCompanyId" at the cost-from-price line and fails
            // EVERY single/combo product save (this is what broke the phone's "Add product").
            \DB::transaction(function () use ($request, $writeCompanyId) {

                //-- Create New Product
                $Product = new Product;

                //-- Field Required
                $Product->type         = $request['type'];
                $Product->name         = $request['name'];
                $Product->code         = $request['code'];
                $Product->Type_barcode = $request['Type_barcode'];
                $Product->category_id  = $request['category_id'];
                $Product->brand_id     = $request['brand_id'];
                $Product->note         = $request['note'];
                $Product->salt         = ($request['salt'] ?? '') !== '' ? $request['salt'] : null;  // generic / formula (pharmacy)
                // Per-product default discount (auto-applied as the line discount in Quick Sale / POS).
                $Product->default_discount      = (float) ($request['default_discount'] ?? 0) ?: 0;
                $Product->default_discount_type = in_array($request['default_discount_type'] ?? '', ['percent', 'amount'], true) ? $request['default_discount_type'] : 'percent';
                // Cost discount (drives the read-only "Final Cost" display).
                $Product->cost_discount         = (float) ($request['cost_discount'] ?? 0) ?: 0;
                $Product->cost_discount_type    = in_array($request['cost_discount_type'] ?? '', ['percent', 'amount'], true) ? $request['cost_discount_type'] : 'percent';
                // Clamp: never negative; percent ≤ 100; flat amount ≤ the price/cost.
                $Product->default_discount = $this->clampDiscount($Product->default_discount, $Product->default_discount_type, (float) ($request['price'] ?? 0));
                $Product->cost_discount    = $this->clampDiscount($Product->cost_discount, $Product->cost_discount_type, (float) ($request['cost'] ?? 0));
                $Product->TaxNet       = $request['TaxNet'] ? $request['TaxNet'] : 0;
                $Product->tax_method   = $request['tax_method'];


                 //-- check if type is_single
                 if($request['type'] == 'is_single' || $request['type'] == 'is_combo'){
                    $Product->price = $request['price'];
                    $Product->wholesale_price = $request['wholesale_price'] !== null && $request['wholesale_price'] !== '' ? $request['wholesale_price'] : null;
                    $Product->wholesale_qty = $request['wholesale_qty'] !== null && $request['wholesale_qty'] !== '' ? $request['wholesale_qty'] : null;
                    $Product->cost  = $request['cost'];
                    // Elite: no purchase cost entered → use the sale price as the cost.
                    if ($this->costFromPriceEnabled($writeCompanyId) && (float) $Product->cost <= 0 && (float) $Product->price > 0) {
                        $Product->cost = $Product->price;
                    }

                    $Product->unit_id = $request['unit_id'];
                    $Product->unit_sale_id = $request['unit_sale_id'] ? $request['unit_sale_id'] : $request['unit_id'];
                    $Product->unit_purchase_id = $request['unit_purchase_id'] ? $request['unit_purchase_id'] : $request['unit_id'];


                    $Product->stock_alert = $request['stock_alert'] ? $request['stock_alert'] : 0;

                    $manage_stock = 1;

                //-- check if type is_variant
                }elseif($request['type'] == 'is_variant'){

                    $Product->price = 0;
                    $Product->cost  = 0;

                    $Product->unit_id = $request['unit_id'];
                    $Product->unit_sale_id = $request['unit_sale_id'] ? $request['unit_sale_id'] : $request['unit_id'];
                    $Product->unit_purchase_id = $request['unit_purchase_id'] ? $request['unit_purchase_id'] : $request['unit_id'];

                    $Product->stock_alert = $request['stock_alert'] ? $request['stock_alert'] : 0;

                    $manage_stock = 1;

                //-- check if type is_service
                }else{
                    $Product->price = $request['price'];
                    $Product->wholesale_price = $request['wholesale_price'] !== null && $request['wholesale_price'] !== '' ? $request['wholesale_price'] : null;
                    $Product->wholesale_qty = $request['wholesale_qty'] !== null && $request['wholesale_qty'] !== '' ? $request['wholesale_qty'] : null;
                    $Product->cost  = 0;

                    $Product->unit_id = NULL;
                    $Product->unit_sale_id = NULL;
                    $Product->unit_purchase_id = NULL;

                    $Product->stock_alert = 0;

                    $manage_stock = 0;

                }
                
                $Product->is_variant = $request['is_variant'] == 'true' ? 1 : 0;
                $Product->is_imei = $request['is_imei'] == 'true' ? 1 : 0;
                $Product->not_selling = $request['not_selling'] == 'true' ? 1 : 0;

                if ($request->hasFile('image')) {

                    $image = $request->file('image');
                    abort_unless($image->isValid() && in_array(strtolower($image->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true), 422, 'Invalid image file.');
                    $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());
    
                    $image_resize = Image::make($image->getRealPath());
                    $image_resize->resize(200, 200);
                    $image_resize->save(public_path('/images/products/' . $filename));
    
                } else {
                    $filename = 'no-image.png';
                }
              

                $Product->image = $filename;
                // Custom spec attributes (shop-defined fields, e.g. Warranty / Material).
                $Product->attributes = $this->parseAttributesInput($request->input('attributes'));
                $Product->save();


                if ($request['type'] == 'is_combo') {
                    $materiels = json_decode($request['materiels'], true);
        
                    $syncData = [];
                    foreach ($materiels as $materiel) {
                        $syncData[$materiel['product_id']] = ['quantity' => $materiel['quantity']];
                    }
        
                    // Sync the combined products
                    $Product->combinedProducts()->sync($syncData);
                }

               // Store Variants Product
               if ($request['type'] == 'is_variant') {
                    $variants = json_decode($request->variants);

                    foreach ($variants as $variant) {
                        $Product_variants_data[] = [
                            'product_id' => $Product->id,
                            'name'  => $variant->text,
                            'cost'  => $variant->cost,
                            'price' => $variant->price,
                            'code'  => $variant->code,
                        ];
                    }
                    ProductVariant::insert($Product_variants_data);
                }

                //--Store Product Warehouse
                $warehouses = Warehouse::where('deleted_at', null)->pluck('id')->toArray();
                if ($warehouses) {
                    $Product_variants = ProductVariant::where('product_id', $Product->id)
                        ->where('deleted_at', null)
                        ->get();
                    foreach ($warehouses as $warehouse) {
                        if ($request['is_variant'] == 'true') {
                            foreach ($Product_variants as $product_variant) {

                                $product_warehouse[] = [
                                    'product_id'         => $Product->id,
                                    'warehouse_id'       => $warehouse,
                                    'product_variant_id' => $product_variant->id,
                                    'manage_stock'       => $manage_stock,
                                    // Bulk insert() bypasses the BelongsToCompany auto-stamp,
                                    // so set company_id explicitly from the product — otherwise
                                    // the new stock rows are hidden by the tenant scope.
                                    'company_id'         => $Product->company_id,
                                ];
                            }
                        } else {
                            $product_warehouse[] = [
                                'product_id'   => $Product->id,
                                'warehouse_id' => $warehouse,
                                'manage_stock' => $manage_stock,
                                'company_id'   => $Product->company_id,
                            ];
                        }
                    }
                    product_warehouse::insert($product_warehouse);

                    // Opening stock (non-variant, stock-managed products only): set the starting
                    // quantity on the chosen warehouse (default = first warehouse) so the product
                    // isn't created at 0. The rows were just inserted above with qte = 0.
                    $openingStock = (float) ($request['opening_stock'] ?? 0);
                    if ($openingStock > 0 && $request['is_variant'] != 'true' && $request['type'] != 'is_service') {
                        $openingWh = $request['opening_warehouse_id'] ?: $warehouses[0];
                        if (in_array($openingWh, $warehouses)) {
                            product_warehouse::where('product_id', $Product->id)
                                ->where('warehouse_id', $openingWh)
                                ->whereNull('product_variant_id')
                                ->update(['qte' => $openingStock]);
                        }
                    }
                }

            }, 10);

            // DESKTOP→CLOUD product sync: record this new product to the outbox so sync:push
            // replays it on the cloud (offline/sync_ops → OfflineEntities 'product'). No-op on
            // the cloud (captureEnabled() false there). The create ran inside the closure, so
            // find the row by its unique (company_id, code). company_id is sent explicitly so
            // the cloud replay stamps the RIGHT company (the sync token's user company), and the
            // image is dropped (files don't replay; the cloud keeps its default image).
            if (\App\Models\SyncOutbox::captureEnabled()) {
                $newProduct = Product::withoutGlobalScopes()
                    ->where('company_id', $writeCompanyId)
                    ->where('code', $request['code'])
                    ->whereNull('deleted_at')
                    ->orderByDesc('id')
                    ->first();
                if ($newProduct) {
                    \App\Models\SyncOutbox::record('product', array_merge($request->except(['image']), ['company_id' => $writeCompanyId]), $writeCompanyId, $newProduct->id, $newProduct->code);
                }
            }

            // Opening stock: mirror the Add-Stock sync so the desktop/offline copy + the shops get
            // the starting quantity too, and log it. (The qte itself was set in the transaction.)
            $openingStock = (float) ($request['opening_stock'] ?? 0);
            if ($openingStock > 0 && $request['is_variant'] != 'true' && $request['type'] != 'is_service') {
                $createdProduct = Product::withoutGlobalScopes()
                    ->where('company_id', $writeCompanyId)
                    ->where('code', $request['code'])
                    ->whereNull('deleted_at')
                    ->orderByDesc('id')
                    ->first();
                $warehouses = Warehouse::where('deleted_at', null)->pluck('id')->toArray();
                $openingWh  = $request['opening_warehouse_id'] ?: ($warehouses[0] ?? null);
                if ($createdProduct && $openingWh) {
                    // DESKTOP→CLOUD replay (no-op on the cloud where captureEnabled() is false).
                    if (\App\Models\SyncOutbox::captureEnabled()) {
                        \App\Models\SyncOutbox::record('add_stock', [
                            'product_id'   => $createdProduct->id,
                            'warehouse_id' => $openingWh,
                            'quantity'     => $openingStock,
                            'code'         => $createdProduct->code,
                        ], $createdProduct->company_id, $createdProduct->id, null);
                    }
                    // CLOUD→shops: push the opening quantity down as a +delta (skip replayed adds).
                    if (empty($request->client_uuid)) {
                        \App\Support\StockSync::recordDelta($createdProduct->company_id, $createdProduct->id, $openingWh, null, $openingStock, 'add_stock');
                    }
                    \App\Models\ActivityLog::record('product.add_stock', 'Opening stock ' . $openingStock . ' for ' . $createdProduct->name, 'product', $createdProduct->id, false, ['qty' => $openingStock, 'warehouse_id' => $openingWh]);
                }
            }

            return response()->json(['success' => true]);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'msg' => 'error',
                'errors' => $e->errors(),
            ], 422);
        }

    }

    //-------------- Quick Add Stock (top-up a product's stock in a warehouse) ------\\
    //-------------------------------------------------------------------------------\\

    public function add_stock(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);

        $request->validate([
            'product_id'   => 'required|integer',
            'warehouse_id' => 'required|integer',
            'quantity'     => 'required|numeric|gt:0',
        ]);

        // Cross-device sync (desktop→cloud replay): the product_id was assigned on the other
        // system — re-resolve it to THIS company's product by code. No-op online (no code / id
        // already correct).
        $writeCompanyId = \App\Support\Tenant::companyIdForWrite($request->company_id ?? null);
        if ($writeCompanyId) {
            $request->merge(['product_id' => \App\Support\ProductResolver::canonical($writeCompanyId, ['product_id' => $request->product_id, 'code' => $request->code])]);
        }

        $variantId = $request->product_variant_id ?: null;

        // Product must belong to the current tenant (global scope) — 404 otherwise.
        $product = Product::findOrFail($request->product_id);

        // Snapshot the quantity BEFORE the top-up so we can audit old → new.
        $oldQty = (float) (product_warehouse::where('product_id', $product->id)
            ->where('warehouse_id', $request->warehouse_id)
            ->where('product_variant_id', $variantId)->value('qte') ?? 0);

        \DB::transaction(function () use ($request, $variantId, $product) {
            $pw = product_warehouse::where('product_id', $product->id)
                ->where('warehouse_id', $request->warehouse_id)
                ->where('product_variant_id', $variantId)
                ->first();

            if ($pw) {
                // Add to whatever is already there (decimals supported — qte is double).
                $pw->qte = ($pw->qte ?? 0) + $request->quantity;
                $pw->save();
            } else {
                // No stock row yet for this warehouse — create one. save() runs the
                // BelongsToCompany creating hook, so company_id is stamped correctly.
                $pw = new product_warehouse();
                $pw->product_id         = $product->id;
                $pw->warehouse_id       = $request->warehouse_id;
                $pw->product_variant_id = $variantId;
                $pw->qte                = $request->quantity;
                $pw->manage_stock       = 1;
                $pw->save();
            }
        });

        // DESKTOP→CLOUD: queue this stock top-up so sync:push replays it on the cloud
        // (offline/sync_ops → OfflineEntities 'add_stock'). Carry the product CODE so the cloud
        // resolves the right product across the two id-spaces. No-op on the cloud.
        if (\App\Models\SyncOutbox::captureEnabled()) {
            $payload = $request->all();
            $payload['code'] = Product::withoutGlobalScopes()->where('id', $product->id)->value('code');
            \App\Models\SyncOutbox::record('add_stock', $payload, $product->company_id, $product->id, null);
        }

        // CLOUD→shops: a cloud-UI stock top-up flows DOWN as a +delta. Skipped for a replayed
        // desktop add (carries client_uuid) — that stock is the shop's own.
        if (empty($request->client_uuid)) {
            \App\Support\StockSync::recordDelta($product->company_id, $product->id, $request->warehouse_id, $variantId, (float) $request->quantity, 'add_stock');
            // Audit who topped up the stock (skip replayed desktop ops).
            $this->logStockChange($product, $request->warehouse_id, $oldQty, $oldQty + (float) $request->quantity, 'add');
        }

        return response()->json(['success' => true, 'message' => 'Stock added.']);
    }

    //-------------- Set a product's Wholesale rate from the Sale screen  -------\\
    //--------------------------------------------------------------------------\\
    /**
     * Quick-set a product's (or variant's) wholesale rate straight from the POS/Quick-Sale
     * "Sell at Wholesale Rate" popup. The screen sends the price in SALE-UNIT terms (the same
     * figure it shows as the line's current price), so we reverse the sale-unit conversion to
     * store the base wholesale_price the rest of the app expects. Saving the model lets the
     * normal product sync carry the new rate down to the shops (same path as a product edit).
     * Echoes back the per-sale-unit wholesale price so the cart line can switch instantly.
     */
    public function set_wholesale(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);

        $request->validate([
            'product_id'           => 'required|integer',
            'wholesale_unit_price' => 'required|numeric|gt:0',
        ]);

        $product   = Product::findOrFail($request->product_id);
        $variantId = $request->product_variant_id ?: null;

        // Reverse applyUnit() (show_product_data) so we persist the base wholesale_price:
        //   operator '/':  unit = base / value   →  base = unit * value
        //   operator '*':  unit = base * value   →  base = unit / value
        $unitPrice = (float) $request->wholesale_unit_price;
        $unit      = $product->unitSale;
        if ($unit && $unit->operator_value) {
            $base = $unit->operator == '/'
                ? $unitPrice * $unit->operator_value
                : $unitPrice / $unit->operator_value;
        } else {
            $base = $unitPrice;
        }

        $wsQty = ($request->wholesale_qty !== null && $request->wholesale_qty !== '')
            ? (float) $request->wholesale_qty : null;

        if ($variantId) {
            $variant = \App\Models\ProductVariant::where('product_id', $product->id)
                ->where('id', $variantId)->firstOrFail();
            $variant->wholesale_price = $base;
            if ($wsQty !== null) { $variant->wholesale_qty = $wsQty; }
            $variant->save();
        } else {
            $product->wholesale_price = $base;
            if ($wsQty !== null) { $product->wholesale_qty = $wsQty; }
            $product->save();
        }

        return response()->json([
            'success'              => true,
            'wholesale_unit_price' => $unitPrice,
            'wholesale_qty'        => $wsQty !== null ? $wsQty : ($variantId ? null : $product->wholesale_qty),
        ]);
    }

    //-------------- Set Stock to an absolute value N  ---------------\\
    //----------------------------------------------------------------\\
    /**
     * Set a product's stock in a warehouse to an exact number N (not an increment).
     * The change is applied as a DELTA (N − current) so, when it flows to the shops, their own
     * offline sales made in the meantime are preserved — the shop converges toward N adjusted for
     * what it has sold, never a blind overwrite that would wipe unsynced sales.
     */
    public function set_stock(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);

        $request->validate([
            'product_id'   => 'required|integer',
            'warehouse_id' => 'required|integer',
            'quantity'     => 'required|numeric|min:0', // the TARGET absolute quantity (N)
        ]);

        // Cross-device (desktop→cloud replay): re-resolve the product by code to THIS company's row.
        $writeCompanyId = \App\Support\Tenant::companyIdForWrite($request->company_id ?? null);
        if ($writeCompanyId) {
            $request->merge(['product_id' => \App\Support\ProductResolver::canonical($writeCompanyId, ['product_id' => $request->product_id, 'code' => $request->code])]);
        }

        $variantId = $request->product_variant_id ?: null;
        $product   = Product::findOrFail($request->product_id);
        $target    = (float) $request->quantity;

        $delta = 0.0;
        \DB::transaction(function () use ($request, $variantId, $product, $target, &$delta) {
            $pw = product_warehouse::where('product_id', $product->id)
                ->where('warehouse_id', $request->warehouse_id)
                ->where('product_variant_id', $variantId)
                ->first();
            if ($pw) {
                $delta   = $target - (float) ($pw->qte ?? 0);
                $pw->qte = $target;
                $pw->save();
            } else {
                $delta = $target;
                $pw = new product_warehouse();
                $pw->product_id         = $product->id;
                $pw->warehouse_id       = $request->warehouse_id;
                $pw->product_variant_id = $variantId;
                $pw->qte                = $target;
                $pw->manage_stock       = 1;
                $pw->save();
            }
        });

        // DESKTOP→CLOUD: queue so a shop's own set-stock pushes up (replays 'set_stock' on the cloud).
        if (\App\Models\SyncOutbox::captureEnabled()) {
            $payload = $request->all();
            $payload['code'] = Product::withoutGlobalScopes()->where('id', $product->id)->value('code');
            \App\Models\SyncOutbox::record('set_stock', $payload, $product->company_id, $product->id, null);
        }

        // CLOUD→shops: record the net change so a central "Set stock to N" reaches the shops as a
        // delta. Skipped for a replayed desktop set (carries client_uuid).
        if (empty($request->client_uuid)) {
            \App\Support\StockSync::recordDelta($product->company_id, $product->id, $request->warehouse_id, $variantId, $delta, 'set_stock');
            // Audit who set the stock (old = target − delta). Skip replayed desktop ops.
            $this->logStockChange($product, $request->warehouse_id, $target - $delta, $target, 'set');
        }

        return response()->json(['success' => true, 'message' => 'Stock updated.']);
    }

    //-------------- Update Product  ---------------\\
    //-----------------------------------------------\\

    public function update(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'update', Product::class);
        try {
            
             // Product codes are unique PER COMPANY (see store()): scope the check to this write's
             // company so a different admin's identical code never blocks the edit, and ignore this
             // product's own row.
             $writeCompanyId = \App\Support\Tenant::companyIdForWrite($request->company_id ?? null);

             // STORAGE LIMIT: block attaching a NEW photo on edit when the shop is out of storage.
             // Fail-open; all other edits go through (only a new image upload is blocked when full).
             if ($request->hasFile('image') && \App\Support\StorageGuard::isFull($writeCompanyId)) {
                 return response()->json([
                     'success' => false,
                     'message' => \App\Support\StorageGuard::message($writeCompanyId),
                 ], 422);
             }

             // define validation rules for product
             $productRules = [
                'code'         => [
                    'required',

                    Rule::unique('products')->ignore($id)->where(function ($query) use ($writeCompanyId) {
                        return $query->where('deleted_at', '=', null)
                                     ->where('company_id', $writeCompanyId);
                    }),

                    Rule::unique('product_variants')->ignore($id, 'product_id')->where(function ($query) {
                        return $query->where('deleted_at', '=', null);
                    }),
                ],
                'name'        => 'required',
                'category_id' => 'required',
                'tax_method'  => 'required',
                'type'        => 'required',
                'unit_id'     => Rule::requiredIf($request->type != 'is_service'),
                'cost'        => Rule::requiredIf($request->type == 'is_single' || $request->type == 'is_combo'),
                'price'       => Rule::requiredIf($request->type != 'is_variant'),
            ];



           // if type is not is_variant, add validation for variants array
            if ($request->type == 'is_variant') {
                $productRules['variants'] = [
                    'required',
                    function ($attribute, $value, $fail) use ($request, $id) {
                        // check if array is not empty
                        if (empty($value)) {
                            $fail('The variants array is required.');
                            return;
                        }
                        // check for duplicate codes in variants array
                        $variants = $request->variants;
                       

                        if($variants){
                            foreach ($variants as $variant) {
                                if (!array_key_exists('text', $variant) || empty($variant['text'])) {
                                    $fail('Variant Name cannot be empty.');
                                    return;
                                }else if(!array_key_exists('code', $variant) || empty($variant['code'])) {
                                    $fail('Variant code cannot be empty.');
                                    return;
                                }else if(!array_key_exists('cost', $variant) || empty($variant['cost'])) {
                                    $fail('Variant cost cannot be empty.');
                                    return;
                                }else if(!array_key_exists('price', $variant) || empty($variant['price'])) {
                                    $fail('Variant price cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('The variants data is invalid.');
                            return;
                        }

                        //check if variant name empty
                        $names = array_column($variants, 'text');
                        if($names){
                            foreach ($names as $name) {
                                if (empty($name)) {
                                    $fail('Variant Name cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('Variant Name cannot be empty.');
                            return;
                        }

                        //check if variant cost empty
                        $all_cost = array_column($variants, 'cost');
                        if($all_cost){
                            foreach ($all_cost as $cost) {
                                if (empty($cost)) {
                                    $fail('Variant Cost cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('Variant Cost cannot be empty.');
                            return;
                        }

                        //check if variant price empty
                        $all_price = array_column($variants, 'price');
                        if($all_price){
                            foreach ($all_price as $price) {
                                if (empty($price)) {
                                    $fail('Variant Price cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('Variant Price cannot be empty.');
                            return;
                        }

                        //check if code empty
                        $codes = array_column($variants, 'code');
                        if($codes){
                            foreach ($codes as $code) {
                                if (empty($code)) {
                                    $fail('Variant code cannot be empty.');
                                    return;
                                }
                            }
                        }else{
                            $fail('Variant code cannot be empty.');
                            return;
                        }

                        //check if code Duplicate
                        if (count(array_unique($codes)) !== count($codes)) {
                            $fail('Duplicate codes found in variants array.');
                            return;
                        }

                        
                        // check for duplicate codes in product_variants table
                        $duplicateCodes = DB::table('product_variants')->tenant()
                            ->where(function ($query) use ($id) {
                                $query->where('product_id', '<>', $id);
                            })
                            ->whereIn('code', $codes)
                            ->whereNull('deleted_at')
                            ->pluck('code')
                            ->toArray();
                        if (!empty($duplicateCodes)) {
                            $fail('This code : '.implode(', ', $duplicateCodes).' already used');
                        }

                        // check for duplicate codes in products table
                        $duplicateCodes_products = DB::table('products')->tenant()
                            ->where('id', '!=', $id)
                            ->whereIn('code', $codes)
                            ->whereNull('deleted_at')
                            ->pluck('code')
                            ->toArray();
                        if (!empty($duplicateCodes_products)) {
                            $fail('This code : '.implode(', ', $duplicateCodes_products).' already used');
                        }
                    },
                ];
            }



            // validate the request data
            $validatedData = $request->validate($productRules, [
                'code.unique'   => 'Product code already used.',
                'code.required' => 'This field is required',
            ]);


            \DB::transaction(function () use ($request, $id) {

                $Product = Product::where('id', $id)
                    ->where('deleted_at', '=', null)
                    ->first();

                //-- Update Product
                $Product->type = $request['type'];
                $Product->name = $request['name'];
                $Product->code = $request['code'];
                $Product->Type_barcode = $request['Type_barcode'];
                $Product->category_id = $request['category_id'];
                $Product->brand_id = $request['brand_id'] == 'null' ?Null: $request['brand_id'];
                $Product->TaxNet = $request['TaxNet'];
                $Product->tax_method = $request['tax_method'];
                $Product->note = $request['note'];

                 //-- check if type is_single
                 if($request['type'] == 'is_single' || $request['type'] == 'is_combo'){
                    $Product->price = $request['price'];
                    $Product->wholesale_price = $request['wholesale_price'] !== null && $request['wholesale_price'] !== '' ? $request['wholesale_price'] : null;
                    $Product->wholesale_qty = $request['wholesale_qty'] !== null && $request['wholesale_qty'] !== '' ? $request['wholesale_qty'] : null;
                    $Product->cost  = $request['cost'];
                    // Elite: no purchase cost entered → use the sale price as the cost.
                    if ($this->costFromPriceEnabled($Product->company_id) && (float) $Product->cost <= 0 && (float) $Product->price > 0) {
                        $Product->cost = $Product->price;
                    }

                    $Product->unit_id = $request['unit_id'];
                    $Product->unit_sale_id = $request['unit_sale_id'] ? $request['unit_sale_id'] : $request['unit_id'];
                    $Product->unit_purchase_id = $request['unit_purchase_id'] ? $request['unit_purchase_id'] : $request['unit_id'];


                    $Product->stock_alert = $request['stock_alert'] ? $request['stock_alert'] : 0;
                    $Product->is_variant = 0;

                    $manage_stock = 1;

                //-- check if type is_variant
                }elseif($request['type'] == 'is_variant'){

                    $Product->price = 0;
                    $Product->cost  = 0;

                    $Product->unit_id = $request['unit_id'];
                    $Product->unit_sale_id = $request['unit_sale_id'] ? $request['unit_sale_id'] : $request['unit_id'];
                    $Product->unit_purchase_id = $request['unit_purchase_id'] ? $request['unit_purchase_id'] : $request['unit_id'];

                    $Product->stock_alert = $request['stock_alert'] ? $request['stock_alert'] : 0;
                    $Product->is_variant = 1;
                    $manage_stock = 1;

                //-- check if type is_service
                }else{
                    $Product->price = $request['price'];
                    $Product->wholesale_price = $request['wholesale_price'] !== null && $request['wholesale_price'] !== '' ? $request['wholesale_price'] : null;
                    $Product->wholesale_qty = $request['wholesale_qty'] !== null && $request['wholesale_qty'] !== '' ? $request['wholesale_qty'] : null;
                    $Product->cost  = 0;

                    $Product->unit_id = NULL;
                    $Product->unit_sale_id = NULL;
                    $Product->unit_purchase_id = NULL;

                    $Product->stock_alert = 0;
                    $Product->is_variant = 0;
                    $manage_stock = 0;

                }

                if ($request['type'] == 'is_combo') {
                    $materiels = json_decode($request['materiels'], true);
        
                    $syncData = [];
                    foreach ($materiels as $materiel) {
                        $syncData[$materiel['product_id']] = ['quantity' => $materiel['quantity']];
                    }
        
                    // Sync the combined products
                    $Product->combinedProducts()->sync($syncData);
                }


            
                $Product->is_imei = $request['is_imei'] == 'true' ? 1 : 0;
                $Product->not_selling = $request['not_selling'] == 'true' ? 1 : 0;
                
                // Store Variants Product
                $oldVariants = ProductVariant::where('product_id', $id)
                    ->where('deleted_at', null)
                    ->get();

                $warehouses = Warehouse::where('deleted_at', null)
                    ->pluck('id')
                    ->toArray();


                if ($request['type'] == 'is_variant') {

                    if ($oldVariants->isNotEmpty()) {
                        $new_variants_id = [];
                        $var = 'id';

                        foreach ($request['variants'] as $new_id) {
                            if (array_key_exists($var, $new_id)) {
                                $new_variants_id[] = $new_id['id'];
                            } else {
                                $new_variants_id[] = 0;
                            }
                        }

                        foreach ($oldVariants as $key => $value) {
                            $old_variants_id[] = $value->id;

                            // Delete Variant
                            if (!in_array($old_variants_id[$key], $new_variants_id)) {
                                $ProductVariant = ProductVariant::findOrFail($value->id);
                                $ProductVariant->deleted_at = Carbon::now();
                                $ProductVariant->save();

                                $ProductWarehouse = product_warehouse::where('product_variant_id', $value->id)
                                    ->update(['deleted_at' => Carbon::now()]);
                            }
                        }

                        foreach ($request['variants'] as $key => $variant) {
                            if (array_key_exists($var, $variant)) {

                                $ProductVariantDT = new ProductVariant;
                                //-- Field Required
                                $ProductVariantDT->product_id = $variant['product_id'];
                                $ProductVariantDT->name = $variant['text'];
                                $ProductVariantDT->price = $variant['price'];
                                $ProductVariantDT->cost = $variant['cost'];
                                $ProductVariantDT->code = $variant['code'];

                                $ProductVariantUP['product_id'] = $variant['product_id'];
                                $ProductVariantUP['code'] = $variant['code'];
                                $ProductVariantUP['name'] = $variant['text'];
                                $ProductVariantUP['price'] = $variant['price'];
                                $ProductVariantUP['cost'] = $variant['cost'];

                            } else {
                                $ProductVariantDT = new ProductVariant;

                                 //-- Field Required
                                 $ProductVariantDT->product_id = $id;
                                 $ProductVariantDT->code = $variant['code'];
                                 $ProductVariantDT->name = $variant['text'];
                                 $ProductVariantDT->price = $variant['price'];
                                 $ProductVariantDT->cost = $variant['cost'];

                                 $ProductVariantUP['product_id'] = $id;
                                 $ProductVariantUP['code'] = $variant['code'];
                                 $ProductVariantUP['name'] = $variant['text'];
                                 $ProductVariantUP['price'] = $variant['price'];
                                 $ProductVariantUP['cost'] = $variant['cost'];
                                 $ProductVariantUP['qty'] = 0.00;
                            }

                            if (!in_array($new_variants_id[$key], $old_variants_id)) {
                                $ProductVariantDT->save();

                                //--Store Product warehouse
                                if ($warehouses) {
                                    $product_warehouse= [];
                                    foreach ($warehouses as $warehouse) {

                                        $product_warehouse[] = [
                                            'product_id'         => $id,
                                            'warehouse_id'       => $warehouse,
                                            'product_variant_id' => $ProductVariantDT->id,
                                            'manage_stock'       => $manage_stock,
                                        ];

                                    }
                                    product_warehouse::insert($product_warehouse);
                                }
                            } else {
                                ProductVariant::where('id', $variant['id'])->update($ProductVariantUP);
                            }
                        }

                    } else {
                        $ProducttWarehouse = product_warehouse::where('product_id', $id)
                            ->update([
                                'deleted_at' => Carbon::now(),
                            ]);

                        foreach ($request['variants'] as $variant) {
                            $product_warehouse_DT = [];
                            $ProductVarDT = new ProductVariant;

                           //-- Field Required
                           $ProductVarDT->product_id = $id;
                           $ProductVarDT->code = $variant['code'];
                           $ProductVarDT->name = $variant['text'];
                           $ProductVarDT->cost = $variant['cost'];
                           $ProductVarDT->price = $variant['price'];
                           $ProductVarDT->save();


                            //-- Store Product warehouse
                            if ($warehouses) {
                                foreach ($warehouses as $warehouse) {

                                    $product_warehouse_DT[] = [
                                        'product_id'         => $id,
                                        'warehouse_id'       => $warehouse,
                                        'product_variant_id' => $ProductVarDT->id,
                                        'manage_stock'       => $manage_stock,
                                    ];
                                }

                                product_warehouse::insert($product_warehouse_DT);
                            }
                        }

                    }
                } else {
                    if ($oldVariants->isNotEmpty()) {
                        foreach ($oldVariants as $old_var) {
                            $var_old = ProductVariant::where('product_id', $old_var['product_id'])
                                ->where('deleted_at', null)
                                ->first();
                            $var_old->deleted_at = Carbon::now();
                            $var_old->save();

                            $ProducttWarehouse = product_warehouse::where('product_variant_id', $old_var['id'])
                                ->update([
                                    'deleted_at' => Carbon::now(),
                                ]);
                        }

                        if ($warehouses) {
                            foreach ($warehouses as $warehouse) {

                                $product_warehouse[] = [
                                    'product_id'         => $id,
                                    'warehouse_id'       => $warehouse,
                                    'product_variant_id' => null,
                                    'manage_stock'       => $manage_stock,
                                ];

                            }
                            product_warehouse::insert($product_warehouse);
                        }
                    }
                }

                $currentImage = $Product->image;
                if ($currentImage && $request->hasFile('image') && $request->image != $currentImage) {
                    $image = $request->file('image');
                    $path = public_path() . '/images/products';
                    $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());

                    $image_resize = Image::make($image->getRealPath());
                    $image_resize->resize(200, 200);
                    $image_resize->save(public_path('/images/products/' . $filename));

                    $BrandImage = $path . '/' . $currentImage;
                    if (file_exists($BrandImage)) {
                        if ($currentImage != 'no-image.png') {
                            @unlink($BrandImage);
                        }
                    }
                } else if (!$currentImage && $request->hasFile('image') && $request->image !='null'){
                    $image = $request->file('image');
                    $path = public_path() . '/images/products';
                    $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());

                    $image_resize = Image::make($image->getRealPath());
                    $image_resize->resize(200, 200);
                    $image_resize->save(public_path('/images/products/' . $filename));
                }

                else {
                    $filename = $currentImage?$currentImage:'no-image.png';
                }

                $Product->image = $filename;
                // Custom spec attributes (shop-defined fields, e.g. Warranty / Material).
                if ($request->has('attributes')) {
                    $Product->attributes = $this->parseAttributesInput($request->input('attributes'));
                }
                // Generic salt / formula (pharmacy search).
                if ($request->has('salt')) {
                    $Product->salt = ($request['salt'] ?? '') !== '' ? $request['salt'] : null;
                }
                // Per-product default discount.
                if ($request->has('default_discount')) {
                    $Product->default_discount = (float) ($request['default_discount'] ?? 0) ?: 0;
                    $Product->default_discount_type = in_array($request['default_discount_type'] ?? '', ['percent', 'amount'], true) ? $request['default_discount_type'] : 'percent';
                }
                // Cost discount.
                if ($request->has('cost_discount')) {
                    $Product->cost_discount = (float) ($request['cost_discount'] ?? 0) ?: 0;
                    $Product->cost_discount_type = in_array($request['cost_discount_type'] ?? '', ['percent', 'amount'], true) ? $request['cost_discount_type'] : 'percent';
                }
                // Clamp: never negative; percent ≤ 100; flat amount ≤ the price/cost.
                $Product->default_discount = $this->clampDiscount($Product->default_discount, $Product->default_discount_type, (float) $Product->price);
                $Product->cost_discount    = $this->clampDiscount($Product->cost_discount, $Product->cost_discount_type, (float) $Product->cost);
                $Product->save();

            }, 10);

            // DESKTOP→CLOUD: queue this product EDIT as an 'update' op so sync:push replays it on
            // the cloud. sync_ops resolves the target product by (company, code) because the id
            // differs across systems. No-op on the cloud (captureEnabled() false there).
            if (\App\Models\SyncOutbox::captureEnabled()) {
                $payload = $request->except(['image']);
                $payload['id']   = $id;
                $payload['code'] = $request['code'];
                \App\Models\SyncOutbox::record('product', $payload, $writeCompanyId, $id, $request['code'], 'update');
            }

            return response()->json(['success' => true]);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'msg' => 'error',
                'errors' => $e->errors(),
            ], 422);
        }

    }

    //-------------- Remove Product  ---------------\\
    //-----------------------------------------------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Product::class);

        \DB::transaction(function () use ($id) {

            $Product = Product::findOrFail($id);

            // Option A (recycle bin): KEEP the image file on soft-delete so a restored product
            // keeps its picture. The image is only removed on a permanent purge, not here.

            $Product->deleted_at = Carbon::now();
            $Product->save();

            product_warehouse::where('product_id', $id)->update([
                'deleted_at' => Carbon::now(),
            ]);

            ProductVariant::where('product_id', $id)->update([
                'deleted_at' => Carbon::now(),
            ]);

        }, 10);

        \App\Models\SyncOutbox::captureDelete('product', $id); // DESKTOP→CLOUD soft-delete (by code)

        $p = Product::find($id); // no soft-delete global scope, so the row is still fetchable
        \App\Models\ActivityLog::record('product.delete', 'Deleted product ' . ($p->name ?? ('#' . $id)), 'product', $id, true, ['code' => $p->code ?? null, 'name' => $p->name ?? null]);

        return response()->json(['success' => true]);

    }

    //-------------- Deleted products (last 30 days) — recycle bin ---------------\\
    public function deleted(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Product::class);

        $since = Carbon::now()->subDays(30)->toDateString();

        $rows = Product::whereNotNull('products.deleted_at')
            ->whereDate('products.deleted_at', '>=', $since)
            ->orderBy('products.deleted_at', 'desc')
            ->limit(200)
            ->get([
                'products.id', 'products.code', 'products.name', 'products.image', 'products.deleted_at',
                DB::raw('(SELECT COALESCE(SUM(pw.qte),0) FROM product_warehouse pw WHERE pw.product_id = products.id) as stock'),
                DB::raw('(SELECT u2.username FROM activity_logs al JOIN users u2 ON u2.id = al.user_id WHERE al.action = "product.delete" AND al.entity_id = products.id AND al.company_id = products.company_id ORDER BY al.id DESC LIMIT 1) as deleted_by'),
            ]);

        return response()->json(['success' => true, 'products' => $rows]);
    }

    //-------------- Restore a deleted product ---------------\\
    public function restore(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Product::class);

        $product = Product::whereNotNull('deleted_at')->where('id', $id)->first();
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Deleted product not found.'], 404);
        }

        \DB::transaction(function () use ($product, $id) {
            // Bring the product back, plus its stock rows + variants (soft-deleted alongside it).
            $product->deleted_at = null;
            $product->save();

            product_warehouse::where('product_id', $id)->whereNotNull('deleted_at')->update(['deleted_at' => null]);
            ProductVariant::where('product_id', $id)->whereNotNull('deleted_at')->update(['deleted_at' => null]);
        }, 10);

        // DESKTOP→CLOUD: re-send the product as an 'update' upsert so the cloud un-hides it too.
        if (\App\Models\SyncOutbox::captureEnabled()) {
            $payload = $product->toArray();
            $payload['id'] = $id;
            \App\Models\SyncOutbox::record('product', $payload, $product->company_id, $id, $product->code, 'update');
        }

        \App\Models\ActivityLog::record('product.restore', 'Restored product ' . $product->name, 'product', $id, true, ['code' => $product->code, 'name' => $product->name]);

        return response()->json(['success' => true]);
    }

    //-------------- Delete by selection  ---------------\\

    public function delete_by_selection(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Product::class);

        \DB::transaction(function () use ($request) {
            $selectedIds = $request->selectedIds;
            foreach ($selectedIds as $product_id) {

                $Product = Product::findOrFail($product_id);
                // Option A: keep the image on soft-delete so restore keeps the picture (see destroy()).
                $Product->deleted_at = Carbon::now();
                $Product->save();

                // AUDIT: log each bulk-deleted product (this path was previously unlogged).
                \App\Models\ActivityLog::record('product.delete', 'Deleted product ' . ($Product->name ?? ('#' . $product_id)), 'product', $product_id, true, ['code' => $Product->code ?? null, 'name' => $Product->name ?? null, 'bulk' => true]);

                product_warehouse::where('product_id', $product_id)->update([
                    'deleted_at' => Carbon::now(),
                ]);

                ProductVariant::where('product_id', $product_id)->update([
                    'deleted_at' => Carbon::now(),
                ]);
            }

        }, 10);

        return response()->json(['success' => true]);

    }

   
    //--------------  Show Product Details ---------------\\

    public function Get_Products_Details(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'view', Product::class);

        $Product = Product::where('deleted_at', '=', null)->findOrFail($id);
        //get warehouses assigned to user
        $user_auth = auth()->user();
        if($user_auth->is_all_warehouses){
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        }else{
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        $item['id'] = $Product->id;
        $item['type'] = $Product->type;
        $item['code'] = $Product->code;
        $item['Type_barcode'] = $Product->Type_barcode;
        $item['name'] = $Product->name;
        $item['note'] = $Product->note;
        $item['salt'] = $Product->salt ?: '';
        $item['default_discount'] = (float) ($Product->default_discount ?: 0);
        $item['default_discount_type'] = $Product->default_discount_type ?: 'percent';
        $item['cost_discount'] = (float) ($Product->cost_discount ?: 0);
        $item['cost_discount_type'] = $Product->cost_discount_type ?: 'percent';
        // Custom spec attributes (shop-defined fields) → shown on the detail page + prefill edit form.
        $item['attributes'] = is_array($Product->attributes) ? $Product->attributes : (object) [];
        $item['category'] = $Product['category']->name;
        $item['brand'] = $Product['brand'] ? $Product['brand']->name : 'N/D';
        $item['price'] = $Product->price;
        $item['wholesale_price'] = $Product->wholesale_price;
        $item['cost'] = $Product->cost;
        $item['stock_alert'] = $Product->stock_alert;
        $item['taxe'] = $Product->TaxNet;
        $item['tax_method'] = $Product->tax_method == '1' ? 'Exclusive' : 'Inclusive';

        if($Product->type == 'is_single'){
            $item['type_name']  = 'Single';
            $item['unit'] = $Product['unit']->ShortName;

        }elseif($Product->type == 'is_variant'){
            $item['type_name'] = 'Variable';
            $item['unit'] = $Product['unit']->ShortName;

        }else{
            $item['type_name'] = 'Service';
            $item['unit'] = '----';

        }

        if ($Product->type == 'is_combo') {
            $combined_products = CombinedProduct::where('product_id', $id)->with('product.unit')->get();

            $materiels = $combined_products->map(function ($combinedProduct) {
                return [
                    'name' => $combinedProduct->product->name,
                    'code' => $combinedProduct->product->code,
                    'quantity' => $combinedProduct->quantity,
                ];
            });

            $item['products_combo_data'] = $materiels;

        }

        if ($Product->is_variant) {
            $item['is_variant'] = 'yes';
            $productsVariants = ProductVariant::where('product_id', $id)
                ->where('deleted_at', null)
                ->get();
            foreach ($productsVariants as $variant) {
                $ProductVariant['code'] = $variant->code;
                $ProductVariant['name'] = $variant->name;
                $ProductVariant['cost'] = number_format($variant->cost, 2, '.', ',');
                $ProductVariant['price'] = number_format($variant->price, 2, '.', ',');

                $item['products_variants_data'][] = $ProductVariant;

                foreach ($warehouses as $warehouse) {
                    $product_warehouse = DB::table('product_warehouse')->tenant()
                        ->where('product_id', $id)
                        ->where('deleted_at', '=', null)
                        ->where('warehouse_id', $warehouse->id)
                        ->where('product_variant_id', $variant->id)
                        ->select(DB::raw('SUM(product_warehouse.qte) AS sum'))
                        ->first();

                    $war_var['mag'] = $warehouse->name;
                    $war_var['variant'] = $variant->name;
                    $war_var['qte'] = $product_warehouse->sum;
                    $item['CountQTY_variants'][] = $war_var;
                }

            }
        } else {
            $item['is_variant'] = 'no';
            $item['CountQTY_variants'] = [];
        }

        foreach ($warehouses as $warehouse) {
            $product_warehouse_data = DB::table('product_warehouse')->tenant()
                ->where('deleted_at', '=', null)
                ->where('product_id', $id)
                ->where('warehouse_id', $warehouse->id)
                ->select(DB::raw('SUM(product_warehouse.qte) AS sum'))
                ->first();

            $war['mag'] = $warehouse->name;
            $war['qte'] = $product_warehouse_data->sum;
            $item['CountQTY'][] = $war;
        }

        $firstimage = explode(',', $Product->image);
        $item['image'] = $firstimage[0];

        $data[] = $item;

        return response()->json($data[0]);

    }

    //------------ Get products By Warehouse -----------------\\

    public function Products_by_Warehouse(request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', Product::class);
        $data = [];
        // Eager-load the product's sale/purchase units — the loop below reads
        // product->unitSale / product->unitPurchase per row, which was an N+1
        // (thousands of extra queries). Loading them here cuts it to a few queries.
        $product_warehouse_data = product_warehouse::with('warehouse', 'product', 'product.unitSale', 'product.unitPurchase', 'productVariant')

        ->where(function ($query) use ($request , $id) {
                return $query->where('warehouse_id', $id)
                    ->where('deleted_at', '=', null)
                    ->where(function ($query) use ($request) {
                        return $query->whereHas('product', function ($q) use ($request) {
                            if ($request->is_sale == '1') {
                                $q->where('not_selling', '=', 0);
                            }
                        });
                    })

                    ->where(function ($query) use ($request) {
                        return $query->whereHas('product', function ($q) use ($request) {
                            if (isset($request->product_combo) && $request->product_combo == '1') {
                                $q->whereIn('type', ['is_combo', 'is_single', 'is_variant', 'is_service']);
                            } elseif (!isset($request->product_combo) || $request->product_combo == '0') {
                                $q->whereNotIn('type', ['is_combo']);
                            }
                        });
                    })

                    ->where(function ($query) use ($request) {
                        // all_stock=1 (Quick Sale): return sellable products regardless of
                        // quantity, so out-of-stock items still appear (labelled "Out of
                        // stock" in the UI). No other caller sends this flag.
                        if ($request->all_stock == '1') {
                            return $query;

                        }elseif ($request->stock == '1' && $request->product_service == '1') {
                            return $query->where('qte', '>', 0)->orWhere('manage_stock', false);

                        }elseif($request->stock == '1' && $request->product_service == '0') {
                            return $query->where('qte', '>', 0)->orWhere('manage_stock', true);

                        }else{
                            return $query->where('manage_stock', true);
                        }
                    });
        })->get();

        foreach ($product_warehouse_data as $product_warehouse) {

            if ($product_warehouse->product_variant_id) {
                $item['product_variant_id'] = $product_warehouse->product_variant_id;

                $item['code'] = $product_warehouse['productVariant']->code;
                $item['Variant'] = '['.$product_warehouse['productVariant']->name . ']' . $product_warehouse['product']->name;
                $item['name'] = '['.$product_warehouse['productVariant']->name . ']' . $product_warehouse['product']->name;
                $item['barcode'] = $product_warehouse['productVariant']->code;


                $product_price = $product_warehouse['productVariant']->price;

            } else {
                $item['product_variant_id'] = null;
                $item['Variant'] = null;
                $item['code'] = $product_warehouse['product']->code;
                $item['name'] = $product_warehouse['product']->name;
                $item['barcode'] = $product_warehouse['product']->code;

                $product_price =  $product_warehouse['product']->price;
            }

            $item['id'] = $product_warehouse->product_id;
            $item['product_type'] = $product_warehouse['product']->type;
            $item['Type_barcode'] = $product_warehouse['product']->Type_barcode;
            $firstimage = explode(',', $product_warehouse['product']->image);
            $item['image'] = $firstimage[0];

            if($product_warehouse['product']['unitSale']){

                if ($product_warehouse['product']['unitSale']->operator == '/') {
                    $item['qte_sale'] = $product_warehouse->qte * $product_warehouse['product']['unitSale']->operator_value;
                    $price = $product_price / $product_warehouse['product']['unitSale']->operator_value;
                } else {
                    $item['qte_sale'] = $product_warehouse->qte / $product_warehouse['product']['unitSale']->operator_value;
                    $price = $product_price * $product_warehouse['product']['unitSale']->operator_value;
                }

                
            }else{
                $item['qte_sale'] = $product_warehouse['product']->type!='is_service'?$product_warehouse->qte:'---';
                $price = $product_price;
            }

            if($product_warehouse['product']['unitPurchase']) {

                if ($product_warehouse['product']['unitPurchase']->operator == '/') {
                    $item['qte_purchase'] = round($product_warehouse->qte * $product_warehouse['product']['unitPurchase']->operator_value, 5);
                } else {
                    $item['qte_purchase'] = round($product_warehouse->qte / $product_warehouse['product']['unitPurchase']->operator_value, 5);
                }

            }else{
                $item['qte_purchase'] = $product_warehouse->qte;
            }

            $item['manage_stock'] = $product_warehouse->manage_stock;
            $item['qte'] = $product_warehouse['product']->type!='is_service'?$product_warehouse->qte:'---';
            $item['unitSale'] = $product_warehouse['product']['unitSale']?$product_warehouse['product']['unitSale']->ShortName:'';
            $item['unitPurchase'] = $product_warehouse['product']['unitPurchase']?$product_warehouse['product']['unitPurchase']->ShortName:'';

            if ($product_warehouse['product']->TaxNet !== 0.0) {
                //Exclusive
                if ($product_warehouse['product']->tax_method == '1') {
                    $tax_price = $price * $product_warehouse['product']->TaxNet / 100;
                    $item['Net_price'] = $price + $tax_price;
                    // Inxclusive
                } else {
                    $item['Net_price'] = $price;
                }
            } else {
                $item['Net_price'] = $price;
            }

            // --- OFFLINE POS: expose the exact fields the cart line needs, mirroring
            // ProductsController@show_product_data, so selecting a product offline can build
            // the line straight from THIS cached list (the /show_product_data call can't run
            // offline). Uses the same $price + tax computation as show_product_data. ---
            $item['Unit_price']   = $price;
            $item['fix_price']    = $product_price;
            $item['sale_unit_id'] = $product_warehouse['product']['unitSale'] ? $product_warehouse['product']['unitSale']->id : '';
            $item['tax_method']   = $product_warehouse['product']->tax_method;
            $item['tax_percent']  = $product_warehouse['product']->TaxNet;
            $item['is_imei']      = $product_warehouse['product']->is_imei;
            if ($product_warehouse['product']->TaxNet !== 0.0) {
                $item['tax_price']   = $price * $product_warehouse['product']->TaxNet / 100;
                $item['Total_price'] = $product_warehouse['product']->tax_method == '1'
                    ? $price + $item['tax_price']
                    : $price;
            } else {
                $item['tax_price']   = 0;
                $item['Total_price'] = $price;
            }

            // --- OFFLINE TRANSFER: expose the COST fields too (mirrors show_product_data),
            // so a Transfer line can be built straight from THIS cached list when the
            // /show_product_data call can't run offline. ---
            $product_cost = $product_warehouse->product_variant_id
                ? $product_warehouse['productVariant']->cost
                : $product_warehouse['product']->cost;
            if ($product_warehouse['product']['unitPurchase']) {
                if ($product_warehouse['product']['unitPurchase']->operator == '/') {
                    $cost = $product_cost / $product_warehouse['product']['unitPurchase']->operator_value;
                } else {
                    $cost = $product_cost * $product_warehouse['product']['unitPurchase']->operator_value;
                }
            } else {
                $cost = 0;
            }
            $item['Unit_cost']        = $cost;
            $item['fix_cost']         = $product_cost;
            $item['purchase_unit_id'] = $product_warehouse['product']['unitPurchase'] ? $product_warehouse['product']['unitPurchase']->id : '';
            if ($product_warehouse['product']->TaxNet !== 0.0) {
                $tax_cost = $cost * $product_warehouse['product']->TaxNet / 100;
                if ($product_warehouse['product']->tax_method == '1') {
                    $item['Net_cost']   = $cost;
                    $item['tax_cost']   = $tax_cost;
                    $item['Total_cost'] = $cost + $tax_cost;
                } else {
                    $item['Net_cost']   = $cost - $tax_cost;
                    $item['tax_cost']   = $tax_cost;
                    $item['Total_cost'] = $cost;
                }
            } else {
                $item['Net_cost']   = $cost;
                $item['tax_cost']   = 0;
                $item['Total_cost'] = $cost;
            }

            $data[] = $item;
        }

        return response()->json($data);
    }

    
    public function show($id)
    {
        //
    }
    
    
    //------------ Get product By ID -----------------\\
    public function show_product_data(Request $request, $id , $variant_id)
    {
        $this->authorizeForUser($request->user('api'), 'view', Product::class);

        $Product_data = Product::with('unit')
            ->where('id', $id)
            ->where('deleted_at', '=', null)
            ->first();

        // Clean 404 instead of a 500 when the product doesn't exist / isn't ours.
        if (!$Product_data) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        // Wholesale: when the POS passes ?wholesale=1 (a wholesale customer is selected, or the
        // manual toggle is on), use the product's wholesale_price as the base price. A NULL/0
        // wholesale_price means "no wholesale rate set" → fall back to the normal retail price.
        $wholesale = $request->boolean('wholesale');

        $data = [];
        $item['id']           = $Product_data['id'];
        $item['image']        = $Product_data['image'];
        $item['product_type'] = $Product_data['type'];
        $item['Type_barcode'] = $Product_data['Type_barcode'];

        $item['unit_id'] = $Product_data['unit']?$Product_data['unit']->id:'';
        $item['unit']    = $Product_data['unit']?$Product_data['unit']->ShortName:'';

        $item['purchase_unit_id'] = $Product_data['unitPurchase']?$Product_data['unitPurchase']->id:'';
        $item['unitPurchase']     = $Product_data['unitPurchase']?$Product_data['unitPurchase']->ShortName:'';

        $item['sale_unit_id'] = $Product_data['unitSale']?$Product_data['unitSale']->id:'';
        $item['unitSale']     = $Product_data['unitSale']?$Product_data['unitSale']->ShortName:'';

        $item['tax_method']  = $Product_data['tax_method'];
        $item['tax_percent'] = $Product_data['TaxNet'];

        $item['is_imei']     = $Product_data['is_imei'];
        $item['not_selling'] = $Product_data['not_selling'];

        //product single
        if($Product_data['type'] == 'is_single'){
            $product_price = ($wholesale && $Product_data['wholesale_price'] > 0)
                ? $Product_data['wholesale_price'] : $Product_data['price'];
            $product_cost  = $Product_data['cost'];

            $item['code'] = $Product_data['code'];
            $item['name'] = $Product_data['name'];

        //product is_variant
        }elseif($Product_data['type'] == 'is_variant'){

            $product_variant_data = ProductVariant::where('product_id', $id)
            ->where('id', $variant_id)->first();

            // Guard: a missing/mismatched variant would otherwise 500 on the array access below.
            if (!$product_variant_data) {
                return response()->json(['message' => 'Product variant not found.'], 404);
            }

            $product_price = ($wholesale && $product_variant_data['wholesale_price'] > 0)
                ? $product_variant_data['wholesale_price'] : $product_variant_data['price'];
            $product_cost  = $product_variant_data['cost'];
            $item['code'] = $product_variant_data['code'];
            $item['name'] = '['.$product_variant_data['name'].']'.$Product_data['name'];

         //product is_service
        }else{

            $product_price = ($wholesale && $Product_data['wholesale_price'] > 0)
                ? $Product_data['wholesale_price'] : $Product_data['price'];
            $product_cost  = 0;

            $item['code'] = $Product_data['code'];
            $item['name'] = $Product_data['name'];
        }

       
        //check if product has Unit sale
        if ($Product_data['unitSale']) {
            // operator_value guarded with ?: 1 so a 0/null value can't divide-by-zero (500).
            $ovs = $Product_data['unitSale']->operator_value ?: 1;
            if ($Product_data['unitSale']->operator == '/') {
                $price = $product_price / $ovs;
            } else {
                $price = $product_price * $ovs;
            }

        }else{
            $price = $product_price;
        }

        //check if product has Unit Purchase

        if ($Product_data['unitPurchase']) {
            $ovp = $Product_data['unitPurchase']->operator_value ?: 1;
            if ($Product_data['unitPurchase']->operator == '/') {
                $cost = $product_cost / $ovp;
            } else {
                $cost = $product_cost * $ovp;
            }

        }else{
            $cost = 0;
        }

        $item['Unit_cost'] = $cost;
        $item['fix_cost'] = $product_cost;
        $item['Unit_price'] = $price;
        $item['fix_price'] = $product_price;
        $item['is_wholesale'] = ($wholesale && $Product_data['wholesale_price'] > 0) ? 1 : 0;
        // Per-product default discount → the POS pre-fills the line discount with it.
        $item['default_discount'] = (float) ($Product_data['default_discount'] ?: 0);
        $item['default_discount_type'] = $Product_data['default_discount_type'] ?: 'percent';

        // Quantity-based wholesale: return BOTH the retail and wholesale per-sale-unit prices
        // (same unit conversion, pre-tax) plus the min qty, so the POS can switch a line to the
        // wholesale rate the moment its quantity reaches the break — no re-fetch per qty change.
        if ($Product_data['type'] == 'is_variant') {
            $retailBase = $product_variant_data['price'];
            $wsBaseRaw  = $product_variant_data['wholesale_price'];
            $wsQty      = $product_variant_data['wholesale_qty'];
        } else {
            $retailBase = $Product_data['price'];
            $wsBaseRaw  = $Product_data['wholesale_price'];
            $wsQty      = $Product_data['wholesale_qty'];
        }
        $applyUnit = function ($p) use ($Product_data) {
            if ($Product_data['unitSale']) {
                return $Product_data['unitSale']->operator == '/'
                    ? $p / $Product_data['unitSale']->operator_value
                    : $p * $Product_data['unitSale']->operator_value;
            }
            return $p;
        };
        $item['retail_unit_price']    = $applyUnit($retailBase);
        $item['wholesale_unit_price'] = ($wsBaseRaw > 0) ? $applyUnit($wsBaseRaw) : null;
        $item['wholesale_qty']        = $wsQty ? $wsQty : 0;

        if ($Product_data->TaxNet !== 0.0) {
            //Exclusive
            if ($Product_data['tax_method'] == '1') {
                $tax_price = $price * $Product_data['TaxNet'] / 100;
                $tax_cost = $cost * $Product_data['TaxNet'] / 100;

                $item['Total_cost'] = $cost + $tax_cost;
                $item['Total_price'] = $price + $tax_price;
                $item['Net_cost'] = $cost;
                $item['Net_price'] = $price;
                $item['tax_price'] = $tax_price;
                $item['tax_cost'] = $tax_cost;

                // Inxclusive
            } else {
                $tax_price = $price * $Product_data['TaxNet'] / 100;
                $tax_cost = $cost * $Product_data['TaxNet'] / 100;

                $item['Total_cost'] = $cost;
                $item['Total_price'] = $price;
                $item['Net_cost'] = $cost - $tax_cost;
                $item['Net_price'] = $price - $tax_price;
                $item['tax_price'] = $tax_price;
                $item['tax_cost'] = $tax_cost;
            }
        } else {
            $item['Total_cost'] = $cost;
            $item['Total_price'] = $price;
            $item['Net_cost'] = $cost;
            $item['Net_price'] = $price;
            $item['tax_price'] = 0;
            $item['tax_cost'] = 0;
        }

        $data[] = $item;

        return response()->json($data[0]);
    }

    //--------------  Product Quantity Alerts ---------------\\

    public function Products_Alert(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Stock_Alerts', Product::class);

        $product_warehouse_data = product_warehouse::with('warehouse', 'product', 'productVariant')
            ->join('products', 'product_warehouse.product_id', '=', 'products.id')
            ->where('manage_stock', true)
            ->whereRaw('qte <= stock_alert')
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('warehouse'), function ($query) use ($request) {
                    return $query->where('warehouse_id', $request->warehouse);
                });
            })->where('product_warehouse.deleted_at', null)->get();

        $data = [];

        if ($product_warehouse_data->isNotEmpty()) {

            foreach ($product_warehouse_data as $product_warehouse) {
                if ($product_warehouse->qte <= $product_warehouse['product']->stock_alert) {
                    if ($product_warehouse->product_variant_id !== null) {
                        $item['code'] = $product_warehouse['productVariant']->code ;
                        $item['name'] = '['.$product_warehouse['productVariant']->name . ']' . $product_warehouse['product']->name;
                    } else {
                        $item['code'] = $product_warehouse['product']->code;
                        $item['name'] = $product_warehouse['product']->name;
                    }
                    $item['quantity'] = $product_warehouse->qte;
                    $item['warehouse'] = $product_warehouse['warehouse']->name;
                    $item['stock_alert'] = $product_warehouse['product']->stock_alert;
                    $data[] = $item;
                }
            }
        }

        $perPage = $request->limit; // How many items do you want to display.
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $collection = collect($data);
        // Get only the items you need using array_slice
        $data_collection = $collection->slice($offSet, $perPage)->values();

        $products = new LengthAwarePaginator($data_collection, count($data), $perPage, Paginator::resolveCurrentPage(), array('path' => Paginator::resolveCurrentPath()));
       
         //get warehouses assigned to user
         $user_auth = auth()->user();
         if($user_auth->is_all_warehouses){
             $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
         }else{
             $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
             $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
         }
 
        return response()->json([
            'products' => $products,
            'warehouses' => $warehouses,
        ]);
    }

    //---------------- Show Form Create Product ---------------\\

    public function create(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'create', Product::class);

        $categories = Category::where('deleted_at', null)->get(['id', 'name']);
        $brands = Brand::where('deleted_at', null)
                    ->with('categories')
                    ->get(['id', 'name', 'category_id']);
        $units = Unit::where('deleted_at', null)->where('base_unit', null)->get();

        // Warehouses the user can write to — used by the "Opening Stock" warehouse picker.
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        return response()->json([
            'categories' => $categories,
            'brands' => $brands,
            'units' => $units,
            'warehouses' => $warehouses,
        ]);

    }

    //---------------- Show Elements Barcode ---------------\\

    public function Get_element_barcode(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'barcode', Product::class);

         //get warehouses assigned to user
         $user_auth = auth()->user();
         if($user_auth->is_all_warehouses){
             $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
         }else{
             $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
             $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
         }
        
        return response()->json([
            'warehouses' => $warehouses,
            'defaultWarehouse' => $this->default_warehouse($warehouses),
        ]);

    }

    //---------------- Show Form Edit Product ---------------\\

    public function edit(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'update', Product::class);

        $Product = Product::where('deleted_at', '=', null)->findOrFail($id);

        $item['id'] = $Product->id;
        $item['type'] = $Product->type;
        $item['code'] = $Product->code;
        $item['Type_barcode'] = $Product->Type_barcode;
        $item['name'] = $Product->name;
        if ($Product->category_id) {
            if (Category::where('id', $Product->category_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $item['category_id'] = $Product->category_id;
            } else {
                $item['category_id'] = '';
            }
        } else {
            $item['category_id'] = '';
        }

        if ($Product->brand_id) {
            if (Brand::where('id', $Product->brand_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $item['brand_id'] = $Product->brand_id;
            } else {
                $item['brand_id'] = '';
            }
        } else {
            $item['brand_id'] = '';
        }

        if ($Product->unit_id) {
            if (Unit::where('id', $Product->unit_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $item['unit_id'] = $Product->unit_id;
            } else {
                $item['unit_id'] = '';
            }

            if (Unit::where('id', $Product->unit_sale_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $item['unit_sale_id'] = $Product->unit_sale_id;
            } else {
                $item['unit_sale_id'] = '';
            }

            if (Unit::where('id', $Product->unit_purchase_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $item['unit_purchase_id'] = $Product->unit_purchase_id;
            } else {
                $item['unit_purchase_id'] = '';
            }

        } else {
            $item['unit_id'] = '';
        }

        $materiels = [];
        if ($Product->type == 'is_combo') {
            $combined_products = CombinedProduct::where('product_id', $id)->with('product.unit')->get();

            $materiels = $combined_products->map(function ($combinedProduct) {
                return [
                    'product_id' => $combinedProduct->combined_product_id,
                    'name' => $combinedProduct->product->name,
                    'code' => $combinedProduct->product->code,
                    'unit_name' => $combinedProduct->product['unit']->ShortName,
                    'cost' => $combinedProduct->product->cost,
                    'quantity' => $combinedProduct->quantity,
                ];
            });

        }


        $item['tax_method'] = $Product->tax_method;
        $item['price'] = $Product->price;
        $item['wholesale_price'] = $Product->wholesale_price;
        $item['wholesale_qty'] = $Product->wholesale_qty;
        $item['cost'] = $Product->cost;
        $item['stock_alert'] = $Product->stock_alert;
        $item['TaxNet'] = $Product->TaxNet;
        $item['note'] = $Product->note ? $Product->note : '';
        $item['salt'] = $Product->salt ?: '';
        $item['default_discount'] = (float) ($Product->default_discount ?: 0);
        $item['default_discount_type'] = $Product->default_discount_type ?: 'percent';
        $item['cost_discount'] = (float) ($Product->cost_discount ?: 0);
        $item['cost_discount_type'] = $Product->cost_discount_type ?: 'percent';
        // Custom spec attributes (shop-defined fields) → prefill the edit form.
        $item['attributes'] = is_array($Product->attributes) ? $Product->attributes : (object) [];

        $firstimage = explode(',', $Product->image);
        $item['image'] = $firstimage[0];

        if ($Product->type == 'is_variant') {
            $item['is_variant'] = true;
            $productsVariants = ProductVariant::where('product_id', $id)
                ->where('deleted_at', null)
                ->get();

            $var_id = 0;
            foreach ($productsVariants as $variant) {
                $variant_item['var_id'] = $var_id += 1;
                $variant_item['id'] = $variant->id;
                $variant_item['text'] = $variant->name;
                $variant_item['code'] = $variant->code;
                $variant_item['price'] = $variant->price;
                $variant_item['cost'] = $variant->cost;
                $variant_item['product_id'] = $variant->product_id;
                $item['ProductVariant'][] = $variant_item;
            }
        } else {
            $item['is_variant'] = false;
            $item['ProductVariant'] = [];
        }

        $item['is_imei'] = $Product->is_imei?true:false;
        $item['not_selling'] = $Product->not_selling?true:false;

        $data = $item;
        $categories = Category::where('deleted_at', null)->get(['id', 'name']);
        $brands = Brand::where('deleted_at', null)
                    ->with('categories')
                    ->get(['id', 'name', 'category_id']);

        $product_units = Unit::where('id', $Product->unit_id)
                              ->orWhere('base_unit', $Product->unit_id)
                              ->where('deleted_at', null)
                              ->get();

      
        $units = Unit::where('deleted_at', null)
            ->where('base_unit', null)
            ->get();

        // Warehouses + this product's current per-warehouse stock, so the Edit form can show + change
        // the stock the same way the Create form sets opening stock (non-variant products only).
        $warehouses = Warehouse::where('deleted_at', null)->get(['id', 'name']);
        $warehouse_stock = [];
        if ($Product->type != 'is_variant') {
            $warehouse_stock = product_warehouse::where('product_id', $Product->id)
                ->whereNull('product_variant_id')
                ->whereNull('deleted_at')
                ->pluck('qte', 'warehouse_id');
        }

        return response()->json([
            'product' => $data,
            'categories' => $categories,
            'brands' => $brands,
            'units' => $units,
            'units_sub' => $product_units,
            'materiels' => $materiels,
            'warehouses' => $warehouses,
            'warehouse_stock' => $warehouse_stock,
        ]);

    }

    //-------------------- Quick Update Product (from Purchase / POS line) ---------------------\\
    // Lightweight master-product update used by the "edit product" popup inside a purchase.
    // Updates catalog fields (name, code, cost, price, tax, units, ...) WITHOUT touching
    // variants, combos, warehouse stock rows or the product image.
    public function quick_update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);

        $Product = Product::where('deleted_at', '=', null)->findOrFail($id);

        // This compact editor only supports standard / service products. Variant & combo
        // products must be edited from the full Products page to stay consistent.
        if ($Product->type == 'is_variant' || $Product->type == 'is_combo') {
            return response()->json([
                'msg' => 'This product has variants or is a combo. Please edit it from the Products page.',
            ], 422);
        }

        $request->validate([
            'code' => [
                'required',
                Rule::unique('products')->ignore($id)->where(function ($query) {
                    return $query->where('deleted_at', '=', null);
                }),
                Rule::unique('product_variants')->ignore($id, 'product_id')->where(function ($query) {
                    return $query->where('deleted_at', '=', null);
                }),
            ],
            'name'        => 'required',
            'category_id' => 'required',
            'tax_method'  => 'required',
            'price'       => 'required',
        ], [
            'code.unique'   => 'Product code already used.',
            'code.required' => 'This field is required',
        ]);

        \DB::transaction(function () use ($request, $Product) {
            $Product->name         = $request['name'];
            $Product->code         = $request['code'];
            if ($request->filled('Type_barcode')) {
                $Product->Type_barcode = $request['Type_barcode'];
            }
            $Product->category_id  = $request['category_id'];
            $Product->brand_id     = ($request['brand_id'] == 'null' || $request['brand_id'] === '' || $request['brand_id'] === null) ? null : $request['brand_id'];
            $Product->TaxNet       = $request['TaxNet'] ? $request['TaxNet'] : 0;
            $Product->tax_method   = $request['tax_method'];
            $Product->note         = $request['note'];
            $Product->stock_alert  = $request['stock_alert'] ? $request['stock_alert'] : 0;
            $Product->is_imei      = ($request['is_imei'] === true || $request['is_imei'] === 'true') ? 1 : 0;
            $Product->not_selling  = ($request['not_selling'] === true || $request['not_selling'] === 'true') ? 1 : 0;

            if ($Product->type == 'is_service') {
                $Product->price = $request['price'];
                $Product->cost  = 0;
            } else {
                // is_single
                $Product->price            = $request['price'];
                $Product->cost             = $request['cost'];
                $Product->unit_id          = $request['unit_id'];
                $Product->unit_sale_id     = $request['unit_sale_id'] ? $request['unit_sale_id'] : $request['unit_id'];
                $Product->unit_purchase_id = $request['unit_purchase_id'] ? $request['unit_purchase_id'] : $request['unit_id'];
            }

            $Product->save();
        });

        return response()->json(['success' => true]);
    }

    // import Products
    public function import_products(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Product::class);
        ini_set('max_execution_time', 600); //600 seconds = 10 minutes

        $file = $request->file('products');
        $ext = pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION);
        if ($ext != 'csv') {
            return response()->json([
                'msg' => 'must be in csv format',
                'status' => false,
            ]);
        } else {
            // Read the CSV file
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


            $warehouses = Warehouse::where('deleted_at', null)->pluck('id')->toArray();

              // Create a new instance of Illuminate\Http\Request and pass the imported data to it.

            $cleanedData = [];

            foreach ($data as $row) {
                $cleanedRow = [];
                foreach ($row as $key => $value) {
                    $cleanedKey = trim($key);
                    $cleanedRow[$cleanedKey] = $value;
                }
                $cleanedData[] = $cleanedRow;
            }

            $rules = [];
            foreach ($cleanedData as $index => $row) {
                $rules[$index . '.name'] = 'required';
                $rules[$index . '.code'] = [
                    'required',
                    Rule::unique('products', 'code')->where(function ($query) {
                        return $query->where('deleted_at', '=', null);
                    }),
                ];
            }

            $validator = validator()->make($cleanedData, $rules);
        
            if ($validator->fails()) {
                // Validation failed
                return response()->json([
                    'msg' => 'Validation failed',
                    'errors' => $validator->errors(),
                    'status' => false,
                ]);
            }
           
            try {
                \DB::transaction(function () use ($cleanedData , $warehouses) {


                    //-- Create New Product
                    foreach ($cleanedData as $key => $value) {

                        $category = Category::where('deleted_at', null)->firstOrCreate(['name' => $value['category']]);
                        $category_id = $category->id;

                        $unit = Unit::where(['ShortName' => $value['unit']])
                            ->orWhere(['name' => $value['unit']])
                            ->where('deleted_at', null)->first();
                        // Guard: an unknown unit used to fatal-crash on ->id (null).
                        if (!$unit) {
                            throw new \Exception("Unit '" . $value['unit'] . "' not found for product '" . $value['name'] . "'. Create the unit first.");
                        }
                        $unit_id = $unit->id;

                        if ($value['brand'] != 'N/A' && $value['brand'] != '') {
                            $brand = Brand::where('deleted_at', null)->firstOrCreate(['name' => $value['brand']]);
                            $brand_id = $brand->id;
                        } else {
                            $brand_id = NULL;
                        }

                      
                        $Product = new Product;
                        $Product->name = htmlspecialchars(trim($value['name']));;
                        $Product->code = $this->check_code_exist($value['code']);
                        $Product->Type_barcode = 'CODE128';
                        $Product->type = 'is_single';
                        $Product->price = str_replace(",","",$value['price']);
                        $Product->cost = str_replace(",","",$value['cost']);
                        $Product->category_id = $category_id;
                        $Product->brand_id = $brand_id;
                        $Product->TaxNet = 0;
                        $Product->tax_method = 1;
                        $Product->note = $value['note'] ? $value['note'] : '';
                        $Product->unit_id = $unit_id;
                        $Product->unit_sale_id = $unit_id;
                        $Product->unit_purchase_id = $unit_id;
                        $Product->stock_alert = $value['stockalert'] ? $value['stockalert'] : 0;
                        $Product->is_variant = 0;
                        $Product->image = 'no-image.png';
                        $Product->save();

                        if ($warehouses) {
                            foreach ($warehouses as $warehouse) {
                                $product_warehouse = new product_warehouse;
                                $product_warehouse->product_id = $Product->id;
                                $product_warehouse->warehouse_id = $warehouse;
                                $product_warehouse->manage_stock = 1;
                                $product_warehouse->save();

                            }
                        }
                    }


                }, 10);

                // Return success response
                return response()->json(['status' => true]);

            } catch (\Throwable $e) {
                // Transaction failed (DB error OR the unknown-unit guard above).
                $errorMessage = $e->getMessage();

                return response()->json(['status' => false, 'error' => $errorMessage]);
            }
            
        }


    

    }

    //================= BULK PRODUCT IMPORT (wizard) =================\\
    // Multi-step importer alongside the legacy import_products() above:
    //   upload  -> detect headers + suggest a column mapping
    //   preview -> dry-run validate + classify every row (create/update/skip/error)
    //   commit  -> transactionally create/update, write an audit row + error report
    // Supports CSV + Excel (maatwebsite/excel), create/update/upsert, variants,
    // stock-add to one selected warehouse, and formula-injection-safe error export.

    const IMPORT_MAX_BYTES = 10485760; // 10 MB
    const IMPORT_MAX_ROWS  = 20000;

    /** Validate the upload + read the first sheet into row arrays (header kept). */
    private function import_read_sheet(Request $request)
    {
        $file = $request->file('file');
        if (!$file) {
            return [null, response()->json(['status' => false, 'msg' => 'No file uploaded'], 422)];
        }
        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['csv', 'xlsx', 'xls'], true)) {
            return [null, response()->json(['status' => false, 'msg' => 'File must be CSV, XLSX or XLS'], 422)];
        }
        if ($file->getSize() > self::IMPORT_MAX_BYTES) {
            return [null, response()->json(['status' => false, 'msg' => 'File is larger than 10 MB'], 422)];
        }

        // Formulas are NOT calculated (ProductsSheetImport implements no concern) so
        // "=cmd..." cells stay literal text — no evaluation on read.
        $sheets = \Excel::toArray(new ProductsSheetImport, $file);
        $rows   = $sheets[0] ?? [];
        if (count($rows) > self::IMPORT_MAX_ROWS + 1) {
            return [null, response()->json(['status' => false, 'msg' => 'File has more than ' . self::IMPORT_MAX_ROWS . ' rows'], 422)];
        }
        return [$rows, null];
    }

    /** Step 1 — detect headers + a suggested mapping + a few sample rows. */
    public function import_upload(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Product::class);
        // Bind the tenant so the shop's custom-attribute names resolve (no-op for tenant users).
        \App\Support\Tenant::ensureBoundFromWarehouse($request->input('warehouse_id'));

        [$rows, $error] = $this->import_read_sheet($request);
        if ($error) {
            return $error;
        }
        if (empty($rows)) {
            return response()->json(['status' => false, 'msg' => 'The file is empty'], 422);
        }

        $headers = array_map(fn($h) => (string) $h, $rows[0]);
        $sample  = array_slice($rows, 1, 5);

        // Suggested mapping = the engine's field synonyms + any header that matches a custom
        // attribute name (mapped as "attr:<Name>"), so round-tripped exports auto-map their attrs.
        $suggested  = ProductImportService::suggestMapping($headers);
        $attrNames  = \App\Models\ProductAttributeDef::orderBy('position')->orderBy('id')->pluck('name')->toArray();
        $usedCols   = array_values($suggested);
        foreach ($attrNames as $name) {
            $norm = preg_replace('/[^a-z0-9]/', '', mb_strtolower($name));
            foreach ($headers as $i => $h) {
                $nh = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $h));
                if ($nh !== '' && $nh === $norm && !in_array($i, $usedCols, true)) {
                    $suggested['attr:' . $name] = (int) $i;
                    $usedCols[] = $i;
                    break;
                }
            }
        }

        return response()->json([
            'status'     => true,
            'headers'    => $headers,
            'sample'     => $sample,
            'row_count'  => max(0, count($rows) - 1),
            'fields'     => ProductImportService::targetFields(),
            'attributes' => $attrNames,
            'suggested'  => $suggested,
        ]);
    }

    /**
     * Export products to .xlsx for the Product Sheet View — every field + each custom attribute as
     * its own column, matching the import template so an exported sheet re-imports cleanly. Respects
     * the grid's current filters (search / category / warehouse) and company isolation. `template=1`
     * returns just the headings + one example row (the downloadable sample).
     */
    public function export_products(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Product::class);
        \App\Support\Tenant::ensureBoundFromWarehouse($request->input('warehouse_id'));

        $template = filter_var($request->input('template', false), FILTER_VALIDATE_BOOLEAN);
        $opts = [
            'q'            => trim((string) $request->input('q', '')),
            'category_id'  => $request->input('category_id') ?: null,
            'warehouse_id' => $request->input('warehouse_id') ?: null,
            'ids'          => array_values(array_filter((array) $request->input('ids', []))),
            'template'     => $template,
        ];
        ini_set('max_execution_time', 600);
        $name = $template ? 'products_template.xlsx' : 'products.xlsx';

        // Build to a temp file first, then stream it with a plain file download. Excel::download()
        // was returning an EMPTY body (text/html, 0 bytes) through the full HTTP stack on this server,
        // which made the downloaded .xlsx unreadable. store() writes valid bytes and response()->download()
        // is the same reliable path the import error-report CSV uses.
        $rel  = 'exports/products_' . (\App\Support\Tenant::id() ?: 'x') . '_' . uniqid() . '.xlsx';
        \Excel::store(new \App\Exports\ProductsExport($opts), $rel, 'local');
        $full = storage_path('app/' . $rel);

        return response()->download($full, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** Build the run options + tenant binding shared by preview & commit. */
    private function import_options(Request $request): array
    {
        // Bind the tenant from the chosen warehouse so super-admin writes are stamped
        // with the right company_id (and queries are scoped). No-op for tenant users.
        \App\Support\Tenant::ensureBoundFromWarehouse($request->input('warehouse_id'));

        return [
            'mode'                   => $request->input('mode', 'upsert'),
            'match_key'              => $request->input('match_key', 'code'),
            'stock_mode'             => $request->input('stock_mode', 'add'),
            'warehouse_id'           => $request->input('warehouse_id'),
            'create_missing_masters' => filter_var($request->input('create_missing_masters', true), FILTER_VALIDATE_BOOLEAN),
            // Default opening quantity for rows with a blank quantity (editable in the wizard,
            // defaults to 10000; blank/non-numeric disables it).
            'default_stock'          => $request->input('default_stock', 10000),
            'company_id'             => \App\Support\Tenant::id(),
            // Custom spec attribute names the mapping may target ("attr:<Name>" columns).
            'attribute_names'        => \App\Models\ProductAttributeDef::orderBy('position')->orderBy('id')->pluck('name')->toArray(),
        ];
    }

    private function import_mapping(Request $request): array
    {
        $raw = $request->input('mapping');
        $map = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);
        $out = [];
        foreach ($map as $field => $index) {
            if ($index !== '' && $index !== null) {
                $out[$field] = (int) $index;
            }
        }
        return $out;
    }

    /** Step 2 — dry-run: validate + classify every row, write nothing. */
    public function import_preview(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Product::class);
        [$rows, $error] = $this->import_read_sheet($request);
        if ($error) {
            return $error;
        }

        $opts    = $this->import_options($request);
        $mapping = $this->import_mapping($request);
        $data    = array_slice($rows, 1); // drop header row

        $service = new ProductImportService($opts);
        $result  = $service->run($data, $mapping, true);

        return response()->json(['status' => true] + $result);
    }

    /** Step 3 — commit: create/update inside per-row transactions + audit + error CSV. */
    public function import_commit(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Product::class);
        $mode = $request->input('mode', 'upsert');
        if (in_array($mode, ['update', 'upsert'], true)) {
            $this->authorizeForUser($request->user('api'), 'update', Product::class);
        }

        [$rows, $error] = $this->import_read_sheet($request);
        if ($error) {
            return $error;
        }

        ini_set('max_execution_time', 600);
        $opts    = $this->import_options($request);
        $mapping = $this->import_mapping($request);
        $data    = array_slice($rows, 1);

        $service = new ProductImportService($opts);
        $result  = $service->run($data, $mapping, false);

        // Write the audit row.
        $audit = new ProductImport;
        $audit->user_id           = optional($request->user('api'))->id;
        $audit->warehouse_id      = $opts['warehouse_id'];
        $audit->original_filename = $request->file('file')->getClientOriginalName();
        $audit->mime              = $request->file('file')->getClientMimeType();
        $audit->row_count         = $result['summary']['total'];
        $audit->mode              = $opts['mode'];
        $audit->match_key         = $opts['match_key'];
        $audit->stock_mode        = $opts['stock_mode'];
        $audit->created_count     = $result['summary']['create'];
        $audit->updated_count     = $result['summary']['update'];
        $audit->skipped_count     = $result['summary']['skip'];
        $audit->error_count       = $result['summary']['error'];
        $audit->status            = 'completed';
        $audit->mapping           = $mapping;
        $audit->save();

        // Formula-injection-safe error report (only if there were problem rows).
        $problems = array_values(array_filter($result['rows'], fn($r) => in_array($r['status'], ['error', 'skip'], true)));
        if (!empty($problems)) {
            $audit->error_report_path = $this->import_write_error_csv($audit->id, $problems);
            $audit->save();
        }

        return response()->json([
            'status'       => true,
            'summary'      => $result['summary'],
            'rows'         => $result['rows'],
            'import_id'    => $audit->id,
            'error_report' => $audit->error_report_path ? url('products/import/' . $audit->id . '/errors') : null,
        ]);
    }

    /**
     * GRID bulk create/update — the Excel-like product grid posts an array of ROW OBJECTS
     * (field => value) instead of a file. We turn them into the same positional rows + fixed mapping
     * the file import uses and run them through the shared ProductImportService, so the create/update/
     * validation/variant/stock logic is identical (one engine, no divergence).
     *   dry_run=true  -> the inline "Check" (validate + classify, no writes)
     *   dry_run=false -> Save (per-row transactions, company-scoped)
     */
    public function grid_bulk(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Product::class);
        $mode = $request->input('options.mode', 'create');
        if (in_array($mode, ['update', 'upsert'], true)) {
            $this->authorizeForUser($request->user('api'), 'update', Product::class);
        }

        $rowsIn = (array) $request->input('rows', []);
        if (empty($rowsIn)) {
            return response()->json(['status' => false, 'message' => 'No rows to process.'], 422);
        }
        if (count($rowsIn) > 500) {
            return response()->json(['status' => false, 'message' => 'Too many rows at once — save up to 500 at a time.'], 422);
        }

        // Bind the tenant from the chosen warehouse so writes are stamped with the right company_id
        // (and queries scoped). No-op for normal tenant users.
        \App\Support\Tenant::ensureBoundFromWarehouse($request->input('options.warehouse_id'));

        // Canonical field order → positional rows + a fixed [field => index] mapping (same fields the
        // file import understands). 'variants' arrives pre-serialised as "name:cost:price:code:qty|...".
        $fields  = \App\Services\ProductImportService::targetFields();
        $mapping = [];
        foreach ($fields as $i => $f) {
            $mapping[$f] = $i;
        }

        $data = [];
        $usedCodes = [];   // avoid generating the same auto-code twice within one batch
        foreach ($rowsIn as $idx => $r) {
            $r = (array) $r;
            // The engine REQUIRES a code; the grid lets a row leave it blank ("auto"), so generate a
            // unique one here (time+random, unique against this company's products and this batch).
            if (trim((string) ($r['code'] ?? '')) === '') {
                do {
                    $gen = substr((string) (time() . mt_rand(1000, 9999)), -9);
                } while (isset($usedCodes[$gen]) || Product::where('code', $gen)->exists());
                $r['code'] = $gen;
                // Write the generated code back so saveRowAttributes() can match this new product.
                $rowsIn[$idx] = array_merge((array) $rowsIn[$idx], ['code' => $gen]);
            }
            $usedCodes[(string) $r['code']] = true;

            $row = [];
            foreach ($fields as $f) {
                $v = $r[$f] ?? '';
                $row[] = is_array($v) ? '' : (string) $v;
            }
            $data[] = $row;
        }

        $opts = [
            'mode'                   => $mode,
            'match_key'              => 'code',
            'stock_mode'             => $request->input('options.stock_mode', 'set'),
            'warehouse_id'           => $request->input('options.warehouse_id'),
            'create_missing_masters' => filter_var($request->input('options.create_missing_masters', true), FILTER_VALIDATE_BOOLEAN),
            'default_stock'          => $request->input('options.default_stock', 10000),
            'company_id'             => \App\Support\Tenant::id(),
        ];

        $dryRun = filter_var($request->input('dry_run', false), FILTER_VALIDATE_BOOLEAN);
        if (!$dryRun) {
            ini_set('max_execution_time', 600);
        }

        $service = new ProductImportService($opts);
        $result  = $service->run($data, $mapping, $dryRun);

        // Custom spec attributes aren't part of the import engine — persist them here by matching each
        // row's code to its product (within the bound company) and saving the { name: value } JSON.
        if (!$dryRun) {
            $this->saveRowAttributes($rowsIn);
        }

        return response()->json(['status' => true] + $result);
    }

    /** Normalise a custom-attributes input (JSON string or array) → clean { name: value } or null. */
    private function parseAttributesInput($raw)
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) return null;
        $clean = [];
        foreach ($raw as $k => $v) {
            $k = trim((string) $k);
            $v = is_array($v) ? '' : trim((string) $v);
            if ($k !== '' && $v !== '') $clean[$k] = $v;
        }
        return $clean ?: null;
    }

    /** Save per-product custom attributes for grid rows that carry an `attributes` object. */
    private function saveRowAttributes(array $rowsIn): void
    {
        $byCode = [];
        foreach ($rowsIn as $r) {
            $r = (array) $r;
            $code = trim((string) ($r['code'] ?? ''));
            if ($code === '' || !isset($r['attributes'])) continue;
            $attrs = (array) $r['attributes'];
            // Keep only non-empty, string values.
            $clean = [];
            foreach ($attrs as $k => $v) {
                $k = trim((string) $k);
                $v = is_array($v) ? '' : trim((string) $v);
                if ($k !== '' && $v !== '') $clean[$k] = $v;
            }
            $byCode[$code] = $clean;
        }
        if (empty($byCode)) return;

        $products = Product::whereIn('code', array_keys($byCode))->get(['id', 'code']);
        foreach ($products as $p) {
            if (!array_key_exists($p->code, $byCode)) continue;
            $p->attributes = $byCode[$p->code] ?: null;
            $p->save();
        }
    }

    /** GET products/attributes — the shop's ordered list of custom-attribute names. */
    public function attr_list(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Product::class);
        \App\Support\Tenant::ensureBoundFromWarehouse($request->input('warehouse_id'));
        $defs = \App\Models\ProductAttributeDef::orderBy('position')->orderBy('id')->get(['id', 'name']);
        return response()->json(['status' => true, 'attributes' => $defs->pluck('name')->values()]);
    }

    /** POST products/attributes — replace the shop's custom-attribute name list (ordered). */
    public function attr_save(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Product::class);
        \App\Support\Tenant::ensureBoundFromWarehouse($request->input('warehouse_id'));

        $names = (array) $request->input('names', []);
        // Normalise: trim, drop blanks, de-dup (case-insensitive), cap length + count.
        $seen = [];
        $clean = [];
        foreach ($names as $n) {
            $n = trim((string) $n);
            if ($n === '') continue;
            $n = mb_substr($n, 0, 60);
            $key = mb_strtolower($n);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $clean[] = $n;
            if (count($clean) >= 30) break;
        }

        $cid = \App\Support\Tenant::id();
        \App\Models\ProductAttributeDef::where('company_id', $cid)->delete();
        foreach ($clean as $i => $n) {
            \App\Models\ProductAttributeDef::create(['company_id' => $cid, 'name' => $n, 'position' => $i]);
        }
        return response()->json(['status' => true, 'attributes' => $clean]);
    }

    /**
     * GRID SEARCH — load existing products INTO the grid (as editable rows) so the grid is a live
     * catalog editor. Loads on search/type (fast for big catalogs) + the first 100 on open. Only
     * SIMPLE (non-variant) products — variant products stay on the normal edit form. Stock is the
     * quantity in the selected warehouse so it round-trips safely on save.
     */
    public function grid_search(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Product::class);
        \App\Support\Tenant::ensureBoundFromWarehouse($request->input('warehouse_id'));

        $q    = trim((string) $request->input('q', ''));
        $whId = $request->input('warehouse_id');

        $query = Product::whereNull('deleted_at')->where('is_variant', 0);
        if ($q !== '') {
            $query->where(function ($w) use ($q) {
                $w->where('name', 'like', '%' . $q . '%')->orWhere('code', 'like', '%' . $q . '%');
            });
        }
        $products = $query->orderByDesc('id')->limit(100)->get(['id', 'name', 'code', 'cost', 'price', 'category_id', 'brand_id', 'unit_id', 'attributes', 'default_discount', 'default_discount_type', 'cost_discount', 'cost_discount_type']);

        $catNames   = Category::whereNull('deleted_at')->pluck('name', 'id');
        $brandNames = Brand::whereNull('deleted_at')->pluck('name', 'id');
        $unitNames  = Unit::whereNull('deleted_at')->pluck('ShortName', 'id');
        $stock = collect();
        if ($whId && $products->count()) {
            $stock = product_warehouse::where('warehouse_id', $whId)
                ->whereIn('product_id', $products->pluck('id'))
                ->whereNull('product_variant_id')->pluck('qte', 'product_id');
        }

        $rows = $products->map(function ($p) use ($catNames, $brandNames, $unitNames, $stock) {
            return [
                'id'         => $p->id,
                'name'       => $p->name,
                'code'       => $p->code,
                'cost'       => $p->cost,
                'price'      => $p->price,
                'category'   => $catNames[$p->category_id] ?? '',
                'brand'      => $p->brand_id ? ($brandNames[$p->brand_id] ?? '') : '',
                'unit'       => $p->unit_id ? ($unitNames[$p->unit_id] ?? '') : '',
                'stock'      => isset($stock[$p->id]) ? (float) $stock[$p->id] : 0,
                'attributes' => is_array($p->attributes) ? $p->attributes : (object) [],
                'default_discount'      => (float) ($p->default_discount ?: 0),
                'default_discount_type' => $p->default_discount_type ?: 'percent',
                'cost_discount'         => (float) ($p->cost_discount ?: 0),
                'cost_discount_type'    => $p->cost_discount_type ?: 'percent',
            ];
        });

        // The shop's custom-attribute names → the grid builds one extra column per name.
        $attrDefs = \App\Models\ProductAttributeDef::orderBy('position')->orderBy('id')->pluck('name')->values();

        return response()->json(['status' => true, 'rows' => $rows, 'attribute_defs' => $attrDefs]);
    }

    /**
     * BULK PRICE UPDATE — preview. Upload a small file (Code + Price [+ Wholesale/Cost]); we match
     * each code to the shop's product and return OLD vs NEW so the user reviews before applying. The
     * apply step reuses products/grid/bulk (mode=update, stock ignored) so there's no new write path.
     */
    public function prices_preview(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);
        [$rows, $error] = $this->import_read_sheet($request);
        if ($error) {
            return $error;
        }
        if (empty($rows)) {
            return response()->json(['status' => false, 'msg' => 'The file is empty.'], 422);
        }

        \App\Support\Tenant::ensureBoundFromWarehouse($request->input('warehouse_id'));

        $headers  = array_map(fn($h) => (string) $h, $rows[0]);
        $map      = ProductImportService::suggestMapping($headers);
        $codeIdx  = $map['code'] ?? null;
        $priceIdx = $map['price'] ?? null;
        $wsIdx    = $map['wholesale_price'] ?? null;
        $costIdx  = $map['cost'] ?? null;
        if ($codeIdx === null || $priceIdx === null) {
            return response()->json(['status' => false, 'msg' => 'The file needs a "Code" column and a "Price" column.'], 422);
        }

        $num = function ($v) {
            if ($v === null || $v === '') return null;
            return (float) str_replace([',', ' '], '', (string) $v);
        };

        $data  = array_slice($rows, 1);
        $codes = [];
        foreach ($data as $r) {
            $c = trim((string) ($r[$codeIdx] ?? ''));
            if ($c !== '') $codes[] = $c;
        }
        $products = Product::whereIn('code', array_values(array_unique($codes)))
            ->get(['id', 'code', 'name', 'price', 'wholesale_price', 'cost'])->keyBy('code');

        $out = [];
        $found = 0; $missing = 0; $changed = 0;
        foreach ($data as $r) {
            $code = trim((string) ($r[$codeIdx] ?? ''));
            if ($code === '') continue;
            $newPrice = $num($r[$priceIdx] ?? null);
            $line = [
                'code'          => $code,
                'new_price'     => $newPrice,
                'new_wholesale' => $wsIdx !== null ? $num($r[$wsIdx] ?? null) : null,
                'new_cost'      => $costIdx !== null ? $num($r[$costIdx] ?? null) : null,
                'found'         => false, 'name' => null, 'old_price' => null, 'old_wholesale' => null,
            ];
            $p = $products->get($code);
            if ($p) {
                $found++;
                $line['found'] = true;
                $line['name'] = $p->name;
                $line['old_price'] = (float) $p->price;
                $line['old_wholesale'] = $p->wholesale_price !== null ? (float) $p->wholesale_price : null;
                if ($newPrice !== null && abs($newPrice - (float) $p->price) > 0.001) $changed++;
            } else {
                $missing++;
            }
            $out[] = $line;
        }

        return response()->json([
            'status'  => true,
            'rows'    => $out,
            'summary' => ['total' => count($out), 'found' => $found, 'missing' => $missing, 'changed' => $changed],
        ]);
    }

    /**
     * BULK PRICE UPDATE — apply. Directly updates ONLY price / wholesale / cost on the matched
     * products (by code). A dedicated path (not the import engine) because a price-only file has no
     * name/category, which the create/upsert engine requires. Stock and everything else untouched.
     */
    public function prices_apply(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);
        \App\Support\Tenant::ensureBoundFromWarehouse($request->input('warehouse_id'));

        $rows = (array) $request->input('rows', []);
        if (empty($rows)) {
            return response()->json(['status' => false, 'message' => 'Nothing to update.'], 422);
        }
        if (count($rows) > 5000) {
            return response()->json(['status' => false, 'message' => 'Too many rows — 5000 at a time.'], 422);
        }
        ini_set('max_execution_time', 600);

        $updated = 0; $missing = 0; $errors = 0;
        foreach ($rows as $r) {
            $r = (array) $r;
            $code = trim((string) ($r['code'] ?? ''));
            if ($code === '') { $errors++; continue; }
            $p = Product::where('code', $code)->first();   // company-scoped by the global scope
            if (!$p) { $missing++; continue; }

            $dirty = false;
            if (isset($r['price']) && $r['price'] !== '' && is_numeric($r['price'])) { $p->price = (float) $r['price']; $dirty = true; }
            if (isset($r['wholesale_price']) && $r['wholesale_price'] !== '' && is_numeric($r['wholesale_price'])) { $p->wholesale_price = (float) $r['wholesale_price']; $dirty = true; }
            if (isset($r['cost']) && $r['cost'] !== '' && is_numeric($r['cost'])) { $p->cost = (float) $r['cost']; $dirty = true; }
            if ($dirty) { $p->save(); $updated++; }
        }

        return response()->json([
            'status'  => true,
            'summary' => ['total' => count($rows), 'updated' => $updated, 'missing' => $missing, 'errors' => $errors],
        ]);
    }

    /** Write the error/skip rows to a CSV, neutralising spreadsheet formula injection. */
    private function import_write_error_csv($id, array $problems): string
    {
        $dir = public_path('import/errors');
        if (!File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }
        $companyId = \App\Support\Tenant::id() ?: 0;
        $relative  = 'import/errors/import_' . $companyId . '_' . $id . '.csv';
        $full      = public_path($relative);

        $fh = fopen($full, 'w');
        fputcsv($fh, ['row', 'status', 'code', 'name', 'messages']);
        foreach ($problems as $r) {
            fputcsv($fh, [
                $r['line'],
                $r['status'],
                $this->import_csv_safe($r['code']),
                $this->import_csv_safe($r['name']),
                $this->import_csv_safe(implode(' | ', $r['messages'])),
            ]);
        }
        fclose($fh);

        return $relative;
    }

    /** Prefix any cell that could be read as a formula with a single quote. */
    private function import_csv_safe($value): string
    {
        $v = (string) $value;
        if ($v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $v;
        }
        return $v;
    }

    /** Step 4 — download the stored, formula-safe error report for an import run. */
    public function import_errors_csv(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', Product::class);
        $audit = ProductImport::find($id); // tenant-scoped: only this company's imports
        if (!$audit || !$audit->error_report_path) {
            return response()->json(['status' => false, 'msg' => 'No error report for this import'], 404);
        }
        $full = public_path($audit->error_report_path);
        if (!File::exists($full)) {
            return response()->json(['status' => false, 'msg' => 'Error report file is missing'], 404);
        }
        return response()->download($full, 'import_errors_' . $id . '.csv');
    }

    // Generate_random_code
    public function generate_random_code($value_code)
    {
        if($value_code == ''){
            $gen_code = substr(number_format(time() * mt_rand(), 0, '', ''), 0, 8);
            $this->check_code_exist($gen_code);
        }else{
            $this->check_code_exist($value_code);
        }
    }


    // check_code_exist
    public function check_code_exist($code)
    {
        $check_code = Product::where('code', $code)->where('deleted_at', '=', null)->first();
        if ($check_code) {
            $this->generate_random_code($code);
        } else {
            return $code;
        }

    }

     //----------------- count_stock_list

    public function count_stock_list(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'count_stock', Product::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = \App\Support\Sort::field($request->SortField);
        $dir = \App\Support\Sort::dir($request->SortType);
        $helpers = new helpers();

        $count_stock = CountStock::where('deleted_at', '=', null)->with('warehouse','user')

        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->whereHas('warehouse', function ($q) use ($request) {
                        $q->where('name', 'LIKE', "%{$request->search}%");
                    });
                });
            });
        $totalRows = $count_stock->count();
        if($perPage == "-1"){
            $perPage = $totalRows;
        }
        $stocks = $count_stock->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        $data = array();

        foreach ($stocks as $stock) {

            $item['id']     = $stock->id;
            $item['date']   = $stock->date;
            $item['warehouse_name'] = $stock['warehouse']->name;
            $item['file_stock'] = $stock->file_stock;

            $data[]= $item;
        }

         //get warehouses assigned to user
         $user_auth = auth()->user();
         if($user_auth->is_all_warehouses){
             $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
         }else{
             $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
             $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
         } 
          
        return response()->json([
            'totalRows' => $totalRows,
            'stocks' => $data,
            'warehouses' => $warehouses,
            'defaultWarehouse' => $this->default_warehouse($warehouses),
        ]);
    }
 
      //----------------- store_count_stock
 
      public function store_count_stock(Request $request)
      {

        $this->authorizeForUser($request->user('api'), 'count_stock', Product::class);
 
         $request->validate([
             'date' => 'required',
             'warehouse_id' => 'required',
         ]);

        $products = product_warehouse::join('products', 'product_warehouse.product_id', '=', 'products.id')
        ->where('product_warehouse.deleted_at', '=', null)
        ->where('product_warehouse.warehouse_id', '=', $request->warehouse_id)
        ->select('product_warehouse.product_id as productID' ,'products.name',
                'product_warehouse.product_variant_id as productVariantID', 'product_warehouse.qte')
        ->get();
 
        $stock = [];
        $incorrect_stock= [];

        foreach ($products as $product) {
            
            if($product->productVariantID){
                $variant = ProductVariant::where('product_id', $product->productID)->where('id', $product->productVariantID)->first();
                $item['product_name'] = $variant->name . '-' . $product->name;
            }else{
                $item['product_name'] = $product->name;
            }
            
            $item['quantity'] = $product->qte === 0.0?'0':$product->qte;
        

            $stock[] = $item;
        } 
 
        // Create an instance of StockExport with the warehouse name
        $stockExport = new StockExport($stock);

        $excelFileName = 'stock_export_' . now()->format('YmdHis') . '.xlsx';
        $excelFolderPath = public_path() . '/images/count_stock/';
        $excelFilePath = $excelFolderPath . $excelFileName;
        
        // Check if the directory exists, if not, create it
        if (!File::exists($excelFolderPath)) {
            File::makeDirectory($excelFolderPath, 0755, true, true);
        }
        
        // Use File::put to store the file directly in the desired public directory
        File::put($excelFilePath, Excel::raw($stockExport, \Maatwebsite\Excel\Excel::XLSX));
        
        // Save the file name in the count_stock table
        CountStock::create([
            'date'         => $request->date,
            'warehouse_id' => $request->warehouse_id,
            'user_id'      => Auth::user()->id,
            'file_stock'   => $excelFileName
        ]);
 
        return response()->json(['success' => true]);
 
    }
 



     //-------------- get_products_materiels ------------------\\

     public function get_products_materiels(request $request)
     {
       $this->authorizeForUser($request->user('api'), 'view', Product::class);

       $products = Product::where('products.deleted_at', '=', null)->where('products.type', 'is_single')
       ->join('units', 'products.unit_sale_id', '=', 'units.id')
       ->select('products.id as product_id', 'products.name', 'products.cost', 'products.code', 'units.ShortName as unit_name')
       ->get();
 
       return response()->json($products);
     }
 
 


}
