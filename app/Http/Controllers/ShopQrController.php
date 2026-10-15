<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Support\LanAddress;
use App\Support\Tenant;
use Illuminate\Http\Request;

/**
 * Customer self-scan QR (plan: "see your bill") — shop-facing management.
 *
 *  - show       : any shop user views + prints their shop's price-check QR (minted on first view).
 *  - regenerate : SUPER-ADMIN ONLY — rotate the token, which invalidates the old printed QR.
 *
 * The QR opens the PUBLIC price-check page (/cp) on a customer's phone; see ShopPriceController.
 */
class ShopQrController extends Controller
{
    /** Resolve the shop this request acts on (normal user → own company; super-admin → selected site). */
    private function company(): ?Company
    {
        $cid = Tenant::companyIdForWrite(null);
        if (!$cid) return null;
        return Company::withoutGlobalScopes()->find((int) $cid);
    }

    /** Shop-facing: the price-check QR URL for this shop (mints a token the first time). */
    public function show(Request $request)
    {
        $company = $this->company();
        if (!$company) {
            return response()->json(['message' => 'Select a site first (use "Select Site" at the top) — a QR belongs to one shop.'], 422);
        }

        $token = $company->ensureQrToken();

        return response()->json([
            'url'       => LanAddress::priceCheckUrl($token),
            'shop_name' => $company->name,
            'enabled'   => $company->featureEnabled('customer_pricecheck'),
        ]);
    }

    /**
     * Shop-facing: the customer price-check scan log — what customers have been checking.
     * Summary + most-checked products + "looked for but not stocked" + a recent feed (last 30 days).
     */
    public function activity(Request $request)
    {
        $company = $this->company();
        if (!$company) {
            return response()->json(['summary' => null, 'top' => [], 'missing' => [], 'feed' => []]);
        }
        $cid   = (int) $company->id;
        $since = now()->subDays(30);
        $base  = \App\Models\CustomerScan::where('company_id', $cid)->where('created_at', '>=', $since);

        $summary = [
            'total'      => (clone $base)->count(),
            'found'      => (clone $base)->where('found', true)->count(),
            'not_found'  => (clone $base)->where('found', false)->count(),
            'sessions'   => (clone $base)->whereNotNull('session_id')->distinct()->count('session_id'),
            'today'      => (clone $base)->where('created_at', '>=', now()->startOfDay())->count(),
        ];

        // Most-checked products (found), by product.
        $top = (clone $base)->where('found', true)
            ->selectRaw('code, MAX(product_name) AS product_name, COUNT(*) AS hits, MAX(price) AS price')
            ->groupBy('code')->orderByDesc('hits')->limit(10)->get();

        // Codes customers scanned that this shop does NOT stock — a demand signal.
        $missing = (clone $base)->where('found', false)
            ->selectRaw('code, COUNT(*) AS hits')
            ->groupBy('code')->orderByDesc('hits')->limit(10)->get();

        $feed = (clone $base)->orderByDesc('id')->limit(200)
            ->get(['id', 'code', 'product_name', 'price', 'found', 'session_id', 'created_at']);

        return response()->json(['summary' => $summary, 'top' => $top, 'missing' => $missing, 'feed' => $feed]);
    }

    /** Super-admin only (route-gated): rotate the shop QR token — the old printed QR stops working. */
    public function regenerate(Request $request)
    {
        $company = $this->company();
        if (!$company) {
            return response()->json(['message' => 'Select a site first — a QR belongs to one shop.'], 422);
        }

        $token = $company->regenerateQrToken();

        return response()->json([
            'url'       => LanAddress::priceCheckUrl($token),
            'shop_name' => $company->name,
            'status'    => true,
        ]);
    }
}
