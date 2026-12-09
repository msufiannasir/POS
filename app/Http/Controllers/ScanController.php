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

            // Resolve each scan's phone label so the till can route it to THAT phone's own bill tab
            // (multiple phones → multiple bills). device_id is already tagged on push; null = unknown.
            $devIds = $rows->pluck('device_id')->filter()->unique()->all();
            $labels = $devIds
                ? \App\Models\MobileDevice::whereIn('id', $devIds)->pluck('device_label', 'id')
                : collect();

            $events = $rows->map(fn ($r) => [
                'code'         => $r->code,
                'qty'          => (int) $r->qty,
                'op'           => $r->op ?: 'add',
                'device_id'    => $r->device_id ? (int) $r->device_id : null,
                'device_label' => $r->device_id ? ($labels[$r->device_id] ?? null) : null,
                'bill_seq'     => (int) ($r->bill_seq ?: 1),
            ])->all();
        });

        // Deliver any phone payment-proof photos on the SAME poll (one request, less DB load).
        return response()->json(['events' => $events, 'proofs' => $this->pendingProofs($company)]);
    }

    /** Read + consume any pending payment-proof photos for a company (small file queue, no DB). */
    private function pendingProofs(int $company): array
    {
        $dir = storage_path('app/scan_proofs');
        $out = [];
        if (!is_dir($dir)) return $out;
        $files = glob($dir . '/' . $company . '_*.jpg') ?: [];
        sort($files);   // oldest first (filename = company_<timestamp>_...)
        foreach ($files as $f) {
            if (@filemtime($f) < time() - 3600) { @unlink($f); continue; }   // stale (>1h)
            // Parse the routing tags baked into the filename: {company}_d{deviceId}_s{billSeq}_...
            $base = basename($f);
            $deviceId = null; $billSeq = 1;
            if (preg_match('/_d(\d+)_s(\d+)_/', $base, $m)) {
                $deviceId = (int) $m[1] ?: null;
                $billSeq  = max(1, (int) $m[2]);
            }
            $out[] = [
                'name'      => $base,
                'data'      => 'data:image/jpeg;base64,' . base64_encode((string) @file_get_contents($f)),
                'device_id' => $deviceId,
                'bill_seq'  => $billSeq,
            ];
            @unlink($f);                 // consume (the till now holds it for the open bill)
            if (count($out) >= 5) break; // cap per poll
        }
        return $out;
    }

    /**
     * Till pull for PAYMENT-PROOF photos pushed from the paired phone. Returns any pending
     * proofs (base64) for this company and consumes (deletes) them, so the till can attach
     * them to the bill it has open. Stored as pruned files (see MobilePosController@pushProof).
     */
    public function proofPull(Request $request)
    {
        $company = $this->companyId($request);
        if (!$company) return response()->json(['ok' => true, 'proofs' => []]);
        return response()->json(['ok' => true, 'proofs' => $this->pendingProofs($company)]);
    }

    /**
     * Scan Bill: the web page (Quick Sale / Purchase / Estimate) pulls the oldest pending bill the
     * phone pushed for ITS target, then opens the Bill Scanner review pre-filled with the items.
     * One pull consumes it. Stale rows (> 2h) are pruned so an abandoned push never pops up later.
     */
    public function billPull(Request $request)
    {
        $company = $this->companyId($request);
        if (!$company) return response()->json(['bill' => null]);

        $target = (string) $request->query('target');
        if (!in_array($target, ['quick_sale', 'purchase', 'estimate'], true)) {
            return response()->json(['bill' => null]);
        }

        $bill = null;
        DB::transaction(function () use ($company, $target, &$bill) {
            \App\Models\MobileBillPush::where('company_id', $company)
                ->where('status', 'pending')
                ->where('created_at', '<', now()->subHours(2))
                ->update(['status' => 'expired']);

            $row = \App\Models\MobileBillPush::where('company_id', $company)
                ->where('target', $target)
                ->where('status', 'pending')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (!$row) return;

            $row->update(['status' => 'consumed']);
            $bill = [
                'id'           => (int) $row->id,
                'items'        => json_decode($row->items, true) ?: [],
                'from'         => $row->device_label,
                'bill_scan_id' => $row->bill_scan_id ?: null,   // kept bill → links to the sale as a proof
            ];
        });

        return response()->json(['bill' => $bill]);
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
        // Which of this phone's bills this scan belongs to (phone's "＋ New bill" increments it).
        $billSeq = max(1, (int) $request->input('bill_seq', 1));

        // A till MAY be open (the till heartbeats a scan_session while Quick Sale is open), but it no
        // longer needs to be: we SAVE the scan either way. It persists in scan_events and the till
        // drains it the moment Quick Sale opens (a top-bar "N scanned — open till" badge nudges that),
        // landing in this phone's own bill tab. `till_open` is just info for the phone.
        $session = ScanSession::where('company_id', $company)
            ->where('last_seen_at', '>=', now()->subSeconds(ScanSession::FRESH_SECONDS))
            ->orderByDesc('last_seen_at')->first();
        $tillOpen = (bool) $session;

        // Best-effort: tag the event with the sending device + heartbeat it (so it routes to this
        // phone's own bill on the till). Done up front so clear/add both carry the device id.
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

        // CLEAR: empty this phone's bill on the till. No product to resolve.
        if ($op === 'clear') {
            ScanEvent::create(['company_id' => $company, 'code' => '*', 'qty' => 1, 'op' => 'clear', 'status' => 'pending', 'device_id' => $deviceId, 'bill_seq' => $billSeq]);
            return response()->json(['ok' => true, 'till_open' => $tillOpen, 'op' => 'clear']);
        }

        // Resolve for the display name (and the add-path checks below).
        [$product, $variantId] = $this->resolve($company, $code);

        // ADD only: the product must exist. Stock is only PRE-checked here when a till is open (so
        // we know which warehouse) — otherwise the till enforces stock when it adds the line later.
        // REMOVE skips these (we're taking a line already on the bill off).
        if ($op === 'add') {
            if (!$product) {
                return response()->json(['ok' => false, 'reason' => 'not_found', 'till_open' => $tillOpen,
                    'message' => 'Not found in this shop: ' . $code]);
            }
            if ($tillOpen && $session->warehouse_id && $product->type !== 'is_service') {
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
            'bill_seq'   => $billSeq,
        ]);

        return response()->json([
            'ok' => true, 'till_open' => $tillOpen, 'op' => $op, 'name' => $product ? $product->name : $code,
            'message' => $tillOpen ? null : 'Saved — it will drop into the till when Quick Sale is opened.',
        ]);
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

    /**
     * How many phone scans are waiting to be pulled (so the app shell can show a "N scanned —
     * open till" badge when Quick Sale isn't open). READ-ONLY: does not consume anything.
     */
    public function pendingCount(Request $request)
    {
        $company = $this->companyId($request);
        if (!$company) return response()->json(['count' => 0]);
        $count = ScanEvent::where('company_id', $company)->where('status', 'pending')->count();
        return response()->json(['count' => $count]);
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
