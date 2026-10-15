<?php

namespace App\Http\Controllers;

use App\Models\MobileDevice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use App\Models\ScanEvent;
use App\Models\ScanSession;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Live scan channel (mobile companion — plan Phase 3).
 *
 *  - session : the till (Quick Sale) heartbeats "I'm open" + which bill is active.
 *  - pull    : the till drains pending scans and injects them into the open bill.
 *  - push    : the phone enqueues a scanned code.
 *  - status  : the phone asks whether a till is currently listening.
 *
 * Everything is scoped to the authenticated user's company (the till authenticates with its web
 * session; the phone with its pairing Bearer token). On the desktop these calls hit the local
 * server over the LAN; on the cloud they relay across networks — identical code either way.
 */
class ScanController extends Controller
{
    private function companyId(Request $request): ?int
    {
        // Resolve the company the SAME way writes do: a normal user → their own company; a
        // super-admin running a till → the SELECTED site (bound by ResolveTenant); the phone
        // (Bearer) → its paired shop. Fixes "no bill open" when the till is operated by a
        // super-admin, whose raw company_id is null.
        $cid = (int) Tenant::companyIdForWrite(null);
        return $cid ?: null;
    }

    /** Till heartbeat: upsert this till's session (one per company+user). */
    public function session(Request $request)
    {
        $company = $this->companyId($request);
        if (!$company) return response()->json(['ok' => false], 200);

        ScanSession::updateOrCreate(
            ['company_id' => $company, 'user_id' => (int) $request->user()->id],
            [
                'bill_label'   => (string) $request->input('bill_label', ''),
                'warehouse_id' => $request->input('warehouse_id'),
                'last_seen_at' => now(),
            ]
        );

        return response()->json(['ok' => true]);
    }

    /** Till pull: claim + return pending scans for this company (oldest first), mark consumed. */
    public function pull(Request $request)
    {
        $company = $this->companyId($request);
        if (!$company) return response()->json(['events' => []]);

        $events = [];
        DB::transaction(function () use ($company, &$events) {
            // Lock the pending rows so two tills can't both claim the same scan.
            $rows = ScanEvent::where('company_id', $company)
                ->where('status', 'pending')
                ->orderBy('id')
                ->limit(100)
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) return;

            ScanEvent::whereIn('id', $rows->pluck('id'))->update(['status' => 'consumed']);
            $events = $rows->map(fn ($r) => ['code' => $r->code, 'qty' => (int) $r->qty, 'op' => $r->op ?: 'add'])->all();
        });

        return response()->json(['events' => $events]);
    }

    /** Phone push: enqueue a scanned code for the till to inject into the open bill. */
    public function push(Request $request)
    {
        $request->validate([
            'code' => 'nullable|string|max:190',
            'qty'  => 'nullable|integer|min:1|max:999',
            'op'   => 'nullable|in:add,remove,clear',
        ]);

        $company = $this->companyId($request);
        if (!$company) return response()->json(['ok' => false, 'reason' => 'not_paired', 'message' => 'Not paired to a shop.'], 422);

        $code = trim((string) $request->input('code'));
        $op   = in_array($request->input('op'), ['remove', 'clear'], true) ? $request->input('op') : 'add';

        // 1) Is a bill actually open on the till? (the till heartbeats a scan_session while Quick
        //    Sale is open). If not, tell the phone instead of silently queueing a lost scan.
        $session = ScanSession::where('company_id', $company)
            ->where('last_seen_at', '>=', now()->subSeconds(ScanSession::FRESH_SECONDS))
            ->orderByDesc('last_seen_at')->first();
        if (!$session) {
            return response()->json(['ok' => false, 'reason' => 'no_bill', 'till_open' => false,
                'message' => 'No bill is open on the till. Open Quick Sale on the computer, then scan.']);
        }

        // CLEAR: empty the whole open bill on the till. No product to resolve.
        if ($op === 'clear') {
            ScanEvent::create(['company_id' => $company, 'code' => '*', 'qty' => 1, 'op' => 'clear', 'status' => 'pending', 'device_id' => null]);
            return response()->json(['ok' => true, 'till_open' => true, 'op' => 'clear']);
        }

        // Resolve for the display name (and the add-path checks below).
        [$product, $variantId] = $this->resolve($company, $code);

        // ADD only: the product must exist + be in stock. REMOVE skips these (we're taking a line
        // that's already on the bill off — stock/existence don't matter).
        if ($op === 'add') {
            if (!$product) {
                return response()->json(['ok' => false, 'reason' => 'not_found', 'till_open' => true,
                    'message' => 'Not found in this shop: ' . $code]);
            }
            if ($session->warehouse_id && $product->type !== 'is_service') {
                $pw = product_warehouse::where('warehouse_id', $session->warehouse_id)
                    ->where('product_id', $product->id)
                    ->where('product_variant_id', $variantId)
                    ->first();
                if ($pw && (float) $pw->qte <= 0) {
                    return response()->json(['ok' => false, 'reason' => 'out_of_stock', 'till_open' => true,
                        'message' => $product->name . ' is out of stock.']);
                }
            }
        }

        // Best-effort: tag the event with the sending device + heartbeat it.
        $deviceId = null;
        $dev = null;
        try {
            $tokenId = optional($request->user()->token())->id;
            if ($tokenId) {
                $dev = MobileDevice::where('oauth_token_id', $tokenId)->first();
                if ($dev) {
                    $deviceId = $dev->id;
                    $dev->forceFill(['last_seen_at' => now()])->save();
                }
            }
        } catch (\Throwable $e) { /* tagging is best-effort */ }

        // Monitor: record what the phone sent to / removed from the till.
        \App\Models\MobileActivity::record($company, $dev, $op === 'remove' ? 'scan_remove' : 'scan_add',
            $product ? $product->name : $code, $code);

        ScanEvent::create([
            'company_id' => $company,
            'code'       => $code,
            'qty'        => (int) $request->input('qty', 1),
            'op'         => $op,
            'status'     => 'pending',
            'device_id'  => $deviceId,
        ]);

        return response()->json(['ok' => true, 'till_open' => true, 'op' => $op, 'name' => $product ? $product->name : $code]);
    }

    /** Phone status: is a till currently listening for this company, and which bill? */
    public function status(Request $request)
    {
        $company = $this->companyId($request);
        if (!$company) return response()->json(['till_open' => false]);

        $session = ScanSession::where('company_id', $company)
            ->where('last_seen_at', '>=', now()->subSeconds(ScanSession::FRESH_SECONDS))
            ->orderByDesc('last_seen_at')
            ->first();

        return response()->json([
            'till_open'  => (bool) $session,
            'bill_label' => $session ? $session->bill_label : null,
        ]);
    }

    /** Resolve a scanned code to [Product, variantId] within a company (by product code, else variant code). */
    private function resolve(int $company, string $code): array
    {
        $product = Product::withoutGlobalScopes()->where('company_id', $company)->whereNull('deleted_at')
            ->where('code', $code)->first();
        if ($product) return [$product, null];

        $v = ProductVariant::where('code', $code)->whereNull('deleted_at')->first();
        if ($v) {
            $owner = Product::withoutGlobalScopes()->where('company_id', $company)->whereNull('deleted_at')
                ->where('id', $v->product_id)->first();
            if ($owner) return [$owner, $v->id];
        }
        return [null, null];
    }

    private function tillOpen(int $company): bool
    {
        return ScanSession::where('company_id', $company)
            ->where('last_seen_at', '>=', now()->subSeconds(ScanSession::FRESH_SECONDS))
            ->exists();
    }
}
