<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use App\Models\Setting;
use App\Models\Warehouse;
use Illuminate\Http\Request;

/**
 * Customer self-scan price-check (plan: "see your bill") — PUBLIC endpoints.
 *
 * A customer scans the shop's printed QR → /cp#t=<token> opens on their phone → they scan products
 * to see each price + a running bill they build LOCALLY on their own phone. These endpoints are:
 *   - PUBLIC (no login — a shopper has no account) — trust is the shop's own QR token.
 *   - READ-ONLY — they return a product's name + retail price + in/out-of-stock ONLY. Never cost,
 *     never stock quantities, never any customer/sales data, and there is no write/checkout here.
 *   - Throttled (routes) to blunt catalogue scraping, and gated by the `customer_pricecheck`
 *     feature the super-admin grants per shop.
 *
 * Carts are never stored server-side, so two shoppers' bills can never mix.
 */
class ShopPriceController extends Controller
{
    /** Resolve the shop from the QR token, only if the feature is enabled. */
    private function shop(Request $request): ?Company
    {
        $company = Company::resolveByQrToken($request->query('t'));
        if (!$company) return null;
        if (!$company->featureEnabled('customer_pricecheck')) return null;
        return $company;
    }

    /** GET shop/price-session?t=… → confirm the QR + return the shop name and currency symbol. */
    public function session(Request $request)
    {
        $company = $this->shop($request);
        if (!$company) {
            return response()->json(['ok' => false, 'message' => 'This code is not active.'], 200);
        }

        return response()->json([
            'ok'        => true,
            'shop_name' => $company->name,
            'currency'  => $this->currencySymbol($company->id),
        ]);
    }

    /** GET shop/price?t=…&code=… → one product's name + retail price + in/out of stock. */
    public function price(Request $request)
    {
        $company = $this->shop($request);
        if (!$company) {
            return response()->json(['ok' => false, 'found' => false, 'message' => 'This code is not active.'], 200);
        }

        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return response()->json(['ok' => true, 'found' => false]);
        }

        $sid = (string) $request->query('sid', '');
        $hit = $this->resolvePrice((int) $company->id, $code);

        // Record the check (anonymous, best-effort) so the shop can see what customers look at.
        \App\Models\CustomerScan::record(
            $company->id, $sid, $code,
            $hit ? ($hit['name'] ?? null) : null,
            $hit ? ($hit['price'] ?? null) : null,
            (bool) $hit
        );

        if (!$hit) {
            return response()->json(['ok' => true, 'found' => false, 'code' => $code]);
        }

        return response()->json(array_merge(['ok' => true, 'found' => true], $hit));
    }

    // ---- helpers ----

    /** The shop's currency symbol (public, unscoped), falling back to an empty string. */
    private function currencySymbol(int $companyId): string
    {
        try {
            $setting = Setting::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('deleted_at')->first();
            if ($setting && $setting->currency_id) {
                $cur = Currency::withoutGlobalScopes()->whereNull('deleted_at')->find($setting->currency_id);
                if ($cur && $cur->symbol) return (string) $cur->symbol;
            }
        } catch (\Throwable $e) { /* best-effort */ }
        return '';
    }

    /**
     * Resolve a scanned code → [name, code, price, in_stock] within one shop, WITHOUT a tenant
     * context (public call). Prices mirror show_product_data: retail base × sale-unit conversion,
     * then tax added for tax-exclusive products. Stock is reported only as a boolean.
     */
    private function resolvePrice(int $companyId, string $code): ?array
    {
        $product = Product::withoutGlobalScopes()->with('unitSale')
            ->where('company_id', $companyId)->whereNull('deleted_at')
            ->where('code', $code)->first();

        $variant = null;
        if (!$product) {
            $v = ProductVariant::where('code', $code)->whereNull('deleted_at')->first();
            if ($v) {
                $owner = Product::withoutGlobalScopes()->with('unitSale')
                    ->where('company_id', $companyId)->whereNull('deleted_at')
                    ->where('id', $v->product_id)->first();
                if ($owner) { $product = $owner; $variant = $v; }
            }
        }
        if (!$product) return null;

        if ($product->type === 'is_variant' && $variant) {
            $base = (float) $variant->price;
            $name = '[' . $variant->name . ']' . $product->name;
            $code = $variant->code;
        } else {
            $base = (float) $product->price;
            $name = $product->name;
            $code = $product->code;
        }

        // Sale-unit conversion (same arithmetic the POS uses).
        $us = $product->unitSale;
        if ($us) {
            $ov = $us->operator_value ?: 1;
            $base = $us->operator === '/' ? $base / $ov : $base * $ov;
        }

        // Tax: method '1' = exclusive (add on top); '2' = inclusive (already in the price).
        $taxPct = (float) $product->TaxNet;
        $price  = ((string) $product->tax_method === '1') ? $base * (1 + $taxPct / 100) : $base;

        return [
            'name'     => $name,
            'code'     => $code,
            'price'    => round($price, 2),
            'in_stock' => $this->inStock($companyId, $product, $variant),
        ];
    }

    /** Is there any stock of this product/variant across the shop's warehouses? (services: always). */
    private function inStock(int $companyId, Product $product, ?ProductVariant $variant): bool
    {
        if ($product->type === 'is_service') return true;

        $whIds = Warehouse::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereNull('deleted_at')->pluck('id');
        if ($whIds->isEmpty()) return false;

        $q = product_warehouse::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->whereIn('warehouse_id', $whIds);
        if ($variant) $q->where('product_variant_id', $variant->id);
        else $q->whereNull('product_variant_id');

        return (float) $q->sum('qte') > 0;
    }
}
