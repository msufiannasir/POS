<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Support\Tenant;
use Illuminate\Http\Request;

/**
 * Standalone mobile checkout (plan Phase 4): let a paired phone ring up a simple sale on its own.
 *
 * The phone sends scanned codes + quantities; the server resolves each to a product, prices it with
 * the SAME authority as the POS (ProductsController@show_product_data), builds the sale lines, and
 * reuses PosController@CreatePOS verbatim — so stock checks, the GrandTotal integrity guard, payment
 * recording, the desktop sync outbox and the large-discount audit are all identical to a till sale.
 * The phone never invents prices (which would fail CreatePOS's integrity check).
 */
class MobilePosController extends Controller
{
    /** GET mobile/resolve?code=… → look up a scanned code for display (name + unit price). */
    public function resolve(Request $request)
    {
        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return response()->json(['found' => false]);
        }

        [$productId, $variantId] = $this->resolveCode($request, $code);
        if (!$productId) {
            return response()->json(['found' => false, 'code' => $code]);
        }

        $data = $this->productData($request, $productId, $variantId);
        if (!$data) {
            return response()->json(['found' => false, 'code' => $code]);
        }

        return response()->json([
            'found'        => true,
            'product_id'   => $productId,
            'variant_id'   => $variantId,
            'code'         => $data['code'] ?? $code,
            'name'         => $data['name'] ?? '',
            'price'        => round((float) ($data['Total_price'] ?? $data['Unit_price'] ?? 0), 2), // tax-inclusive unit price (display)
        ]);
    }

    /** POST mobile/checkout {warehouse_id?, client_id?, payment_method?, items:[{code,qty}]}. */
    public function checkout(Request $request)
    {
        $request->validate([
            'items'          => 'required|array|min:1',
            'items.*.code'   => 'required|string',
            'items.*.qty'    => 'nullable|numeric|min:0.001',
            'warehouse_id'   => 'nullable',
            'client_id'      => 'nullable',
            'payment_method' => 'nullable|string',
        ]);

        $warehouseId = $request->input('warehouse_id');
        if (!$warehouseId) {
            return response()->json(['success' => false, 'message' => 'No warehouse set for this phone.'], 422);
        }

        $details = [];
        $grand   = 0.0;
        $unknown = [];

        foreach ($request->input('items') as $item) {
            $code = trim((string) ($item['code'] ?? ''));
            $qty  = (float) ($item['qty'] ?? 1);
            if ($code === '' || $qty <= 0) continue;

            [$productId, $variantId] = $this->resolveCode($request, $code);
            $data = $productId ? $this->productData($request, $productId, $variantId) : null;
            if (!$data) { $unknown[] = $code; continue; }

            $line = [
                'product_id'         => $productId,
                'product_variant_id' => $variantId,
                'quantity'           => $qty,
                'sale_unit_id'       => $data['sale_unit_id'] ?? '',
                'Unit_price'         => $data['Unit_price'] ?? 0,
                'price'              => $data['Unit_price'] ?? 0,
                'tax_percent'        => $data['tax_percent'] ?? 0,
                'tax_method'         => $data['tax_method'] ?? '1',
                'discount'           => 0,
                'discount_Method'    => '2',
                'code'               => $data['code'] ?? $code,
                'name'               => $data['name'] ?? '',
                'keep_stock'         => false,
                'imei_number'        => null,
            ];
            $details[] = $line;
            $grand += $this->lineTotal($line);
        }

        if ($unknown) {
            return response()->json(['success' => false, 'message' => 'Unknown code(s): ' . implode(', ', $unknown)], 422);
        }
        if (!$details) {
            return response()->json(['success' => false, 'message' => 'Nothing to sell.'], 422);
        }

        $grand  = round($grand, 2);
        $method = (string) ($request->input('payment_method') ?: 'cash');

        // Reuse the POS sale pipeline verbatim (stock + integrity + payment + outbox + audit).
        $request->merge([
            'client_id'           => $request->input('client_id'),   // CreatePOS resolves a default if null
            'warehouse_id'        => $warehouseId,
            'tax_rate'            => 0,
            'TaxNet'              => 0,
            'discount'            => 0,
            'discount_percentage' => 0,
            'shipping'            => 0,
            'GrandTotal'          => $grand,
            'notes'               => '',
            'note'                => '',
            'customer_name'       => '',
            'customer_phone'      => '',
            'customer_address'    => '',
            'details'             => $details,
            'payment'             => ['Reglement' => $method, 'amount' => $grand, 'account_id' => null, 'notes' => ''],
            'amount'              => $grand,
            'change'              => 0,
        ]);
        // CreatePOS validates 'client_id' => 'required'; give it one if the phone didn't.
        if (!$request->input('client_id')) {
            $request->merge(['client_id' => \App\Models\Setting::whereNull('deleted_at')->value('client_id')
                ?: \App\Models\Client::whereNull('deleted_at')->orderBy('id')->value('id')]);
        }

        $resp = app(PosController::class)->CreatePOS($request);
        $body = method_exists($resp, 'getData') ? $resp->getData(true) : [];
        if (empty($body['success'])) {
            return $resp;   // pass through the 422/stock/integrity message verbatim
        }

        $sale = \App\Models\Sale::find($body['id']);
        \App\Models\MobileActivity::record((int) Tenant::companyIdForWrite(null), \App\Models\MobileActivity::deviceFor($request),
            'sale', 'Sale', $sale ? $sale->Ref : ('#' . $body['id']), $grand);

        return response()->json([
            'ok'          => true,
            'id'          => $body['id'],
            'invoice_ref' => $sale ? $sale->Ref : null,
            'grand_total' => $grand,
        ]);
    }

    // ---- helpers ----

    /** Resolve a scanned code to [product_id, variant_id] within the bound company. */
    private function resolveCode(Request $request, string $code): array
    {
        $product = Product::whereNull('deleted_at')->where('code', $code)->first();
        if ($product) {
            return [$product->id, null];
        }
        // Variant codes (is_variant products): match the variant, inherit its product.
        $variant = ProductVariant::where('code', $code)->first();
        if ($variant) {
            $owner = Product::whereNull('deleted_at')->where('id', $variant->product_id)->first();
            if ($owner) return [$owner->id, $variant->id];
        }
        return [null, null];
    }

    /** Authoritative per-unit price/tax fields — the SAME source the POS uses. */
    private function productData(Request $request, $productId, $variantId): ?array
    {
        try {
            $resp = app(ProductsController::class)->show_product_data($request, $productId, $variantId ?: 'null');
            $data = method_exists($resp, 'getData') ? $resp->getData(true) : null;
            return (is_array($data) && isset($data['Unit_price'])) ? $data : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Mirror of PosController::recomputeLineTotal (no discount) so our GrandTotal matches the server. */
    private function lineTotal(array $v): float
    {
        $price  = (float) ($v['Unit_price'] ?? 0);
        $qty    = (float) ($v['quantity'] ?? 0);
        $taxPct = (float) ($v['tax_percent'] ?? 0);
        $taxM   = (string) ($v['tax_method'] ?? '1');
        $lt = ($taxM === '2') ? ($qty * $price) : ($qty * $price * (1 + $taxPct / 100));
        return round($lt, 2);
    }

    // ================= Mobile product capture (add products from the phone) =================

    /** Dropdown data for the phone's quick add-product form. Scoped to the write-company. */
    public function productRefdata(Request $request)
    {
        $cid = Tenant::companyIdForWrite(null);
        if (!$cid) return response()->json(['message' => 'Select a site first.'], 422);

        $cats  = Category::withoutGlobalScopes()->where('company_id', $cid)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
        $brands = Brand::withoutGlobalScopes()->where('company_id', $cid)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
        $units = Unit::withoutGlobalScopes()->where('company_id', $cid)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
        $whs   = Warehouse::withoutGlobalScopes()->where('company_id', $cid)->whereNull('deleted_at')->orderBy('id')->get(['id', 'name']);

        return response()->json([
            'categories'           => $cats,
            'brands'               => $brands,
            'units'                => $units,
            'warehouses'           => $whs,
            'default_category_id'  => optional($cats->first())->id,
            'default_unit_id'      => optional($units->first())->id,
            'default_warehouse_id' => optional($whs->first())->id,
        ]);
    }

    /** Has a product with this code/barcode already been added to this shop? */
    public function lookupProduct(Request $request)
    {
        $code = trim((string) $request->query('code', ''));
        if ($code === '') return response()->json(['exists' => false]);

        $cid = Tenant::companyIdForWrite(null);
        $p = Product::withoutGlobalScopes()->where('company_id', $cid)->whereNull('deleted_at')
            ->where('code', $code)->first(['id', 'name', 'code']);
        if (!$p) {
            // variant code match too
            $v = ProductVariant::where('code', $code)->whereNull('deleted_at')->first(['product_id', 'name']);
            if ($v) {
                $owner = Product::withoutGlobalScopes()->where('company_id', $cid)->where('id', $v->product_id)->first(['id', 'name']);
                if ($owner) return response()->json(['exists' => true, 'product' => ['id' => $owner->id, 'name' => $owner->name], 'code' => $code]);
            }
            return response()->json(['exists' => false, 'code' => $code]);
        }
        return response()->json(['exists' => true, 'product' => ['id' => $p->id, 'name' => $p->name], 'code' => $code]);
    }

    /** Create a product from the phone (quick add): Name + Sale price required; the rest defaulted.
     *  Reuses ProductsController@store so the unique-code guard, warehouse stock rows and sync hooks
     *  are IDENTICAL to a product made on the desktop Create-Product form. */
    public function createProduct(Request $request)
    {
        $request->validate([
            'name'        => 'required|string|max:190',
            'price'       => 'required|numeric|min:0',
            'barcode'     => 'nullable|string|max:190',
            'cost'        => 'nullable|numeric|min:0',
            'category_id' => 'nullable',
            'brand_id'    => 'nullable',
            'unit_id'     => 'nullable',
        ]);

        $cid = Tenant::companyIdForWrite(null);
        if (!$cid) return response()->json(['success' => false, 'message' => 'Select a site first.'], 422);

        // Resolve category + unit from the shop's own data. A brand-new EMPTY shop has none yet
        // (store() requires both), so AUTO-CREATE sensible defaults — this is the whole point of
        // "add products by phone": a shopkeeper can populate a fresh shop just by scanning.
        $categoryId = $request->input('category_id')
            ?: Category::withoutGlobalScopes()->where('company_id', $cid)->whereNull('deleted_at')->orderBy('id')->value('id');
        if (!$categoryId) {
            $cat = new Category();
            $cat->name = 'General'; $cat->code = 'GEN';
            $cat->company_id = $cid;
            $cat->save();
            $categoryId = $cat->id;
        }
        $unitId = $request->input('unit_id')
            ?: Unit::withoutGlobalScopes()->where('company_id', $cid)->whereNull('deleted_at')->orderBy('id')->value('id');
        if (!$unitId) {
            $u = new Unit();
            $u->name = 'Piece'; $u->ShortName = 'Pc';
            $u->base_unit = null; $u->operator = '*'; $u->operator_value = 1;
            $u->company_id = $cid;
            $u->save();
            $unitId = $u->id;
        }

        // Code = the scanned barcode, else a generated unique-ish code (store() enforces uniqueness).
        $code = trim((string) $request->input('barcode', ''));
        if ($code === '') $code = 'P' . $cid . '-' . substr(md5($request->input('name') . microtime()), 0, 8);

        // Assemble the exact payload store() expects, then reuse it verbatim.
        $request->merge([
            'type'              => 'is_single',
            'name'              => trim($request->input('name')),
            'code'              => $code,
            'Type_barcode'      => 'CODE128',
            'category_id'       => $categoryId,
            'brand_id'          => $request->input('brand_id'),
            'unit_id'           => $unitId,
            'unit_sale_id'      => $unitId,
            'unit_purchase_id'  => $unitId,
            'price'             => $request->input('price'),
            'cost'              => $request->input('cost') !== null ? $request->input('cost') : 0,
            'tax_method'        => '1',
            'TaxNet'            => 0,
            'stock_alert'       => 0,
            'note'              => null,
            'is_variant'        => 'false',
            'is_imei'           => 'false',
            'not_selling'       => 'false',
            'wholesale_price'   => null,
            'wholesale_qty'     => null,
        ]);

        // store() handles its own ValidationException (422 JSON); any OTHER failure would surface
        // as a blank 500 to the phone — catch it and return a readable message instead.
        try {
            $resp = app(ProductsController::class)->store($request);
            $body = method_exists($resp, 'getData') ? $resp->getData(true) : [];
            if (!empty($body['success'])) {
                \App\Models\MobileActivity::record($cid, \App\Models\MobileActivity::deviceFor($request),
                    'product_add', $request->input('name'), $code, $request->input('price'));
            }
            return $resp;
        } catch (\Throwable $e) {
            \Log::warning('mobile product create failed (company ' . $cid . '): ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Could not save the product: ' . $e->getMessage(),
            ], 422);
        }
    }
}
