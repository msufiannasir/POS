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

        // Current stock, so the phone can block an out-of-stock item at SCAN time (Sell here) —
        // same rule the Send-to-till push uses. Services don't track stock. Uses the phone's
        // warehouse (passed by the app) or the shop's default warehouse.
        // STRONG stock gate: a non-service product can only be sold on the phone if it has stock in
        // the selling warehouse. No stock row there (never stocked), or qte <= 0 → OUT OF STOCK (the
        // phone blocks the scan). Services never track stock. If no warehouse can be resolved at all
        // we leave stock unknown (null) so a mis-configured shop isn't wrongly blocked.
        $stock = null; $outOfStock = false;
        if ((string) ($data['product_type'] ?? '') !== 'is_service') {
            $warehouseId = $request->query('warehouse_id') ?: $this->defaultWarehouseId();
            if ($warehouseId) {
                $pw = \App\Models\product_warehouse::where('warehouse_id', $warehouseId)
                    ->where('product_id', $productId)
                    ->where('product_variant_id', $variantId)
                    ->first();
                // $pw === null → the product isn't stocked in this warehouse → treat as 0 (can't sell).
                $stock = $pw ? (float) $pw->qte : 0.0;
                $outOfStock = $stock <= 0;
            }
        }

        return response()->json([
            'found'        => true,
            'product_id'   => $productId,
            'variant_id'   => $variantId,
            'code'         => $data['code'] ?? $code,
            'name'         => $data['name'] ?? '',
            'price'        => round((float) ($data['Total_price'] ?? $data['Unit_price'] ?? 0), 2), // tax-inclusive unit price (display)
            'stock'        => $stock,         // null = not stock-tracked / unknown
            'out_of_stock' => $outOfStock,
        ]);
    }

    /** The shop's default warehouse (first one), used when the phone didn't pass one. */
    private function defaultWarehouseId()
    {
        $cid = Tenant::companyIdForWrite(null);
        if (!$cid) return null;
        return optional(
            Warehouse::withoutGlobalScopes()->where('company_id', $cid)->whereNull('deleted_at')->orderBy('id')->first()
        )->id;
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
            'proof'          => 'nullable|string',           // optional payment-proof photo (base64)
            'discount'       => 'nullable|numeric|min:0',   // overall (bill-level) flat discount
        ]);

        $warehouseId = $request->input('warehouse_id');
        if (!$warehouseId) {
            return response()->json(['success' => false, 'message' => 'No warehouse set for this phone.'], 422);
        }

        $itemsRaw = (array) $request->input('items');
        $r = $this->resolveItems($request, $itemsRaw);
        if ($r['unknown']) {
            return response()->json(['success' => false, 'message' => 'Unknown code(s): ' . implode(', ', $r['unknown'])], 422);
        }
        if (!$r['details']) {
            return response()->json(['success' => false, 'message' => 'Nothing to sell.'], 422);
        }

        $grand    = round($r['grand'], 2);
        $discount = round(max(0.0, (float) $request->input('discount', 0)), 2);
        if ($discount > $grand) { $discount = $grand; }
        $payable  = round($grand - $discount, 2);
        $method   = (string) ($request->input('payment_method') ?: 'cash');
        $clientId = $request->input('client_id');
        $company  = (int) Tenant::companyIdForWrite(null);

        // Optional payment-proof photo (e.g. an Easypaisa/JazzCash screenshot) → saved as a file now;
        // attached to the real sale as a CreditAttachment (directly below, or on approval).
        $proofFile = $this->saveProofFile($request);

        // Feature ON → don't sell; queue a PENDING request for the cashier to approve. Nothing
        // touches stock/payment until approval (see MobileSaleController@approve). The proof's file
        // path rides along and is attached to the sale when it's approved.
        $co = \App\Models\Company::withoutGlobalScopes()->find($company);
        if ($co && $co->featureEnabled('mobile_sale_approval')) {
            $snapshot = array_map(fn ($d) => [
                'code' => $d['code'], 'qty' => $d['quantity'], 'name' => $d['name'], 'price' => $d['Unit_price'],
            ], $r['details']);
            $dev = \App\Models\MobileActivity::deviceFor($request);
            $req = \App\Models\MobileSaleRequest::create([
                'company_id'     => $company,
                'device_id'      => $dev ? $dev->id : null,
                'device_label'   => $dev ? ($dev->device_label ?: null) : null,
                'warehouse_id'   => $warehouseId,
                'client_id'      => $clientId,
                'payment_method' => $method,
                'proof_path'     => $proofFile,
                'discount'       => $discount,
                'grand_total'    => $payable,
                'items'          => json_encode($snapshot),
                'status'         => 'pending',
            ]);
            \App\Models\MobileActivity::record($company, $dev, 'sale_pending', 'MobileSale', '#' . $req->id, $payable);
            return response()->json(['ok' => true, 'status' => 'pending_approval', 'request_id' => $req->id, 'grand_total' => $payable]);
        }

        // Feature OFF → complete the sale directly (original behaviour), then attach the proof.
        $resp = $this->placePosSale($request, $itemsRaw, $warehouseId, $clientId, $method, $discount);
        if ($proofFile) {
            $body = method_exists($resp, 'getData') ? $resp->getData(true) : [];
            if (!empty($body['ok']) && !empty($body['id'])) {
                $this->attachProofToSale((int) $body['id'], $proofFile, optional($request->user('api'))->id);
            }
        }
        return $resp;
    }

    /**
     * Save an OPTIONAL payment-proof photo (base64 or multipart) into the shared credit-proofs
     * folder, resized. Returns the stored filename, or null if none was sent / unreadable. The same
     * folder + CreditAttachment the web Quick Sale uses, so the proof shows on the sale's detail.
     */
    private function saveProofFile(Request $request): ?string
    {
        $binary = null;
        if ($request->hasFile('proof') && $request->file('proof')->isValid()) {
            $binary = @file_get_contents($request->file('proof')->getRealPath());
        } else {
            $data = (string) $request->input('proof');
            $data = preg_replace('#^data:[^;]+;base64,#', '', $data);
            $binary = $data !== '' ? base64_decode($data, true) : false;
        }
        if (!$binary || strlen($binary) < 50 || strlen($binary) > 12 * 1024 * 1024) return null;

        try {
            $jpeg = (string) \Intervention\Image\ImageManagerStatic::make($binary)
                ->resize(1400, 1400, function ($c) { $c->aspectRatio(); $c->upsize(); })
                ->encode('jpg', 82);
        } catch (\Throwable $e) {
            return null;
        }

        $dir = public_path('/images/credit_proofs');
        if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
        $cid  = (int) Tenant::companyIdForWrite(null);
        $name = 'mproof_' . $cid . '_' . time() . '_' . substr(md5(uniqid('', true)), 0, 6) . '.jpg';
        file_put_contents($dir . '/' . $name, $jpeg);
        return $name;
    }

    /** Attach an already-saved proof file to a sale (shows on the sale's Payment Proof card). */
    public function attachProofToSale(int $saleId, string $file, $userId = null): void
    {
        try {
            \App\Models\CreditAttachment::create([
                'type'          => 'sale',
                'ref_id'        => $saleId,
                'file_path'     => $file,
                'original_name' => 'mobile_payment_proof.jpg',
                'note'          => 'Payment proof (mobile sale)',
                'user_id'       => $userId,
            ]);
        } catch (\Throwable $e) { /* best-effort — the sale itself must not fail over a proof */ }
    }

    /** Resolve raw [{code,qty}] items into POS sale lines. Returns ['details','grand','unknown']. */
    private function resolveItems(Request $request, array $itemsRaw): array
    {
        $details = []; $grand = 0.0; $unknown = [];
        foreach ($itemsRaw as $item) {
            $code = trim((string) ($item['code'] ?? ''));
            $qty  = (float) ($item['qty'] ?? ($item['quantity'] ?? 1));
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
        return ['details' => $details, 'grand' => $grand, 'unknown' => $unknown];
    }

    /**
     * Build + place a POS sale from raw items (re-resolving CURRENT prices/stock) through the normal
     * CreatePOS pipeline. Used by direct checkout (feature off) AND by cashier approval. Returns the
     * same {ok,id,invoice_ref,grand_total} JSON, or passes CreatePOS's error through verbatim.
     */
    public function placePosSale(Request $request, array $itemsRaw, $warehouseId, $clientId, string $method, float $discount)
    {
        $r = $this->resolveItems($request, $itemsRaw);
        if ($r['unknown']) {
            return response()->json(['ok' => false, 'success' => false, 'message' => 'Unknown code(s): ' . implode(', ', $r['unknown'])], 422);
        }
        if (!$r['details']) {
            return response()->json(['ok' => false, 'success' => false, 'message' => 'Nothing to sell.'], 422);
        }
        $grand    = round($r['grand'], 2);
        $discount = round(max(0.0, (float) $discount), 2);
        if ($discount > $grand) { $discount = $grand; }
        $payable  = round($grand - $discount, 2);

        if (!$clientId) {
            $clientId = \App\Models\Setting::whereNull('deleted_at')->value('client_id')
                ?: \App\Models\Client::whereNull('deleted_at')->orderBy('id')->value('id');
        }

        // Reuse the POS sale pipeline verbatim (stock + integrity + payment + outbox + audit).
        $request->merge([
            'client_id'           => $clientId,
            'warehouse_id'        => $warehouseId,
            'tax_rate'            => 0,
            'TaxNet'              => 0,
            'discount'            => $discount,
            'discount_percentage' => 0,
            'shipping'            => 0,
            'GrandTotal'          => $payable,
            'notes'               => '',
            'note'                => '',
            'customer_name'       => '',
            'customer_phone'      => '',
            'customer_address'    => '',
            'details'             => $r['details'],
            'payment'             => ['Reglement' => $method, 'amount' => $payable, 'account_id' => null, 'notes' => ''],
            'amount'              => $payable,
            'change'              => 0,
        ]);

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
            'grand_total' => $payable,
        ]);
    }

    /**
     * Re-price raw [{code,qty}] items at CURRENT catalog prices → a display snapshot + grand total.
     * Used by the cashier's "edit a pending mobile sale" flow (MobileSaleController@update).
     */
    public function quote(Request $request, array $itemsRaw): array
    {
        $r = $this->resolveItems($request, $itemsRaw);
        $items = array_map(fn ($d) => [
            'code' => $d['code'], 'qty' => $d['quantity'], 'name' => $d['name'], 'price' => $d['Unit_price'],
        ], $r['details']);
        return ['items' => $items, 'grand' => round($r['grand'], 2), 'unknown' => $r['unknown']];
    }

    /**
     * GET mobile/sale-status/{id} — the phone polls its own pending "Sell here" request to learn the
     * cashier's decision (pending → approved/rejected). Company-scoped.
     */
    public function saleStatus(Request $request, $id)
    {
        $company = (int) Tenant::companyIdForWrite(null);
        $req = \App\Models\MobileSaleRequest::where('company_id', $company)->where('id', (int) $id)->first();
        if (!$req) return response()->json(['ok' => false, 'status' => 'gone'], 404);

        $out = ['ok' => true, 'status' => $req->status, 'grand_total' => (float) $req->grand_total];
        if ($req->status === 'approved' && $req->sale_id) {
            $sale = \App\Models\Sale::find($req->sale_id);
            $out['ref'] = $sale ? $sale->Ref : ('#' . $req->sale_id);
        }
        if ($req->status === 'rejected') { $out['reason'] = $req->reject_reason; }
        return response()->json($out);
    }

    /**
     * SCAN BILL (phone): photograph a bill → AI reads its line items. Returns the extracted items
     * for the phone to show + choose a destination (then mobile/bill-push). Uses the SAME extractor
     * as the desktop Bill Scanner (BillExtractor, super-admin's configured provider/key).
     */
    public function billScan(Request $request)
    {
        $company = (int) Tenant::companyIdForWrite(null);
        if (!$company) { return response()->json(['ok' => false, 'message' => 'Not paired to a shop.'], 422); }

        $binary = null;
        if ($request->hasFile('image') && $request->file('image')->isValid()) {
            $binary = @file_get_contents($request->file('image')->getRealPath());
        } else {
            $data = (string) $request->input('image');
            $data = preg_replace('#^data:[^;]+;base64,#', '', $data);
            $binary = $data !== '' ? base64_decode($data, true) : false;
        }
        if (!$binary || strlen($binary) < 50) { return response()->json(['ok' => false, 'message' => 'No image received.'], 422); }

        try {
            $jpeg = (string) \Intervention\Image\ImageManagerStatic::make($binary)
                ->resize(1600, 1600, function ($c) { $c->aspectRatio(); $c->upsize(); })
                ->encode('jpg', 85);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => 'Could not read the image.'], 422);
        }

        $res = \App\Support\BillExtractor::run(base64_encode($jpeg));
        if (($res['status'] ?? 0) !== 200) {
            return response()->json(['ok' => false, 'status' => $res['status'] ?? 502,
                'message' => $res['message'] ?: 'Could not read the bill.'], 200);
        }

        // Keep the scanned bill as a PENDING payment-proof attachment. The scan_id rides with the
        // phone's bill-push so the till links it to the sale → it shows in that sale's Payment Proof.
        $scanId = \App\Models\CreditAttachment::storePendingBill($jpeg, $company, optional($request->user())->id);

        return response()->json([
            'ok'      => true,
            'items'   => $res['data']['items'] ?? [],
            'total'   => $res['data']['total'] ?? null,
            'scan_id' => $scanId,
        ]);
    }

    /** SCAN BILL (phone): push the read items to the till for a chosen destination (the matching
     *  web page pulls it and opens the Bill Scanner review). */
    public function billPush(Request $request)
    {
        $company = (int) Tenant::companyIdForWrite(null);
        if (!$company) { return response()->json(['ok' => false, 'message' => 'Not paired to a shop.'], 422); }
        $target = (string) $request->input('target');
        if (!in_array($target, ['quick_sale', 'purchase', 'estimate'], true)) {
            return response()->json(['ok' => false, 'message' => 'Pick a destination.'], 422);
        }
        $items = $request->input('items');
        if (!is_array($items) || !count($items)) {
            return response()->json(['ok' => false, 'message' => 'Nothing to send.'], 422);
        }
        $dev = \App\Models\MobileActivity::deviceFor($request);
        \App\Models\MobileBillPush::create([
            'company_id'   => $company,
            'target'       => $target,
            'device_label' => $dev ? ($dev->device_label ?: null) : null,
            'items'        => json_encode(array_values($items)),
            'status'       => 'pending',
            'bill_scan_id' => $request->input('bill_scan_id') ?: null,  // kept-bill → links to the sale
        ]);
        try {
            \App\Models\MobileActivity::record($company, $dev, 'bill_scan', 'BillScan', $target, 0);
        } catch (\Throwable $e) { /* best-effort */ }
        return response()->json(['ok' => true]);
    }

    /**
     * Payment-proof photo pushed from the paired phone — ONE simple POST. The resized JPEG is kept
     * as a small FILE (storage/app/scan_proofs, pruned) until the open till pulls it on its next
     * poll and attaches it to the bill it's finalising (saved against that sale). No chunking,
     * no DB image bloat — the durable proof is a file linked to the sale by the till.
     */
    public function pushProof(Request $request)
    {
        $company = (int) Tenant::companyIdForWrite(null);
        if (!$company) {
            return response()->json(['ok' => false, 'message' => 'Not paired to a shop.'], 422);
        }

        // Accept a base64 data-URL in JSON (preferred) or a multipart file.
        $binary = null;
        if ($request->hasFile('image') && $request->file('image')->isValid()) {
            $binary = @file_get_contents($request->file('image')->getRealPath());
        } else {
            $data = (string) $request->input('image');
            $data = preg_replace('#^data:[^;]+;base64,#', '', $data);
            $binary = $data !== '' ? base64_decode($data, true) : false;
        }
        if (!$binary || strlen($binary) < 50) {
            return response()->json(['ok' => false, 'message' => 'No image received.'], 422);
        }
        if (strlen($binary) > 12 * 1024 * 1024) {
            return response()->json(['ok' => false, 'message' => 'Image too large.'], 413);
        }

        try {
            $jpeg = (string) \Intervention\Image\ImageManagerStatic::make($binary)
                ->resize(1400, 1400, function ($c) { $c->aspectRatio(); $c->upsize(); })
                ->encode('jpg', 82);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => 'Could not read the image.'], 422);
        }

        // Tag the proof with the sending phone's device + which of its bills it's for, so the till
        // can route it to THAT phone's own bill tab (not just whatever bill is active). Best-effort.
        $deviceId = 0;
        $dev = null;
        try {
            $tokenId = optional(optional($request->user())->token())->id;
            if ($tokenId) {
                $dev = \App\Models\MobileDevice::where('oauth_token_id', $tokenId)->first();
                if ($dev) { $deviceId = (int) $dev->id; }
            }
        } catch (\Throwable $e) { /* tagging is best-effort */ }
        $billSeq = max(1, (int) $request->input('bill_seq', 1));

        $dir = storage_path('app/scan_proofs');
        if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
        foreach (glob($dir . '/*.jpg') ?: [] as $old) { if (@filemtime($old) < time() - 3600) { @unlink($old); } }
        // Filename carries the routing tags: {company}_d{deviceId}_s{billSeq}_{time}_{hash}.jpg
        $name = $company . '_d' . $deviceId . '_s' . $billSeq . '_' . time() . '_' . substr(md5(uniqid('', true)), 0, 6) . '.jpg';
        file_put_contents($dir . '/' . $name, $jpeg);

        try {
            \App\Models\MobileActivity::record($company, \App\Models\MobileActivity::deviceFor($request),
                'proof', 'PaymentProof', $name, 0);
        } catch (\Throwable $e) { /* best-effort */ }

        return response()->json(['ok' => true]);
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
            'image'       => 'nullable|string',   // optional product photo as a base64 data-URL
        ]);

        $cid = Tenant::companyIdForWrite(null);
        if (!$cid) return response()->json(['success' => false, 'message' => 'Select a site first.'], 422);

        // Optional product photo the phone took → decode + resize now; attached to the product after
        // store() succeeds (store() only reads a multipart file, the phone sends base64).
        // STORAGE LIMIT: if the shop is out of storage, skip the photo (the product is still added) so
        // a full shop can keep adding products by phone without the upload failing. Fail-open.
        $photoName = null;
        $rawImg = (string) $request->input('image', '');
        if ($rawImg !== '' && !\App\Support\StorageGuard::isFull($cid)) {
            try {
                $bin = base64_decode(preg_replace('#^data:[^;]+;base64,#', '', $rawImg), true);
                if ($bin && strlen($bin) > 50 && strlen($bin) < 12 * 1024 * 1024) {
                    $dir = public_path('/images/products');
                    if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
                    $photoName = Tenant::assetName('mobile_' . time() . '_' . substr(md5(uniqid('', true)), 0, 6) . '.jpg');
                    \Intervention\Image\ImageManagerStatic::make($bin)->resize(200, 200)->save($dir . '/' . $photoName);
                }
            } catch (\Throwable $e) { $photoName = null; }
        }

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
                // Attach the phone's photo to the just-created product (matched by company + code).
                if ($photoName) {
                    Product::where('company_id', $cid)->where('code', $code)->whereNull('deleted_at')
                        ->update(['image' => $photoName]);
                }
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
